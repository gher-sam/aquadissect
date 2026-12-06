<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TeachingModuleAiTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/teaching-modules/ai';
    private const PROVIDER = 'https://api.openai.com/v1/responses';
    private const MATERIAL = ['objective' => 'Compare the labels.', 'notes' => 'Use the diagram labels.', 'sourceText' => 'Read the two labels.'];
    private User $teacher;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'app.key' => 'base64:'.base64_encode(str_repeat('t', 32)),
            'services.lesson_ai.key' => 'test-only-key',
            'services.lesson_ai.model' => 'test-model',
        ]);
        Http::preventStrayRequests();
        $this->teacher = User::factory()->create(['role' => 'instructor']);
    }

    private static function simulation(): array
    {
        return ['title' => 'Compare two labels', 'nodes' => [
            ['id' => 'first', 'prompt' => 'Which label can be read?', 'choices' => [
                ['label' => 'Upper', 'feedback' => 'Inspect the second image.', 'next' => 'second'],
                ['label' => 'Neither', 'feedback' => 'State the limit of the observation.', 'next' => null],
            ]],
            ['id' => 'second', 'prompt' => 'Do the labels agree?', 'choices' => [
                ['label' => 'Yes', 'feedback' => 'Explain the comparison.', 'next' => null],
                ['label' => 'Unsure', 'feedback' => 'Identify the missing information.', 'next' => null],
            ]],
        ]];
    }

    private function fakeSuggestion(mixed $suggestion): void
    {
        Http::fake([self::PROVIDER => Http::response([
            'status' => 'completed',
            'output' => [['type' => 'message', 'content' => [['type' => 'output_text', 'text' => json_encode(['suggestion' => $suggestion])]]]],
        ])]);
    }

    public static function actions(): array
    {
        $draft = ['title' => 'Compare labels', 'objectives' => ['Identify a matching label.'],
            'sections' => [['heading' => 'Observation', 'body' => 'Read each description.']], 'activities' => ['Explain the match.']];
        $verdict = ['example' => 'Both labels describe the same feature.', 'conclusion' => 'The sample identifies the agreement.',
            'rationale' => 'Both observations refer to the same label.'];
        $map = ['title' => 'Labels', 'nodes' => [
            ['id' => 'root', 'parentId' => null, 'label' => 'Comparison', 'detail' => 'Read each label.'],
            ['id' => 'upper', 'parentId' => 'root', 'label' => 'Upper label', 'detail' => 'Use the key.'],
        ]];
        $graphic = ['title' => 'Label comparison', 'blocks' => [
            ['heading' => 'Read', 'body' => 'Compare the labels.', 'caption' => 'Use the key.'],
        ]];
        $guide = ['title' => 'Faculty guide', 'sections' => [
            ['heading' => 'Teaching sequence', 'body' => 'Read both labels before comparing.'],
        ]];
        return [
            'wording' => ['assist', 'Compare the two labels.', 'Compare the two labels.'],
            'mind map' => ['mindMap', $map, $map],
            'infographic' => ['infographic', $graphic, $graphic],
            'private teaching guide' => ['teacherReport', $guide, $guide],
            'full module' => ['draft', $draft, $draft],
            'branching exercise' => ['simulate', self::simulation(), self::simulation()],
            'fictional teacher edition' => ['verdict', $verdict, "Fictional learner response\n{$verdict['example']}\n\nSuggested teacher conclusion\n{$verdict['conclusion']}\n\nRationale\n{$verdict['rationale']}"],
        ];
    }

    #[DataProvider('actions')]
    public function test_teacher_gets_an_unsaved_suggestion_using_only_the_reviewed_text(string $action, mixed $proposal, mixed $expected): void
    {
        $this->fakeSuggestion($proposal);
        $this->actingAs($this->teacher)->postJson(self::URL, [
            ...self::MATERIAL, 'action' => $action, 'unselectedText' => 'file-private-marker', 'learnerId' => 'record-private-marker',
        ])->assertOk()->assertExactJson(['suggestion' => $expected])->assertHeader('Cache-Control', 'no-store, private');
        Http::assertSent(function (Request $r) use ($action) {
            return $r->url() === self::PROVIDER && $r['store'] === false && $r['model'] === 'test-model'
                && $r['text']['format']['name'] === 'module_'.$action
                && json_decode($r['input'], true) === self::MATERIAL
                && ! str_contains($r->body(), 'file-private-marker') && ! str_contains($r->body(), 'record-private-marker')
                && ! str_contains($r->body(), $this->teacher->email);
        });
        $this->assertDatabaseCount('lesson_results', 0);
        $this->assertDatabaseCount('assessment_attempts', 0);
    }

    public function test_only_active_authors_can_request_proposals(): void
    {
        Http::fake();
        $data = [...self::MATERIAL, 'action' => 'draft'];
        $this->postJson(self::URL, $data)->assertUnauthorized();
        foreach ([['student', 'active'], ['program_head', 'active'], ['instructor', 'pending']] as [$role, $status]) {
            $this->actingAs(User::factory()->create(compact('role', 'status')))->postJson(self::URL, $data)->assertForbidden();
        }
        Http::assertNothingSent();
    }

    public function test_unsupported_empty_and_oversized_requests_stop_before_the_provider(): void
    {
        Http::fake();
        $this->actingAs($this->teacher);
        foreach ([
            ['action' => 'publish', ...self::MATERIAL], ['action' => 'draft'],
            ['action' => 'assist', 'notes' => 'No selected wording'],
            ['action' => 'draft', ...self::MATERIAL, 'sourceText' => str_repeat('x', 12001)],
        ] as $invalid) {
            $this->postJson(self::URL, $invalid)->assertUnprocessable();
        }
        Http::assertNothingSent();
    }

    public static function invalidSuggestions(): array
    {
        $cycle = self::simulation();
        $cycle['nodes'][1]['choices'][0]['next'] = 'first';
        $unreachable = self::simulation();
        $unreachable['nodes'][0]['choices'][0]['next'] = null;
        return [
            'cycle' => ['simulate', $cycle], 'unreachable' => ['simulate', $unreachable],
            'orphaned visual branch' => ['mindMap', ['title' => 'Labels', 'nodes' => [
                ['id' => 'root', 'parentId' => null, 'label' => 'Comparison', 'detail' => 'Read the labels.'],
                ['id' => 'upper', 'parentId' => 'missing', 'label' => 'Upper label', 'detail' => 'Use the key.'],
            ]]],
            'provider may not attach a figure' => ['infographic', ['title' => 'Labels', 'blocks' => [
                ['heading' => 'Read', 'body' => 'Compare the labels.', 'caption' => 'Use the key.', 'figure' => 'unreviewed'],
            ]]],
            'unexpected grading fields' => ['verdict', ['example' => 'Example', 'conclusion' => 'Conclusion', 'rationale' => 'Rationale', 'grade' => 5]],
            'html' => ['assist', '<button>Change the module</button>'],
            'malformed module' => ['draft', ['title' => 'Incomplete']],
        ];
    }

    #[DataProvider('invalidSuggestions')]
    public function test_malformed_suggestions_remain_unavailable(string $action, mixed $proposal): void
    {
        $this->fakeSuggestion($proposal);
        $this->actingAs($this->teacher)->postJson(self::URL, ['action' => $action, ...self::MATERIAL])
            ->assertServiceUnavailable()->assertJsonMissingPath('suggestion');
    }

    public function test_unavailable_provider_and_insufficient_material_do_not_save_content(): void
    {
        $this->fakeSuggestion(null);
        $payload = ['action' => 'draft', ...self::MATERIAL];
        $this->actingAs($this->teacher)->postJson(self::URL, $payload)->assertUnprocessable()->assertJsonMissingPath('suggestion');
        config(['services.lesson_ai.key' => '']);
        $this->postJson(self::URL, $payload)->assertServiceUnavailable()->assertJsonMissingPath('suggestion');
        Http::assertSentCount(1);
    }
}
