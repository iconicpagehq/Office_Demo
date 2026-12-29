<?php

namespace Tests\Feature\Tasks;

use App\Models\Project;
use App\Models\User;
use Tests\Feature\Rbac\RbacTestCase;

class ProjectDuplicateNameTest extends RbacTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function adminUser(): User
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRbacRole('admin');

        return $admin->fresh();
    }

    private function form(array $attributes = []): array
    {
        return $attributes + ['title' => 'Stylist Priya', 'client_name' => 'Mansi', 'department' => 'marketing', 'status' => 'active'];
    }

    public function test_same_name_for_same_client_and_department_is_refused(): void
    {
        $admin = $this->adminUser();
        $this->actingAs($admin)->postJson('/api/projects', $this->form())->assertOk();

        // Case, spacing and a different description or date do not make it a new project.
        $this->actingAs($admin)->postJson('/api/projects', $this->form(['title' => ' stylist PRIYA ', 'description' => 'again', 'due_date' => '2026-12-31']))
            ->assertStatus(422)->assertJsonValidationErrors('title');

        $this->actingAs($admin)->postJson('/api/projects', $this->form(['department' => 'development']))->assertOk();
        $this->actingAs($admin)->postJson('/api/projects', $this->form(['client_name' => 'Onkar']))->assertOk();
        $this->assertSame(3, Project::count());
    }

    public function test_older_duplicates_stay_editable_but_renaming_into_one_is_refused(): void
    {
        $admin = $this->adminUser();
        $first = Project::create($this->form(['created_by' => $admin->id]));
        Project::create($this->form(['created_by' => $admin->id]));
        $other = Project::create($this->form(['title' => 'Bushare', 'created_by' => $admin->id]));

        $this->actingAs($admin)->patchJson("/api/projects/{$first->id}", $this->form(['description' => 'edited']))->assertSuccessful();
        $this->actingAs($admin)->patchJson("/api/projects/{$other->id}", $this->form())->assertStatus(422);
        $this->assertSame('Bushare', $other->fresh()->title);
    }
}
