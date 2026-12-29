<?php

namespace Tests\Feature\ClientPortal;

use App\Models\Department;
use App\Models\Project;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

class ProjectTypeTest extends ClientPortalTestCase
{
    public function test_a_client_project_needs_a_client(): void
    {
        Sanctum::actingAs($this->staff);
        $this->postJson('/api/projects', ['title' => 'Client Site', 'project_type' => 'client'])
            ->assertUnprocessable()->assertJsonValidationErrors('customer_id');

        $customer = $this->customer();
        $this->postJson('/api/projects', ['title' => 'Client Site', 'project_type' => 'client', 'customer_id' => $customer->id])->assertOk();
        $this->assertSame($customer->id, Project::where('title', 'Client Site')->firstOrFail()->customer_id);
    }

    public function test_an_inhouse_project_has_no_client_and_stays_off_the_portal(): void
    {
        Sanctum::actingAs($this->staff);
        $this->postJson('/api/projects', ['title' => 'Office Tool', 'project_type' => 'inhouse', 'customer_id' => $this->customer()->id])->assertOk();

        $project = Project::where('title', 'Office Tool')->firstOrFail();
        $this->assertNull($project->customer_id);
        $this->assertFalse((bool) $project->client_visible);
    }

    public function test_a_department_head_can_pick_any_client(): void
    {
        $head = User::factory()->create(['department' => 'development']);
        $head->assignRbacRole('manager');
        Department::updateOrCreate(['name' => 'Development'], ['manager_id' => $head->id]);
        $customer = $this->customer();
        Sanctum::actingAs($head->fresh());

        $index = $this->getJson('/api/projects')->assertOk()->assertJsonPath('data.abilities.choose_type', true);
        $this->assertContains($customer->id, array_column($index->json('data.customers'), 'id'));
        $this->postJson('/api/projects', ['title' => 'Head Project', 'project_type' => 'client', 'customer_id' => $customer->id])->assertOk();
    }
}
