<?php

namespace Tests\Feature\ClientPortal;

use App\Models\Department;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

class ProjectPortalToggleTest extends ClientPortalTestCase
{
    public function test_staff_can_show_and_hide_a_project_on_the_portal(): void
    {
        $customer = $this->customer();
        $project = $this->project($customer, ['client_visible' => false]);
        Sanctum::actingAs($this->staff);

        $url = "/api/projects/{$project->id}/client-visibility";
        $this->postJson($url, ['client_visible' => true])->assertOk();
        $this->assertTrue((bool) $project->refresh()->client_visible);
        $this->postJson($url, ['client_visible' => false])->assertOk();
        $this->assertFalse((bool) $project->refresh()->client_visible);
    }

    public function test_editing_a_project_keeps_its_portal_settings(): void
    {
        $customer = $this->customer();
        $project = $this->project($customer);
        Sanctum::actingAs($this->staff);

        $this->putJson("/api/projects/{$project->id}", ['title' => 'Renamed Project', 'status' => 'active', 'customer_id' => $customer->id])->assertOk();

        $this->assertTrue((bool) $project->refresh()->client_visible);
        $this->assertSame('Client-safe progress update', $project->client_update);
    }

    public function test_a_project_without_a_customer_cannot_be_shown(): void
    {
        $project = $this->project($this->customer(), ['client_visible' => false, 'customer_id' => null]);
        Sanctum::actingAs($this->staff);

        $this->postJson("/api/projects/{$project->id}/client-visibility", ['client_visible' => true])->assertUnprocessable();
    }

    public function test_only_the_department_head_or_an_admin_may_toggle(): void
    {
        $head = User::factory()->create(['department' => 'development']);
        $member = User::factory()->create(['department' => 'development']);
        foreach ([$head, $member] as $user) {
            $user->assignRbacRole('manager');
        }
        Department::updateOrCreate(['name' => 'Development'], ['manager_id' => $head->id]);
        $project = $this->project($this->customer(), ['department' => 'development', 'client_visible' => false]);
        $url = "/api/projects/{$project->id}/client-visibility";

        Sanctum::actingAs($member->fresh());
        $this->postJson($url, ['client_visible' => true])->assertForbidden();

        Sanctum::actingAs($head->fresh());
        $this->postJson($url, ['client_visible' => true])->assertOk();
    }

    public function test_a_client_cannot_change_visibility(): void
    {
        $customer = $this->customer();
        $project = $this->project($customer);
        Sanctum::actingAs($this->portalUser([$customer]));

        $this->postJson("/api/projects/{$project->id}/client-visibility", ['client_visible' => false])->assertForbidden();
        $this->assertTrue((bool) $project->refresh()->client_visible);
    }
}
