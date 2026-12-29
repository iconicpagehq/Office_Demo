<?php

namespace Tests\Feature\ClientPortal;

use App\Models\Brand;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\Project;
use App\Models\User;
use App\Rbac\Rbac;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class ClientPortalAdminControlsTest extends ClientPortalTestCase
{
    public function test_admin_can_provision_attach_deactivate_and_detach_portal_users(): void
    {
        $firstCustomer = $this->customer(['portal_enabled' => false]);
        $secondCustomer = $this->customer();

        $this->actingAs($this->staff)
            ->patch(route('admin.client-reporting.customers.portal.update', $firstCustomer), ['enabled' => true])
            ->assertRedirect();
        $this->assertTrue($firstCustomer->refresh()->portal_enabled);

        $this->actingAs($this->staff)
            ->post(route('admin.client-reporting.customers.users.store', $firstCustomer), [
                'name' => 'New Portal Client',
                'username' => 'New.Portal',
            ])
            ->assertRedirect();

        $user = User::where('username', 'new.portal')->firstOrFail();
        $this->assertTrue($user->hasRole(Rbac::CLIENT_REPORTING_ROLE));
        $this->assertTrue($user->is_active);
        $this->assertTrue(Hash::check('Client@12345', $user->password));
        $this->assertNull($user->email);
        $this->assertTrue($user->portalCustomers()->whereKey($firstCustomer->id)->exists());
        $this->assertSame(['client_reporting.view'], $user->getAllPermissions()->pluck('name')->all());

        $this->actingAs($this->staff)
            ->post(route('admin.client-reporting.customers.users.attach', $secondCustomer), ['user_id' => $user->id])
            ->assertRedirect();
        $this->assertTrue($user->portalCustomers()->whereKey($secondCustomer->id)->exists());

        $this->actingAs($this->staff)
            ->post(route('admin.client-reporting.customers.users.toggle', [$firstCustomer, $user]), ['activate' => false])
            ->assertRedirect();
        $this->assertFalse($user->refresh()->is_active);

        $this->actingAs($this->staff)
            ->delete(route('admin.client-reporting.customers.users.detach', [$secondCustomer, $user]))
            ->assertRedirect();
        $this->assertFalse($user->portalCustomers()->whereKey($secondCustomer->id)->exists());
        $this->assertDatabaseHas('audit_logs', ['action' => 'portal_user_created', 'module' => 'client_reporting']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'portal_user_attached', 'module' => 'client_reporting']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'portal_user_status_changed', 'module' => 'client_reporting']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'portal_user_detached', 'module' => 'client_reporting']);
    }

    public function test_username_is_suggested_from_the_name_and_stays_unique(): void
    {
        $url = '/api/admin/client-reporting/username-suggestion?name=Riya%20Sharma';

        $this->actingAs($this->staff, 'sanctum')->getJson($url)->assertOk()->assertJsonPath('data.username', 'riya.sharma');

        $this->portalUser([$this->customer()], ['username' => 'riya.sharma']);
        $this->actingAs($this->staff, 'sanctum')->getJson($url)->assertOk()->assertJsonPath('data.username', 'riya.sharma2');
    }

    public function test_portal_management_routes_require_the_manage_permission(): void
    {
        $customer = $this->customer();
        $user = $this->userWithPermissions(['customers.view']);

        $this->actingAs($user)->get(route('admin.client-reporting.index'))->assertForbidden();
        $this->actingAs($user)->post(route('admin.client-reporting.customers.users.store', $customer), [
            'name' => 'Unauthorized Client',
            'username' => 'unauthorized.portal',
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['username' => 'unauthorized.portal']);
    }

    public function test_locked_client_role_cannot_be_granted_staff_permissions(): void
    {
        $role = Role::findByName(Rbac::CLIENT_REPORTING_ROLE);

        $this->actingAs($this->staff)
            ->patch(route('admin.roles.update', $role), [
                'permissions' => [
                    'client_reporting' => ['view' => '1', 'manage' => '1'],
                    'content' => ['view' => '1', 'create' => '1'],
                ],
            ])
            ->assertSessionHas('error');

        $this->assertSame(['client_reporting.view'], $role->refresh()->permissions->pluck('name')->all());
    }

    public function test_only_portal_managers_can_change_project_portal_visibility(): void
    {
        $customer = $this->customer();
        $employee = $this->userWithPermissions(['tasks.create']);

        $this->actingAs($employee)->post(route('projects.store'), [
            'title' => 'Restricted Portal Project',
            'customer_id' => $customer->id,
            'client_visible' => '1',
            'client_update' => 'Cannot share this',
        ])->assertForbidden();
        $this->assertDatabaseMissing('projects', ['title' => 'Restricted Portal Project']);

        $this->actingAs($this->staff)->post(route('projects.store'), [
            'title' => 'Shared Portal Project',
            'customer_id' => $customer->id,
            'client_visible' => '1',
            'client_update' => 'Initial safe update',
        ])->assertRedirect();

        $project = Project::where('title', 'Shared Portal Project')->firstOrFail();
        $this->assertTrue($project->client_visible);
        $this->assertSame($customer->id, $project->customer_id);
        $this->assertNotNull($project->client_updated_at);

        $project->update(['created_by' => $employee->id, 'client_visible' => false]);
        $this->actingAs($employee)->patch(route('projects.update', $project), [
            'title' => $project->title,
            'status' => 'active',
            'client_visible' => '1',
        ])->assertForbidden();
        $this->assertFalse($project->refresh()->client_visible);

        $this->actingAs($this->staff)->patch(route('projects.update', $project), [
            'title' => $project->title,
            'status' => 'active',
            'customer_id' => $customer->id,
            'client_visible' => '1',
            'client_update' => 'Updated safe update',
        ])->assertRedirect();
        $project->refresh();
        $this->assertTrue($project->client_visible);
        $this->assertSame('Updated safe update', $project->client_update);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'project_client_portal_updated',
            'module' => 'projects',
            'record_id' => $project->id,
        ]);
    }

    public function test_only_portal_managers_can_change_content_portal_visibility(): void
    {
        $customer = $this->customer();
        $brand = Brand::create(['customer_id' => $customer->id, 'name' => 'Visibility Brand']);
        $manager = $this->userWithPermissions(['content.view', 'content.create', 'content.edit']);

        $this->actingAs($manager)->post(route('content.posts.store'), [
            'brand_id' => $brand->id,
            'title' => 'Unauthorized Visible Post',
            'post_type' => 'single_image',
            'client_visible' => '1',
        ])->assertSessionHasErrors('client_visible');
        $this->assertDatabaseMissing('content_posts', ['title' => 'Unauthorized Visible Post']);

        $this->actingAs($this->staff)->post(route('content.posts.store'), [
            'brand_id' => $brand->id,
            'title' => 'Visible Managed Post',
            'post_type' => 'single_image',
            'status' => 'planned',
            'scheduled_at' => now()->addDay(),
            'client_visible' => '1',
        ])->assertRedirect();
        $post = ContentPost::where('title', 'Visible Managed Post')->firstOrFail();
        $this->assertTrue($post->client_visible);
        $this->assertSame($customer->id, $post->client_id);

        $this->actingAs($manager)->patch(route('content.posts.update', $post), [
            'title' => $post->title,
            'post_type' => $post->post_type,
            'client_visible' => '0',
        ])->assertSessionHasErrors('client_visible');
        $this->assertTrue($post->refresh()->client_visible);

        $this->actingAs($this->staff)->patch(route('content.posts.update', $post), [
            'title' => $post->title,
            'post_type' => $post->post_type,
            'client_visible' => '0',
        ])->assertRedirect();
        $this->assertFalse($post->refresh()->client_visible);
    }

    public function test_client_visible_content_requires_a_customer(): void
    {
        $brand = Brand::create(['name' => 'Customerless Brand']);

        $this->actingAs($this->staff)->post(route('content.posts.store'), [
            'brand_id' => $brand->id,
            'title' => 'Customerless Visible Post',
            'post_type' => 'single_image',
            'client_visible' => '1',
        ])->assertSessionHasErrors('client_visible');
        $this->assertDatabaseMissing('content_posts', ['title' => 'Customerless Visible Post']);
    }
}
