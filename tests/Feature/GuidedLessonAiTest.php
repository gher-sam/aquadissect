<?php

namespace Tests\Feature;

use App\Models\Species;
use App\Models\SpeciesPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class GuidedLessonAiTest extends TestCase
{
    use RefreshDatabase;

    private const ENDPOINT = 'https://api.openai.com/v1/responses';

    private const INPUT = [
        'objective' => 'Compare two classroom observations.',
        'notes' => 'Read the two descriptions, then record one similarity.',
    ];

    private const STEP = [
        'title' => 'Compare observations',
        'description' => 'Read the two descriptions.',
        'prompt' => 'Record one similarity.',
    ];

    private SpeciesPackage $package;

    private User $instructor;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('k', 32)),
            'services.lesson_ai.key' => 'synthetic-provider-key',
            'services.lesson_ai.model' => 'synthetic-drafting-model',
        ]);
        Http::preventStrayRequests();
        $species = Species::create(['slug' => 'rabbitfish', 'common_name' => 'Rabbitfish', 'taxonomic_group' => 'fish']);
        $this->package = SpeciesPackage::create([
            'species_id' => $species->id, 'version' => '1.0.0', 'status' => 'review',
            'manifest' => ['internalReviewNote' => 'private-package-marker'],
        ]);
        $this->instructor = User::factory()->create(['role' => 'instructor', 'email' => 'faculty-private@example.test']);
    }

    private function url(): string
    {
        return '/api/staff/species-packages/'.$this->package->id.'/clip-drafts/ai-suggestions';
    }

    private static function completed(string $text): array
    {
        return [
            'status' => 'completed',
            'output' => [[
                'type' => 'message', 'role' => 'assistant', 'status' => 'completed',
                'content' => [['type' => 'output_text', 'text' => $text]],
            ]],
        ];
    }

    public function test_the_instructor_gets_an_unsaved_proposal_from_only_the_submitted_teaching_material(): void
    {
        config(['services.lesson_ai.model' => 'gpt-6-luna']);
        $before = $this->package->fresh()->getAttributes();
        $packageCount = SpeciesPackage::count();
        $assignmentCount = DB::table('species_assignments')->count();
        Http::fake([self::ENDPOINT => Http::response(self::completed(json_encode(['steps' => [self::STEP]])))]);

        $this->actingAs($this->instructor)->postJson($this->url(), self::INPUT)
            ->assertOk()->assertExactJson(['steps' => [self::STEP]])
            ->assertHeader('Cache-Control', 'no-store, private');

        Http::assertSentCount(1);
        Http::assertSent(function (Request $request) {
            $body = $request->body();

            return $request->url() === self::ENDPOINT && $request->method() === 'POST'
                && $request->hasHeader('Authorization', 'Bearer synthetic-provider-key')
                && $request['model'] === 'gpt-6-luna' && $request['reasoning']['effort'] === 'none' && $request['store'] === false
                && str_contains($body, self::INPUT['notes']) && str_contains($body, self::INPUT['objective'])
                && ! str_contains($body, $this->instructor->email) && ! str_contains($body, 'private-package-marker');
        });
        $this->assertSame($before, $this->package->fresh()->getAttributes());
        $this->assertSame($packageCount, SpeciesPackage::count());
        $this->assertDatabaseCount('species_assignments', $assignmentCount);
        $this->assertSame(0, $this->package->reviews()->count());
    }

    public function test_only_active_lesson_authors_can_request_suggestions_for_available_rabbitfish_packages(): void
    {
        Http::fake();
        $this->postJson($this->url(), self::INPUT)->assertUnauthorized();
        foreach ([['student', 'active'], ['program_head', 'active'], ['instructor', 'pending']] as [$role, $status]) {
            $actor = User::factory()->create(['role' => $role, 'status' => $status]);
            $this->actingAs($actor)->postJson($this->url(), self::INPUT)->assertForbidden();
        }
        $this->actingAs($this->instructor);
        $this->package->update(['status' => 'archived']);
        $this->postJson($this->url(), self::INPUT)->assertNotFound();
        $this->package->update(['status' => 'review']);
        $this->package->species->update(['slug' => 'other-fish']);
        $this->postJson($this->url(), self::INPUT)->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_missing_or_oversized_input_is_rejected_before_contacting_the_provider(): void
    {
        Http::fake();
        $this->actingAs($this->instructor);
        foreach ([[], ['objective' => str_repeat('x', 501), 'notes' => str_repeat('x', 6001)]] as $input) {
            $this->postJson($this->url(), $input)->assertUnprocessable()->assertJsonValidationErrors(['objective', 'notes']);
        }
        Http::assertNothingSent();
    }

    public function test_missing_key_stops_generation_locally(): void
    {
        Http::fake();
        config(['services.lesson_ai.key' => '']);
        $this->actingAs($this->instructor)->postJson($this->url(), self::INPUT)->assertServiceUnavailable();
        Http::assertNothingSent();
    }

    public static function unusableResponses(): array
    {
        return [
            'provider unavailable' => [['error' => ['message' => 'provider-private-marker']], 503, 503],
            'partial response' => [['status' => 'incomplete', 'output' => []], 200, 503],
            'malformed text' => [self::completed('provider-private-marker'), 200, 503],
            'refused response' => [['status' => 'completed', 'output' => [
                ['type' => 'message', 'content' => [['type' => 'refusal', 'refusal' => 'provider-private-marker']]],
            ]], 200, 503],
            'unrequested step fields' => [self::completed(json_encode(['steps' => [[...self::STEP, 'score' => 100]]])), 200, 503],
            'HTML in provider output' => [self::completed(json_encode(['steps' => [[...self::STEP, 'title' => '<b>Read</b>']]])), 200, 503],
            'more than six steps' => [self::completed(json_encode(['steps' => array_fill(0, 7, self::STEP)])), 200, 503],
            'source does not support a step' => [self::completed('{"steps":[]}'), 200, 422],
        ];
    }

    #[DataProvider('unusableResponses')]
    public function test_failed_or_unusable_generations_return_no_suggestions_or_provider_diagnostics(array $response, int $providerStatus, int $status): void
    {
        Http::fake([self::ENDPOINT => Http::response($response, $providerStatus)]);
        $this->actingAs($this->instructor)->postJson($this->url(), self::INPUT)->assertStatus($status)
            ->assertJsonMissingPath('steps')->assertDontSee('provider-private-marker')->assertDontSee('synthetic-provider-key');
        Http::assertSentCount(1);
    }

    public function test_generation_requests_are_limited_per_author(): void
    {
        Http::fake([self::ENDPOINT => Http::response(self::completed(json_encode(['steps' => [self::STEP]])))]);
        $this->actingAs($this->instructor);
        for ($i = 0; $i < 5; $i++) {
            $this->postJson($this->url(), self::INPUT)->assertOk();
        }
        $this->postJson($this->url(), self::INPUT)->assertTooManyRequests();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)->postJson($this->url(), self::INPUT)->assertOk();
        Http::assertSentCount(6);
    }
}
