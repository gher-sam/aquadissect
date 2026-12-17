<?php

namespace Tests\Feature;

use App\Models\LearningClass;
use App\Models\Species;
use App\Models\SpeciesAssignment;
use App\Models\SpeciesPackage;
use App\Models\User;
use App\Services\SpeciesPackageContent;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class InitialSpeciesTest extends TestCase
{
    use RefreshDatabase;

    private function draft(): array
    {
        $credit = ['source' => 'Synthetic test fixture', 'method' => 'Hand-drawn or digital illustration', 'license' => 'QA only'];
        $part = ['summary' => 'Synthetic function', 'system' => 'Example system', 'task' => 'Select the example.', 'detail' => 'Engineering example only.'];

        return [
            'commonName' => 'QA specimen', 'scientificName' => 'Fixture '.Str::lower(Str::random(12)), 'taxonomicGroup' => 'QA',
            'title' => 'QA guided activity', 'description' => 'Synthetic fixture', 'safety' => 'Test use only.',
            'duration' => 10, 'objective' => 'Recognize the example.',
            'credits' => ['natural' => $credit, 'external' => $credit, 'internal' => $credit],
            'references' => [['title' => 'Fixture', 'url' => 'https://example.org/fixture']],
            'structures' => [
                $part + ['name' => 'Custom outside', 'layer' => 'external', 'points' => [[10,10],[90,10],[50,80]]],
                $part + ['name' => 'Custom inside', 'layer' => 'internal', 'points' => [], 'reason' => 'Synthetic shape is obscured.'],
            ],
            'questions' => [['id' => 'q-test', 'question' => 'Which example?', 'options' => ['Example A','Example B'], 'answer' => 'Example B']],
        ];
    }

    private function save(array $draft)
    {
        $data = ['draft' => json_encode($draft, JSON_THROW_ON_ERROR)];
        foreach (['natural', 'external', 'internal'] as $layer) {
            $data[$layer] = UploadedFile::fake()->image('fixture.png', 100, 60);
        }

        return $this->post('/api/admin/species', $data, ['Accept' => 'application/json']);
    }

    public function test_only_active_administrators_can_start_species_or_upload_a_first_archive(): void
    {
        $before = Species::count();
        foreach (['student', 'program_head', 'instructor'] as $role) {
            $this->actingAs(User::factory()->create(['role' => $role, 'status' => 'active']));
            $this->postJson('/api/admin/species')->assertForbidden();
            $this->postJson('/api/admin/species-packages')->assertForbidden();
        }
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'pending']));
        $this->postJson('/api/admin/species')->assertForbidden();
        $this->assertSame($before, Species::count());
    }

    public function test_invalid_outlines_questions_and_references_leave_no_species_or_packages(): void
    {
        $this->actingAs(User::factory()->create(['role' => 'admin', 'status' => 'active']));
        $before = [Species::count(), SpeciesPackage::count()];
        foreach ([
            'structures.0.points' => [[10,10],[30,30],[10,30],[30,10]],
            'structures.1.reason' => '',
            'questions.0.answer' => 'Unlisted',
            'credits.natural.license' => '',
            'references.0.url' => 'https://name@example.org',
        ] as $key => $bad) {
            $draft = $this->draft();
            data_set($draft, $key, $bad);
            $this->save($draft)->assertUnprocessable();
            $this->assertDirectoryDoesNotExist(storage_path('app/private/species-packages/'.Str::slug($draft['scientificName']).'/1.0.0'));
        }
        $this->assertSame($before, [Species::count(), SpeciesPackage::count()]);
    }

    public function test_custom_lesson_is_private_until_review_publication_assignment_and_safety(): void
    {
        $this->seed(DatabaseSeeder::class);
        $admin = User::whereRole('admin')->firstOrFail();
        $teacher = User::whereRole('instructor')->firstOrFail();
        $student = User::whereRole('student')->firstOrFail();
        $section = LearningClass::findOrFail($student->classEnrollments()->value('class_id'));
        $draft = $this->draft();
        $draft['status'] = 'published';
        $draft['credits']['internal']['method'] = 'AI-assisted or AI-generated illustration';
        $this->actingAs($admin);
        $id = $this->save($draft)->assertCreated()->assertJsonPath('package.status', 'draft')
            ->assertJsonPath('package.isCurrent', false)->assertJsonPath('package.catalogVisible', true)->json('package.id');
        $package = SpeciesPackage::findOrFail($id);
        $path = storage_path('app/private/'.$package->archive_path);
        try {
            $this->assertSame($admin->id, $package->imported_by);
            $history = '/api/species?table=content&species='.$package->species->slug;
            $this->getJson($history)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.id', $id);
            $this->getJson('/api/species?table=content&species[]=bad')->assertUnprocessable();
            $head = User::factory()->create(['role' => 'program_head', 'status' => 'active']);
            $this->actingAs($head)->getJson($history)->assertOk()->assertJsonPath('total', 0);
            $this->actingAs($teacher)->getJson($history)->assertOk()->assertJsonPath('total', 0);
            $this->actingAs($student)->getJson($history)->assertForbidden();
            $this->actingAs($admin);
            $this->assertSame(0, SpeciesAssignment::where('species_package_id', $id)->count());
            $this->assertSame(0, $package->reviews()->count());
            $manifest = app(SpeciesPackageContent::class)->manifest($package);
            $this->assertTrue($manifest['assetProvenance']['internal']['aiGenerated']);
            $this->assertSame('image/webp', $manifest['assetRecords']['natural']['mimeType']);
            $this->assertSame($manifest['assetRecords']['external']['sha256'], $manifest['contentData']['anatomy']['regionMaps']['external']['imageSha256']);
            $this->assertSame('Custom outside', $manifest['contentData']['anatomy']['regionMaps']['external']['parts']['part-1']['label']);
            $this->assertSame('Synthetic shape is obscured.', $manifest['contentData']['anatomy']['regionMaps']['internal']['unmapped']['part-2']);
            $this->assertSame([0,40,100,100], $manifest['contentData']['lesson']['stepDepths']);
            $this->assertSame(['part-2'], $manifest['contentData']['lesson']['steps'][2]['targets']);
            $this->assertSame('quiz', $manifest['contentData']['lesson']['steps'][3]['kind']);
            $this->save($draft)->assertUnprocessable();
            $url = "/api/species/{$package->species->slug}/packages/{$id}/manifest?classId={$section->id}";
            $this->actingAs($teacher)->getJson($url)->assertForbidden();
            $this->actingAs($student)->getJson($url)->assertForbidden();
            $this->actingAs($admin)->postJson("/api/admin/species-packages/$id/submit")->assertOk();
            $this->actingAs($head)->getJson($history)->assertOk()->assertJsonPath('total', 1)->assertJsonPath('rows.0.id', $id);
            $this->actingAs($admin);
            $review = ['decision' => 'approved', 'notes' => 'Synthetic QA test only.', 'evidenceReference' => 'QA fixture only', 'curriculumAlignmentConfirmed' => true, 'safetyReviewConfirmed' => true];
            $this->postJson("/api/staff/species-packages/$id/review", $review)->assertUnprocessable();
            $this->actingAs($teacher)->postJson("/api/staff/species-packages/$id/review", $review)->assertOk();
            $this->actingAs($admin)->postJson("/api/admin/species-packages/$id/publish")->assertOk();
            $this->actingAs($student)->getJson($url)->assertForbidden();
            $this->actingAs($teacher)->postJson("/api/instructor/classes/{$section->id}/assignments", ['speciesPackageId' => $id])->assertOk();
            $this->actingAs($student)->getJson($url)->assertUnprocessable();
            $this->grantSectionSafetyException($section);
            $this->getJson($url)->assertOk();
            $this->postJson("/api/lessons/{$manifest['lessonKey']}/attempts", [
                'packageId' => $id, 'packageVersion' => '1.0.0', 'classId' => $section->id,
                'clientAttemptUuid' => Str::uuid()->toString(), 'completedAt' => now()->subMinute()->toIso8601String(),
                'source' => 'online', 'answers' => ['q-test' => 'Example B'],
            ])->assertCreated()->assertJsonPath('result.score', 1);
        } finally {
            File::deleteDirectory($path);
        }
    }
}
