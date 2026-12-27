<?php

namespace Tests\Feature\ClientPortal;

use App\Models\Brand;
use App\Models\ContentPost;
use App\Models\Project;
use App\Models\User;
use App\Rbac\Rbac;
use App\Services\ContentCalendarService;
use Laravel\Sanctum\Sanctum;

class ContentSharingPhaseOneTest extends ClientPortalTestCase
{
    public function test_marketing_roles_can_share_a_post_without_portal_administration(): void
    {
        $brand = Brand::create(['customer_id' => $this->customer()->id, 'name' => 'Shared Brand']);

        foreach (['marketing', 'marketing_manager'] as $role) {
            $user = User::factory()->create(['department' => 'marketing']);
            $user->assignRbacRole($role);
            $user = $user->fresh();

            $this->actingAs($user)->postJson(route('content.posts.store'), [
                'brand_id' => $brand->id,
                'title' => "Shared by {$role}",
                'post_type' => 'single_image',
                'client_visible' => '1',
            ])->assertCreated();

            $this->assertTrue(ContentPost::where('title', "Shared by {$role}")->firstOrFail()->client_visible);
            $this->assertFalse($user->can('client_reporting.manage'));
        }
    }

    public function test_migration_grants_share_without_removing_other_permissions(): void
    {
        $role = \Spatie\Permission\Models\Role::findByName('marketing', Rbac::GUARD);
        $role->revokePermissionTo('content.share');
        $role->givePermissionTo('content.reports');
        $before = $role->permissions()->pluck('name')->all();

        (require database_path('migrations/2026_12_25_130000_add_content_share_permission.php'))->up();

        $after = $role->fresh()->permissions()->pluck('name')->all();
        $this->assertEqualsCanonicalizing([...$before, 'content.share'], $after);
    }

    public function test_portal_receives_the_drive_link_only_for_its_own_web_links(): void
    {
        $customer = $this->customer();
        $mine = $this->contentPost($customer, ['drive_link' => 'https://drive.google.com/file/d/mine']);
        $unsafe = $this->contentPost($customer, ['drive_link' => 'javascript:alert(1)']);
        $theirs = $this->contentPost($this->customer(), ['drive_link' => 'https://drive.google.com/file/d/theirs']);
        Sanctum::actingAs($this->portalUser([$customer]));

        $this->getJson("/api/v1/client/content/{$mine->id}")
            ->assertOk()->assertJsonPath('data.drive_link', 'https://drive.google.com/file/d/mine');
        $this->getJson("/api/v1/client/content/{$unsafe->id}")
            ->assertOk()->assertJsonPath('data.drive_link', null);
        $this->getJson("/api/v1/client/content/{$theirs->id}")->assertNotFound();
    }

    public function test_project_posts_never_reuse_another_customers_brand(): void
    {
        $first = $this->customer();
        $second = $this->customer();
        $firstBrand = Brand::create(['customer_id' => $first->id, 'name' => 'Website Redesign']);
        $project = $this->project($second, ['title' => 'Website Redesign']);
        $data = ['project_id' => $project->id, 'title' => 'From project'];

        $post = app(ContentCalendarService::class)->createPost($data, $this->staff);
        $again = app(ContentCalendarService::class)->createPost($data, $this->staff);

        $this->assertSame($second->id, $post->client_id);
        $this->assertNotSame($firstBrand->id, $post->brand_id);
        $this->assertSame($post->brand_id, $again->brand_id);
    }
}
