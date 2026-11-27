<?php

namespace Tests\Feature;

use App\Models\ClassEnrollment;
use App\Models\LearningClass;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WorkspaceTablePagingTest extends TestCase
{
    use RefreshDatabase;

    public function test_filtered_roster_pages_retain_sort_and_only_include_enrolled_students(): void
    {
        $this->seed(DatabaseSeeder::class);
        $section = LearningClass::firstOrFail();
        for ($i = 1; $i <= 13; $i++) {
            $student = User::factory()->create(['role' => 'student', 'first_name' => 'Table', 'last_name' => sprintf('Learner%02d', $i)]);
            if ($i < 13) ClassEnrollment::create(['class_id' => $section->id, 'user_id' => $student->id, 'status' => 'active']);
        }
        $this->actingAs(User::where('role', 'admin')->firstOrFail());
        $path = '/api/admin/roster?table=students&q=Table%20Learner&perPage=10&sortColumn=0&direction=desc';
        $first = $this->getJson($path)->assertOk()->assertJsonPath('total', 12)->assertJsonCount(10, 'rows')
            ->assertJsonPath('rows.0.name', 'Table Learner12')->json('rows');
        $second = $this->getJson($path.'&page=2')->assertOk()->assertJsonCount(2, 'rows')
            ->assertJsonPath('rows.0.name', 'Table Learner02')->json('rows');
        $this->assertSame([], array_values(array_intersect(array_column($first, 'id'), array_column($second, 'id'))));
        $this->getJson($path.'&page=30')->assertOk()->assertJsonPath('page', 2);
        $this->getJson('/api/admin/roster?table=students&perPage=900')->assertUnprocessable();
        $this->getJson('/api/classes?table=sections&q=FISHBIO')->assertOk()->assertJsonStructure(['rows', 'total', 'lastPage']);
        $this->getJson('/api/admin/roster?table=section-overview')->assertOk()->assertJsonStructure(['rows', 'total']);
    }

    public function test_paged_lists_observe_staff_roles_and_section_access(): void
    {
        $this->seed(DatabaseSeeder::class);
        $class = LearningClass::firstOrFail();
        $outside = User::factory()->create(['role' => 'instructor', 'status' => 'active']);
        $this->actingAs($outside)->getJson('/api/classes?table=classes')->assertOk()->assertJsonPath('total', 0);
        $this->getJson('/api/classes?table=section-students&classId='.$class->id)->assertNotFound();
        $this->getJson('/api/classes?table=sections')->assertForbidden();
        $this->getJson('/api/admin/pending-instructors')->assertForbidden();
        $this->actingAs(User::where('role', 'instructor')->firstOrFail());
        foreach (['/api/classes?table=activities', '/api/species?table=content', '/api/learning-modules?table=safety-records'] as $path) {
            $this->getJson($path)->assertOk()->assertJsonStructure(['rows', 'page', 'total', 'lastPage']);
        }
        $this->actingAs(User::where('role', 'student')->firstOrFail());
        $this->getJson('/api/classes?table=classes')->assertForbidden();
        $this->getJson('/api/admin/roster?table=students')->assertForbidden();
        $this->getJson('/api/classes')->assertOk()->assertJsonStructure(['classes']);
    }
}
