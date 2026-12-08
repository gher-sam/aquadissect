<?php

namespace Tests\Feature;

use App\Models\LearningClass;
use App\Models\LessonResult;
use App\Models\SpeciesPackage;
use App\Models\User;
use App\Services\FormativeKnowledgeCheck;
use App\Services\SpeciesPackageArchive;
use App\Services\SpeciesPackageContent;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;
use ZipArchive;

class KnowledgeCheckRevisionTest extends TestCase
{
    use RefreshDatabase;

    public function test_instructor_revises_formative_questions_and_only_the_assigned_version_grades_new_attempts(): void
    {
        $this->seed(DatabaseSeeder::class);
        $source = SpeciesPackage::whereHas('species', fn ($q) => $q->where('slug', 'tilapia'))->where('is_current', true)->firstOrFail();
        $teacher = User::where('role', 'instructor')->firstOrFail();
        $admin = User::where('role', 'admin')->firstOrFail();
        $student = User::where('role', 'student')->firstOrFail();
        $head = User::factory()->create(['role' => 'program_head', 'status' => 'active']);
        $section = LearningClass::where('code', 'FISHBIO-101')->firstOrFail();
        $this->grantSectionSafetyException($section);
        $content = app(SpeciesPackageContent::class);
        $oldQuiz = $content->manifest($source)['contentData']['quiz'];
        $oldKey = array_column($oldQuiz['questions'], 'answer', 'id');
        $attemptUrl = '/api/lessons/'.$source->manifest['lessonKey'].'/attempts';
        $oldAttempt = ['packageId' => $source->id, 'packageVersion' => $source->version, 'clientAttemptUuid' => (string) Str::uuid(),
            'classId' => $section->id, 'source' => 'offline', 'completedAt' => now()->subMinute()->toIso8601String(), 'answers' => $oldKey];
        $this->actingAs($student)->postJson($attemptUrl, $oldAttempt)->assertCreated()->assertJsonPath('result.score', count($oldKey));
        $url = "/api/staff/species-packages/{$source->id}/knowledge-check-revisions";
        $version = '7.8.'.random_int(100000, 999999);
        $items = [
            ['id' => $oldQuiz['questions'][0]['id'], 'question' => 'Revised example?', 'options' => ['A', 'B'], 'answer' => 'B'],
            ['id' => 'added', 'question' => 'Additional example?', 'options' => ['A', 'C'], 'answer' => 'C'],
        ];
        $body = ['version' => $version, 'questions' => $items];
        $this->postJson($url, $body)->assertForbidden();
        $this->actingAs($head)->postJson($url, $body)->assertForbidden();
        $path = storage_path("app/private/species-packages/tilapia/{$version}");
        $this->assertDirectoryDoesNotExist($path);
        try {
            $saved = $this->actingAs($teacher)->postJson($url, $body)->assertCreated()->assertJsonPath('package.status', 'draft');
            $draft = SpeciesPackage::findOrFail($saved->json('package.id'));
            $this->assertSame($items, $content->manifest($draft)['contentData']['quiz']['questions']);
            $this->assertSame($oldQuiz, $content->manifest($source)['contentData']['quiz']);
            $this->assertSame($source->manifest['viewer'], $draft->manifest['viewer']);
            $export = app(SpeciesPackageArchive::class)->download($draft)->getFile()->getPathname();
            try {
                $file = new UploadedFile($export, 'example.aqpack', 'application/zip', null, true);
                $this->post('/api/instructor/species-packages', ['package' => $file], ['Accept' => 'application/json'])
                    ->assertUnprocessable()->assertJsonValidationErrors('manifest');
                $manifest = $draft->manifest;
                unset($manifest['viewer']['optional3d']);
                $quizPath = $manifest['content']['quiz'];
                $invalidQuiz = json_encode(['formative' => true, 'questions' => [array_replace($items[0], ['answer' => 'missing'])]], JSON_THROW_ON_ERROR);
                $manifest['files'][$quizPath] = hash('sha256', $invalidQuiz);
                $zip = new ZipArchive;
                $zip->open($export);
                $zip->addFromString($quizPath, $invalidQuiz);
                $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
                $zip->close();
                $this->post('/api/instructor/species-packages', ['package' => $file], ['Accept' => 'application/json'])
                    ->assertUnprocessable()->assertJsonValidationErrors('questions.0.answer');
            } finally {
                File::delete($export);
            }
            $nonQuizHashes = fn ($m) => array_diff_key($m['files'], [$m['content']['quiz'] => null]);
            $this->assertSame($nonQuizHashes($source->manifest), $nonQuizHashes($draft->manifest));
            $this->postJson($url, $body)->assertUnprocessable();
            $this->assertDatabaseHas('species_assignments', ['class_id' => $section->id, 'species_package_id' => $source->id]);
            $manifestUrl = "/api/species/tilapia/packages/{$draft->id}/manifest?classId={$section->id}";
            $this->actingAs($student)->getJson($manifestUrl)->assertForbidden();
            $this->actingAs($teacher)->postJson("/api/instructor/species-packages/{$draft->id}/submit")->assertOk();
            $this->actingAs($admin)->postJson("/api/admin/species-packages/{$draft->id}/publish")->assertUnprocessable();
            $this->actingAs($head)->postJson("/api/staff/species-packages/{$draft->id}/review", ['decision' => 'approved',
                'notes' => 'Synthetic reviewer workflow test.', 'evidenceReference' => 'Synthetic fixture', 'curriculumAlignmentConfirmed' => true, 'safetyReviewConfirmed' => true])->assertOk();
            $this->actingAs($admin)->postJson("/api/admin/species-packages/{$draft->id}/publish")->assertOk();
            $this->actingAs($student)->getJson($manifestUrl)->assertForbidden();
            $this->actingAs($teacher)->postJson("/api/instructor/classes/{$section->id}/assignments", ['speciesPackageId' => $draft->id])->assertOk();
            $this->actingAs($student)->getJson($manifestUrl)->assertOk()->assertJsonCount(2, 'package.contentData.quiz.questions');
            $newAttempt = array_merge($oldAttempt, ['clientAttemptUuid' => (string) Str::uuid(), 'packageId' => $draft->id, 'packageVersion' => $draft->version]);
            foreach ([['q1' => 'A'], ['q1' => 'X', 'added' => 'C'], ['q1' => 'A', 'added' => 'C', 'other' => 'D']] as $invalid) {
                $this->postJson($attemptUrl, array_merge($newAttempt, ['answers' => $invalid]))->assertUnprocessable()->assertJsonValidationErrors('answers');
            }
            $this->postJson($attemptUrl, array_merge($newAttempt, ['answers' => ['q1' => 'A', 'added' => 'C']]))->assertCreated()->assertJsonPath('result.score', 1)->assertJsonPath('result.total', 2);
            $this->postJson($attemptUrl, $oldAttempt)->assertOk()->assertJsonPath('duplicate', true)->assertJsonPath('result.total', count($oldKey));
            $this->assertSame(1, LessonResult::where('attempt_uuid', $oldAttempt['clientAttemptUuid'])->count());
            $this->assertDatabaseCount('assessment_attempts', 0);
        } finally {
            File::deleteDirectory($path);
        }
    }

    public function test_question_editor_rejects_invalid_ids_choices_and_answer_keys(): void
    {
        $this->seed(DatabaseSeeder::class);
        $source = SpeciesPackage::where('status', 'published')->firstOrFail();
        $this->actingAs(User::where('role', 'instructor')->firstOrFail());
        $item = ['id' => 'q1', 'question' => 'Synthetic question?', 'options' => ['A', 'B'], 'answer' => 'B'];
        $cases = [
            [[], 'questions'],
            [[$item, $item], 'questions.0.id'],
            [[array_replace($item, ['id' => 'bad id'])], 'questions.0.id'],
            [[array_replace($item, ['options' => ['A', 'A']])], 'questions.0.options'],
            [[array_replace($item, ['answer' => 'missing'])], 'questions.0.answer'],
        ];
        foreach ($cases as [$questions, $field]) {
            $this->postJson("/api/staff/species-packages/{$source->id}/knowledge-check-revisions", ['version' => '7.8.1', 'questions' => $questions])
                ->assertUnprocessable()->assertJsonValidationErrors($field);
        }
    }

    public function test_historical_numeric_ids_and_unambiguous_padded_choices_remain_gradable(): void
    {
        $legacy = ['questions' => [['id' => 1, 'options' => ['A ', 'B'], 'answer' => 'A ']]];
        $this->assertSame(1, FormativeKnowledgeCheck::score($legacy, [1 => 'A']));
        $this->assertSame(0, FormativeKnowledgeCheck::score($legacy, [1 => 'B']));
    }
}
