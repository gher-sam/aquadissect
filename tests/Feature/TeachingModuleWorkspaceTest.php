<?php

namespace Tests\Feature;

use App\Models\ClassEnrollment;
use App\Models\ClassInstructor;
use App\Models\Course;
use App\Models\LearningClass;
use App\Models\TeachingModuleVersion;
use App\Models\User;
use App\Services\CloneRefresher;
use App\Services\DelayedCloneApplier;
use App\Services\TeachingModuleImports;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use ZipArchive;

class TeachingModuleWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/teaching-modules';

    private function actor(string $role): User
    {
        return User::factory()->create(['role' => $role, 'first_name' => 'Example', 'last_name' => 'Participant']);
    }

    private function content(): array
    {
        return ['title' => 'Specimen observation', 'objectives' => ['Describe external features.'], 'sections' => [
            ['heading' => 'Observation', 'body' => 'Sketch the fin.', 'studentVisible' => true],
            ['heading' => 'Preparation', 'body' => 'Private preparation checklist.', 'studentVisible' => false],
        ], 'teacherNotes' => 'Private facilitation notes.', 'teacherVerdict' => 'Private model feedback.',
            'aiAssisted' => ['verdict'], 'simulation' => ['title' => 'Choose an observation', 'nodes' => [
                ['id' => 'one', 'prompt' => 'Which record will you examine?', 'choices' => [
                    ['label' => 'View the drawing', 'feedback' => 'Compare the outlines.', 'next' => 'two'],
                    ['label' => 'Finish', 'feedback' => 'Return to the module.', 'next' => null],
                ]],
                ['id' => 'two', 'prompt' => 'Describe the outline.', 'choices' => []],
            ]]];
    }

    public function test_versions_require_independent_review_and_scope_reads_and_downloads_to_the_section(): void
    {
        $owner = $this->actor('instructor');
        $reviewer = $this->actor('instructor');
        $admin = $this->actor('admin');
        $student = $this->actor('student');
        $course = Course::firstOrCreate(['code' => 'MB-304L'], ['name' => 'Fish Biology']);
        $section = LearningClass::create(['course_id' => $course->id, 'code' => 'MODULE-A', 'name' => 'Section A', 'status' => 'active']);
        $outside = LearningClass::create(['course_id' => $course->id, 'code' => 'MODULE-B', 'name' => 'Section B', 'status' => 'active']);
        ClassInstructor::create(['class_id' => $section->id, 'user_id' => $owner->id]);
        $enrollment = ClassEnrollment::create(['class_id' => $section->id, 'user_id' => $student->id, 'status' => 'active']);
        $content = $this->content();
        $this->getJson(self::API)->assertUnauthorized();
        $this->actingAs($student)->postJson(self::API, ['content' => $content])->assertForbidden();
        $draft = $this->actingAs($owner)->postJson(self::API, ['content' => $content])->assertCreated()
            ->assertJsonPath('module.canEdit', true)->assertJsonPath('module.revision', 1)->json('module');
        $path = self::API.'/'.$draft['id'];
        $this->getJson(self::API)->assertOk()->assertJsonMissingPath('modules.0.content')
            ->assertJsonPath('sections.0.id', $section->id);
        $this->actingAs($reviewer)->getJson($path)->assertForbidden();
        $this->actingAs($student)->getJson($path)->assertForbidden();
        $this->actingAs($owner)->putJson($path, ['revision' => 1, 'content' => $content])->assertOk()
            ->assertJsonPath('module.revision', 2);
        $this->putJson($path, ['revision' => 1, 'content' => ['title' => 'Stale change']])->assertConflict();
        $this->postJson($path.'/submit', ['revision' => 2])->assertOk()->assertJsonPath('module.status', 'review');
        $this->putJson($path, ['revision' => 3, 'content' => $content])->assertConflict();
        $approval = ['decision' => 'approved', 'notes' => 'Synthetic test review', 'evidenceReference' => 'Synthetic test record'];
        $this->postJson($path.'/review', ['revision' => 3] + $approval)->assertForbidden();
        $this->actingAs($admin)->postJson($path.'/publish', ['revision' => 3])->assertConflict();
        $this->actingAs($reviewer)->getJson($path)->assertOk()->assertJsonPath('module.canReview', true)
            ->assertJsonPath('module.canExportTeacher', false)->assertJsonPath('module.content.teacherNotes', $content['teacherNotes']);
        $this->getJson($path.'/export/pptx?edition=teacher')->assertForbidden();
        $this->postJson($path.'/review', ['revision' => 3, 'decision' => 'approved', 'notes' => 'Synthetic evidence missing'])
            ->assertJsonValidationErrors('evidenceReference');
        $this->postJson($path.'/review', ['revision' => 3] + $approval)->assertOk()->assertJsonPath('module.status', 'approved');
        $this->actingAs($admin)->postJson($path.'/publish', ['revision' => 4])->assertOk()->assertJsonPath('module.status', 'published');
        $this->actingAs($reviewer)->getJson($path)->assertOk()->assertJsonMissingPath('module.content.teacherNotes')
            ->assertJsonMissing(['body' => $content['sections'][1]['body']]);
        $this->actingAs($student)->getJson($path)->assertForbidden();
        $this->actingAs($owner)->postJson($path.'/assign', ['revision' => 5, 'classIds' => [$outside->id]])->assertForbidden();
        $this->postJson($path.'/assign', ['revision' => 5, 'classIds' => [$section->id]])->assertOk()
            ->assertJsonPath('module.assignments.0.classId', $section->id);
        $this->actingAs($student)->getJson(self::API)->assertOk()->assertJsonCount(1, 'modules');
        $this->getJson($path.'?classId='.$outside->id)->assertForbidden();
        $this->getJson($path.'?classId='.$section->id)->assertOk()->assertJsonCount(1, 'module.content.sections')
            ->assertJsonMissingPath('module.content.teacherNotes')->assertJsonMissingPath('module.content.teacherVerdict')
            ->assertJsonMissingPath('module.content.aiAssisted')->assertJsonPath('module.reviewEvidence', '');
        $export = $this->getJson($path.'/export/pptx?edition=student')->assertOk();
        $this->assertStringContainsString('Sketch the fin.', $export->getContent());
        foreach ([$content['teacherNotes'], $content['teacherVerdict'], $content['sections'][1]['body']] as $private) {
            $this->assertStringNotContainsString($private, $export->getContent());
        }
        $this->getJson($path.'/export/pptx?edition=teacher')->assertForbidden();
        $this->getJson($path.'/original')->assertForbidden();
        $next = $this->actingAs($owner)->postJson($path.'/revise', ['revision' => 6])->assertCreated()
            ->assertJsonPath('module.moduleId', $draft['moduleId'])->assertJsonPath('module.version', 2)
            ->assertJsonCount(0, 'module.assignments')->json('module.id');
        $this->postJson($path.'/revise', ['revision' => 6])->assertConflict();
        $this->actingAs($student)->getJson(self::API.'/'.$next)->assertForbidden();
        $this->getJson($path)->assertOk();
        $nextPath = self::API.'/'.$next;
        $this->actingAs($owner)->putJson($nextPath, ['revision' => 1, 'content' => array_replace($content, ['title' => 'Updated observations'])])->assertOk();
        $this->postJson($nextPath.'/submit', ['revision' => 2])->assertOk();
        $this->actingAs($reviewer)->postJson($nextPath.'/review', ['revision' => 3] + $approval)->assertOk();
        $this->actingAs($admin)->postJson($nextPath.'/publish', ['revision' => 4])->assertOk();
        $this->actingAs($student)->getJson($nextPath)->assertForbidden();
        $this->actingAs($owner)->postJson($nextPath.'/assign', ['revision' => 5, 'classIds' => [$section->id]])->assertOk();
        $this->postJson($path.'/assign', ['revision' => 7, 'classIds' => [$section->id]])->assertConflict();
        $this->actingAs($student)->getJson($path)->assertForbidden();
        $this->getJson($nextPath)->assertOk()->assertJsonPath('module.title', 'Updated observations');
        $enrollment->update(['status' => 'archived']);
        $this->getJson(self::API)->assertJsonCount(0, 'modules');
        $this->getJson($path.'/export/pptx')->assertForbidden();
        $this->assertDatabaseHas('clone_outbox', ['table_name' => 'teaching_module_assignments', 'operation' => 'create']);
        $this->assertDatabaseHas('clone_outbox', ['table_name' => 'teaching_module_versions', 'operation' => 'update']);
    }

    public function test_supplemental_version_and_private_content_replay_after_the_clone_delay_and_refresh(): void
    {
        config(['database.connections.sqlite_clone.database' => ':memory:', 'delayed-clone.connection' => 'sqlite_clone']);
        DB::purge('sqlite_clone');
        try {
            Artisan::call('migrate', ['--database' => 'sqlite_clone', '--force' => true]);
            $owner = $this->actor('instructor');
            $this->actingAs($owner)->postJson(self::API, ['content' => $this->content()])->assertCreated();
            $applier = app(DelayedCloneApplier::class);
            $this->assertSame(0, $applier->applyEligible()['applied']);
            $this->travel(13)->hours();
            $this->assertSame(0, $applier->applyEligible()['failed']);
            $clone = DB::connection('sqlite_clone');
            $row = $clone->table('teaching_module_versions')->first();
            $this->assertSame('Private facilitation notes.', json_decode($row->content, true)['teacherNotes']);
            $counts = app(CloneRefresher::class)->refresh();
            $this->assertSame(1, $counts['teaching_module_versions']);
            $this->assertSame($row->content, $clone->table('teaching_module_versions')->first()->content);
        } finally {
            DB::purge('sqlite_clone');
        }
    }

    public function test_incomplete_work_and_disconnected_or_cyclic_practice_stay_out_of_review(): void
    {
        $this->actingAs($this->actor('instructor'));
        $content = $this->content();
        $path = self::API.'/'.$this->postJson(self::API, ['content' => ['title' => 'Initial draft']])->assertCreated()->json('module.id');
        $this->postJson($path.'/submit', ['revision' => 1])->assertUnprocessable();
        $content['simulation']['nodes'][0]['choices'][0]['next'] = 'one';
        $this->putJson($path, ['revision' => 1, 'content' => $content])->assertUnprocessable();
        $content['simulation']['nodes'][0]['choices'][0]['next'] = null;
        $this->putJson($path, ['revision' => 1, 'content' => $content])->assertUnprocessable();
        $content['simulation'] = [];
        $this->putJson($path, ['revision' => 1, 'content' => $content])->assertUnprocessable();
        $content['simulation'] = null;
        $content['sections'][0]['body'] = '';
        $this->putJson($path, ['revision' => 1, 'content' => $content])->assertOk();
        $this->postJson($path.'/submit', ['revision' => 2])->assertUnprocessable();
        $content['sections'][0]['images'] = [['data' => 'data:image/png;base64,'.base64_encode('Unrecognized image')]];
        $this->putJson($path, ['revision' => 2, 'content' => $content])->assertUnprocessable();
        $this->assertDatabaseCount('teaching_module_versions', 1);
    }

    public function test_import_preview_is_private_expiring_confirmed_once_and_retains_the_exact_original(): void
    {
        Storage::fake('local');
        $owner = $this->actor('instructor');
        $peer = $this->actor('instructor');
        $path = tempnam(sys_get_temp_dir(), 'teaching-doc-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Prepared lesson material</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $bytes = file_get_contents($path);
        unlink($path);
        $preview = $this->actingAs($owner)->postJson(self::API.'/import', ['file' => UploadedFile::fake()->createWithContent('prepared.docx', $bytes)])
            ->assertOk()->assertJsonPath('format', 'docx')->assertJsonPath('manualTranscription', false)->json();
        $this->assertDatabaseCount('teaching_modules', 0);
        $request = ['content' => $preview['content'], 'importToken' => $preview['importToken']];
        $this->postJson(self::API, $request)->assertJsonValidationErrors('confirmImport');
        $request['confirmImport'] = true;
        $this->actingAs($peer)->postJson(self::API, $request)->assertJsonValidationErrors('importToken');
        $id = $this->actingAs($owner)->postJson(self::API, $request)->assertCreated()->assertJsonPath('module.hasOriginal', true)
            ->assertJsonMissingPath('module.original')->json('module.id');
        $this->postJson(self::API, $request)->assertJsonValidationErrors('importToken');
        $response = $this->get(self::API.'/'.$id.'/original')->assertDownload('module-original.docx');
        $this->assertSame($bytes, file_get_contents($response->baseResponse->getFile()->getPathname()));
        $this->actingAs($peer)->getJson(self::API.'/'.$id.'/original')->assertForbidden();
        $stale = $this->actingAs($owner)->postJson(self::API.'/import', ['file' => UploadedFile::fake()->createWithContent('prepared.docx', $bytes)])
            ->assertOk()->json('importToken');
        $this->travel(25)->hours();
        $this->postJson(self::API, array_replace($request, ['importToken' => $stale]))->assertJsonValidationErrors('importToken');
        app(TeachingModuleImports::class)->expire();
        $this->assertDatabaseCount('teaching_module_imports',0);
        Storage::disk('local')->assertExists(TeachingModuleVersion::findOrFail($id)->original['path']);
        $this->assertCount(1,Storage::disk('local')->allFiles('teaching-modules/originals'));
    }
}
