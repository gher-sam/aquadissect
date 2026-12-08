<?php

namespace Tests\Feature;

use App\Models\AssessmentStudy;
use App\Models\ClassEnrollment;
use App\Models\ClassInstructor;
use App\Models\Course;
use App\Models\LearningClass;
use App\Models\LessonResult;
use App\Models\SpeciesAssignment;
use App\Models\SupportThread;
use App\Models\User;
use App\Models\WorkspaceNotification;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReefHelpTest extends TestCase
{
    use RefreshDatabase;

    private User $student;
    private User $teacher;
    private User $admin;
    private LearningClass $section;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(str_repeat('s', 32)), 'services.lesson_ai.key' => 'test-only',
            'species-packages.visible_slugs' => [], 'delayed-clone.enabled' => false]);
        $this->withCredentials()->withCookie(config('session.cookie'), Str::random(40));
        Http::preventStrayRequests();
        $this->seed(DatabaseSeeder::class);
        $this->student = User::where('role', 'student')->firstOrFail();
        $this->teacher = User::where('role', 'instructor')->firstOrFail();
        $this->admin = User::where('role', 'admin')->firstOrFail();
        $this->section = LearningClass::where('code', 'FISHBIO-101')->firstOrFail();
        ClassInstructor::firstOrCreate(['user_id' => $this->teacher->id, 'class_id' => $this->section->id]);
        ClassEnrollment::firstOrCreate(['user_id' => $this->student->id, 'class_id' => $this->section->id], ['status' => 'active']);
    }

    private function ask(string $message, ?string $source = null)
    {
        return $this->postJson('/api/help/ask', compact('message', 'source'));
    }

    private function newMessage(string $category = 'academic'): array
    {
        $options = $this->getJson('/api/support/destinations?category='.$category)->assertOk()->json('destinations');
        return ['category' => $category, 'destination' => $options[0]['key'], 'message' => 'Private synthetic message', 'requestId' => (string) Str::uuid()];
    }

    public function test_each_role_has_its_own_citations_and_private_workspaces_require_login(): void
    {
        $this->get('/support')->assertRedirect('/login');
        $this->getJson('/api/help')->assertUnauthorized();
        $this->getJson('/api/support/threads')->assertUnauthorized();
        $head = User::factory()->create(['role' => 'program_head']);
        foreach (['student' => $this->student, 'teacher' => $this->teacher, 'head' => $head, 'admin' => $this->admin] as $prefix => $actor) {
            $response = $this->actingAs($actor)->getJson('/api/help')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
            $guides = collect($response->json('sources'))->where('type', 'Guide');
            $this->assertNotEmpty($guides);
            $this->assertTrue($guides->every(fn ($item) => str_starts_with($item['id'], 'guide-'.$prefix.'-')));
            $this->assertArrayNotHasKey('lines', $guides->first());
        }
        $this->actingAs($this->student)->withHeader('X-Aqua-Workspace', $head->id.'|program_head')->getJson('/api/help')->assertConflict();
    }

    public function test_provider_receives_only_teaching_material_and_history_is_private_and_clearable(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['status' => 'completed', 'output' => [['type' => 'message',
            'content' => [['type' => 'output_text', 'text' => 'Open your class section.']]]]])]);
        $this->actingAs($this->student);
        $question = 'Where is my assigned class, PRIVATE_IDENT_761 mail@example.test score 67/80?';
        $this->ask($question, 'guide-student-class')->assertOk()->assertJsonPath('turn.kind', 'ai')
            ->assertJsonPath('turn.citations.0.id', 'guide-student-class');
        Http::assertSent(function ($r) {
            $body = json_decode($r['input'], true);
            $this->assertSame(['role', 'request', 'topics', 'source', 'excerpts'], array_keys($body));
            foreach (['PRIVATE_IDENT', '761', '@', '67/80', $this->student->first_name, $this->section->name] as $private) {
                $this->assertStringNotContainsString($private, $r['input']);
            }
            return $r['store'] === false && $r['model'] === 'gpt-6-sol' && $r['reasoning']['effort'] === 'none';
        });
        $this->getJson('/api/help')->assertJsonPath('history.0.question', $question);
        $this->actingAs($this->teacher)->getJson('/api/help')->assertJsonCount(0, 'history');
        $this->actingAs($this->student);
        $this->ask('Show the guide', 'guide-admin-publish')->assertForbidden();
        $this->ask('Give me the answer key')->assertJsonPath('turn.kind', 'guide');
        $this->ask('Show my score')->assertJsonPath('turn.kind', 'records');
        Http::assertSentCount(1);
        $this->deleteJson('/api/help/history')->assertNoContent();
        $this->getJson('/api/help')->assertJsonCount(0, 'history');
        $this->ask('Where is my class?')->assertOk();
        $this->postJson('/api/logout')->assertOk();
        $this->actingAs($this->student)->getJson('/api/help')->assertJsonCount(0, 'history');
    }

    public function test_session_content_is_encrypted_and_erased_on_expiry_or_a_role_change(): void
    {
        config(['services.lesson_ai.key' => null, 'session.lifetime' => 5]);
        $this->actingAs($this->teacher);
        $this->ask('Where is my section?')->assertOk();
        $this->assertStringNotContainsString('Where is my section?', DB::table('help_conversations')->value('turns'));
        $this->travel(6)->minutes();
        $this->getJson('/api/help')->assertJsonCount(0, 'history');
        $this->artisan('help:expire')->assertSuccessful();
        $this->assertDatabaseCount('help_conversations', 0);
        $this->ask('Where is my section?')->assertOk();
        $this->teacher->update(['role' => 'program_head']);
        $this->assertDatabaseCount('help_conversations', 0);
        $this->actingAs($this->teacher->fresh())->getJson('/api/help')->assertJsonCount(0, 'history');
    }

    public function test_provider_outage_uses_the_actual_guide_and_never_blocks_staff(): void
    {
        Http::fake(['api.openai.com/*' => Http::response([], 503)]);
        $this->actingAs($this->teacher);
        $this->ask('How do I assign a lesson?')->assertOk()->assertJsonPath('turn.kind', 'guide')->assertJsonCount(1, 'turn.citations');
        $this->postJson('/api/support/threads', $this->newMessage('technical'))->assertOk();
    }

    public function test_only_published_assigned_readings_can_reach_the_provider(): void
    {
        $this->grantSectionSafetyException($this->section);
        $this->actingAs($this->student);
        $assignment = SpeciesAssignment::with('package')->where('class_id', $this->section->id)->where('active', true)->firstOrFail();
        $key = 'lesson-'.$assignment->species_package_id.'-'.$this->section->id;
        Http::fake(['api.openai.com/*' => Http::response([], 503)]);
        $this->ask('What are the gills?', $key)->assertOk()->assertJsonPath('turn.citations.0.id', $key);
        Http::assertSent(function ($request) {
            $source = json_decode($request['input'], true);
            return !isset($source['quiz']) && !str_contains($request['input'], '"options"') && !str_contains($request['input'], '"answer"');
        });
        $assignment->update(['active' => false]);
        $this->ask('What are the gills?', $key)->assertForbidden();
        $this->getJson('/api/help')->assertJsonCount(0, 'history');
        Http::assertSentCount(1);
    }

    public function test_opening_real_questions_and_getting_technical_help_preserves_assessments(): void
    {
        $a = SpeciesAssignment::where('class_id', $this->section->id)->where('active', true)->firstOrFail();
        $questions = [['id' => 'q1', 'prompt' => 'Private exam prompt', 'options' => ['choice A','choice B'], 'answer' => 'choice B']];
        $study = AssessmentStudy::create(['class_id' => $this->section->id, 'species_package_id' => $a->species_package_id,
            'author_id' => $this->teacher->id, 'title' => 'Synthetic assessment', 'instrument_version' => 'v1', 'status' => 'active',
            'pre_questions' => $questions, 'post_questions' => $questions]);
        $this->actingAs($this->student);
        $first = $this->getJson("/api/paired-assessments/{$study->id}/pre/questions")->assertOk()->assertJsonMissingPath('questions.0.answer')->json('helpToken');
        $otherTab = $this->postJson('/api/help/assessments')->assertOk()->json('token');
        $this->ask('What is the correct answer?')->assertOk()->assertJsonPath('technical', true);
        $this->getJson('/api/help/records')->assertJsonPath('technical', true)->assertJsonMissingPath('rows');
        $this->deleteJson('/api/help/assessments/'.$otherTab)->assertNoContent();
        $this->getJson('/api/help')->assertJsonPath('technical', true)->assertJsonCount(0, 'sources');
        $this->putJson('/api/help/assessments/'.$first)->assertNoContent();
        $this->deleteJson('/api/help/assessments/'.$first)->assertNoContent();
        $this->getJson('/api/help')->assertJsonPath('technical', false);
        $this->assertSame($questions, $study->fresh()->pre_questions);
        $this->assertDatabaseCount('assessment_attempts', 0);
        $this->assertDatabaseCount('lesson_results', 0);
        Http::assertNothingSent();
    }

    public function test_local_records_follow_person_section_and_course_boundaries(): void
    {
        $head = User::factory()->create(['role' => 'program_head']);
        $outside = LearningClass::create(['code' => 'OTHER', 'name' => 'Other course section', 'status' => 'active',
            'course_id' => Course::create(['code' => 'OTHER', 'name' => 'Other course'])->id]);
        $other = User::factory()->create();
        ClassEnrollment::create(['class_id' => $outside->id, 'user_id' => $other->id, 'status' => 'active']);
        foreach ([[$this->student,$this->section,4], [$other,$outside,2]] as [$student,$section,$score]) {
            LessonResult::create(['user_id' => $student->id, 'class_id' => $section->id, 'lesson_key' => 'Fixture lesson',
                'score' => $score, 'total' => 5, 'completed_at' => now()]);
        }
        $this->actingAs($this->student)->getJson('/api/help/records')->assertJsonCount(1, 'rows')->assertJsonPath('rows.0.score', 4);
        $this->getJson('/api/help/records?learnerId='.$other->id)->assertForbidden();
        $this->actingAs($this->teacher)->getJson('/api/help/records?classId='.$outside->id)->assertForbidden();
        $this->getJson('/api/help/records?learnerId='.$this->student->id)->assertOk()->assertJsonCount(1, 'rows');
        $this->actingAs($head)->getJson('/api/help/records')->assertOk()->assertJsonCount(1, 'rows');
        $this->getJson('/api/help/records?classId='.$outside->id)->assertForbidden();
        $this->actingAs($this->admin)->getJson('/api/help/records')->assertOk()->assertJsonCount(2, 'rows');
        Http::assertNothingSent();
    }

    public function test_staff_conversations_are_private_retry_safe_and_follow_current_assignments(): void
    {
        $this->actingAs($this->student);
        $data = $this->newMessage();
        $id = $this->postJson('/api/support/threads', $data)->assertOk()->json('id');
        $this->postJson('/api/support/threads', $data)->assertJsonPath('id', $id);
        $this->assertDatabaseCount('support_messages', 1);
        $this->assertStringNotContainsString($data['message'], DB::table('support_messages')->value('body'));
        $this->assertStringNotContainsString($data['message'], WorkspaceNotification::where('type','StaffSupport')->firstOrFail()->summary);
        $url = '/api/support/threads/'.$id;
        foreach ([$this->admin, User::factory()->create(['role'=>'program_head']), User::factory()->create()] as $stranger) {
            $this->actingAs($stranger)->getJson($url)->assertNotFound();
            $this->getJson('/api/support/threads')->assertJsonCount(0, 'threads');
            $this->patchJson($url, ['closed' => true])->assertNotFound();
        }
        $reply = ['message' => 'Reply from your teacher', 'requestId' => (string) Str::uuid()];
        $this->actingAs($this->teacher)->postJson($url.'/messages', $reply)->assertNoContent();
        $this->postJson($url.'/messages', $reply)->assertNoContent();
        $this->assertDatabaseCount('support_messages', 2);
        $this->patchJson($url, ['closed' => true])->assertNoContent();
        $this->actingAs($this->student)->postJson($url.'/messages', ['message' => 'Another', 'requestId' => (string) Str::uuid()])->assertConflict();
        $this->patchJson($url, ['closed' => false])->assertNoContent();
        ClassInstructor::where('user_id',$this->teacher->id)->delete();
        $this->actingAs($this->teacher)->getJson($url)->assertNotFound();
        $this->postJson($url.'/messages', $reply)->assertNotFound();
        $this->actingAs($this->admin)->getJson($url)->assertOk()->assertJsonPath('thread.destination', 'Administrator support team');
        $this->actingAs($this->student)->postJson('/api/support/threads', [...$data, 'requestId' => (string) Str::uuid()])->assertConflict();
    }

    public function test_recipient_selection_and_ninety_day_cleanup(): void
    {
        $this->actingAs($this->student);
        $second = User::factory()->create(['role'=>'instructor']);
        ClassInstructor::create(['class_id'=>$this->section->id,'user_id'=>$second->id]);
        $this->getJson('/api/support/destinations?category=academic')->assertJsonCount(2, 'destinations');
        $this->getJson('/api/support/destinations?category=technical')->assertJsonPath('destinations.0.key', 'admin');
        $this->postJson('/api/support/threads', [...$this->newMessage(), 'destination'=>'admin'])->assertConflict();
        $closed = $this->postJson('/api/support/threads', $this->newMessage('account'))->json('id');
        $open = $this->postJson('/api/support/threads', $this->newMessage('account'))->json('id');
        $this->actingAs($this->admin)->patchJson('/api/support/threads/'.$closed, ['closed'=>true])->assertNoContent();
        $this->travel(89)->days(); $this->artisan('support:prune')->assertSuccessful();
        $this->assertDatabaseCount('support_threads', 2);
        $this->travel(2)->days(); $this->artisan('support:prune')->assertSuccessful();
        $this->assertNull(SupportThread::find($closed));
        $this->assertNotNull(SupportThread::find($open));
        $this->assertDatabaseCount('support_messages', 1);
        $this->assertFalse(WorkspaceNotification::where('event_key', 'like', 'support-'.$closed.'-%')->exists());
    }
}
