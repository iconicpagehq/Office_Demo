<?php

namespace Tests\Feature\Tasks;

use App\Models\User;
use App\Support\Navigation;
use Tests\Feature\Rbac\RbacTestCase;

class BrandsNavigationTest extends RbacTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    public function test_only_admin_sees_the_brands_button(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRbacRole('admin');
        $manager = User::factory()->create(['is_active' => true, 'department' => 'development', 'designation' => 'Engineering Manager']);
        $manager->assignRbacRole('manager');

        $this->assertTrue(Navigation::can($admin->fresh(), 'client_brands.view'));
        $this->assertFalse(Navigation::can($manager->fresh(), 'client_brands.view'));

        $labels = collect(config('navigation.sections'))->flatMap(fn ($section) => Navigation::itemsFor($section, $admin->fresh()))->pluck('label');
        $this->assertContains('Brands', $labels);
    }

    /** The calls the Brands drill-down page makes, with the same fields it sends. */
    public function test_drill_down_page_calls_work_for_admin(): void
    {
        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRbacRole('admin');
        $admin = $admin->fresh();
        $customer = \App\Models\Customer::create(['name' => 'Mansi', 'company' => 'Stylist Co', 'email' => 'client@example.test', 'phone' => '0000000000', 'status' => 'active', 'created_by' => $admin->id]);

        $this->actingAs($admin)->getJson('/api/customers?page=1&sort=name_asc')->assertOk()
            ->assertJsonPath('data.data.0.display_name', 'Stylist Co')
            ->assertJsonPath('data.meta.last_page', 1);

        $this->actingAs($admin)->postJson('/api/projects', [
            'title' => 'Website', 'department' => 'development', 'due_date' => '',
            'client_name' => 'Stylist Co', 'customer_id' => $customer->id, 'project_type' => 'client',
        ])->assertOk();
        $project = \App\Models\Project::firstOrFail();

        $this->actingAs($admin)->postJson('/api/tasks', [
            'title' => 'Home page', 'assigned_to' => null, 'priority' => 'medium', 'due_date' => null,
            'project_id' => $project->id, 'department' => 'development',
        ])->assertSuccessful();
        $task = \App\Models\Task::firstOrFail();

        $this->actingAs($admin)->patchJson("/api/tasks/{$task->id}/status", ['status' => 'in_progress'])->assertOk();

        $this->actingAs($admin)->getJson('/api/projects')->assertOk()
            ->assertJsonPath('data.projects.0.customer_id', $customer->id)
            ->assertJsonPath('data.projects.0.tasks.0.status', 'in_progress');
    }
}
