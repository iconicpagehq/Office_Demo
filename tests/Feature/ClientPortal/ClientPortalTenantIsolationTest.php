<?php

namespace Tests\Feature\ClientPortal;

use Laravel\Sanctum\Sanctum;
use App\Models\ContentPlatformSchedule;
use App\Models\ContentPost;
use App\Models\Project;

class ClientPortalTenantIsolationTest extends ClientPortalTestCase
{
    public function test_dashboard_and_projects_are_customer_scoped_and_expose_only_safe_progress_data(): void
    {
        $firstCustomer = $this->customer(['name' => 'First Client']);
        $secondCustomer = $this->customer(['name' => 'Second Client']);
        $otherCustomer = $this->customer(['name' => 'Other Client']);
        $user = $this->portalUser([$firstCustomer, $secondCustomer]);

        $project = $this->project($firstCustomer, ['title' => 'Website Launch']);
        $this->task($project, 'completed');
        $this->task($project, 'completed');
        $this->task($project, 'cancelled', ['title' => 'Internal cancelled task']);
        $this->task($project, 'open');
        $secondProject = $this->project($secondCustomer, ['title' => 'Brand Refresh']);

        $hidden = $this->project($firstCustomer, ['title' => 'Hidden Project', 'client_visible' => false]);
        $archived = $this->project($firstCustomer, ['title' => 'Archived Project', 'status' => 'archived']);
        $other = $this->project($otherCustomer, ['title' => 'Other Customer Project']);

        Sanctum::actingAs($user);

        $overview = $this->getJson('/api/v1/client/overview')->assertOk()->assertCachedPrivately()
            ->assertJsonPath('data.projects.count', 2)
            ->assertJsonPath('data.projects.average_progress', 25);
        $this->assertEqualsCanonicalizing(
            [$project->id, $secondProject->id],
            array_column($overview->json('data.projects.recent'), 'id')
        );

        $index = $this->getJson('/api/v1/client/projects')->assertOk();
        $this->assertEqualsCanonicalizing(
            [$project->id, $secondProject->id],
            array_column($index->json('data.items'), 'id')
        );

        $this->getJson("/api/v1/client/projects/{$project->id}")->assertOk()->assertCachedPrivately()
            ->assertJsonPath('data.progress', 50)
            ->assertJsonPath('data.client_update', 'Client-safe progress update')
            ->assertDontSee('Internal project description')
            ->assertDontSee('Internal task description')
            ->assertDontSee('Internal cancelled task');

        $this->getJson("/api/v1/client/projects/{$secondProject->id}")
            ->assertOk()->assertJsonPath('data.progress', 0);

        foreach ([$hidden, $archived, $other] as $inaccessible) {
            $this->getJson("/api/v1/client/projects/{$inaccessible->id}")
                ->assertNotFound()->assertCachedPrivately();
        }

        $this->getJson("/api/v1/client/projects?customer={$otherCustomer->id}")->assertNotFound();
        $this->getJson("/api/v1/client/projects?customer[]={$firstCustomer->id}")->assertNotFound();
        $this->getJson('/api/v1/client/overview?customer=not-an-id')->assertNotFound();
    }

    public function test_project_filters_are_applied_after_tenant_scoping(): void
    {
        $customer = $this->customer();
        $otherCustomer = $this->customer();
        $user = $this->portalUser([$customer]);
        $matching = $this->project($customer, [
            'title' => 'Matching Launch',
            'client_update' => 'Design phase complete',
            'status' => 'active',
        ]);
        $this->project($customer, ['title' => 'Different Project', 'status' => 'completed']);
        $this->project($otherCustomer, [
            'title' => 'Matching Launch',
            'client_update' => 'Design phase complete',
            'status' => 'active',
        ]);

        Sanctum::actingAs($user);
        $response = $this->getJson("/api/v1/client/projects?customer={$customer->id}&search=Design+phase&status=active")
            ->assertOk();

        $this->assertSame([$matching->id], array_column($response->json('data.items'), 'id'));
    }

    public function test_social_feed_only_shows_visible_scheduled_or_published_posts_for_assigned_customers(): void
    {
        $customer = $this->customer();
        $otherCustomer = $this->customer();
        $user = $this->portalUser([$customer]);

        $scheduled = $this->contentPost($customer, ['title' => 'Scheduled Client Post']);
        $scheduled->platformSchedules()->create([
            'platform' => 'instagram',
            'scheduled_at' => now()->addDay(),
            'status' => 'scheduled',
        ]);
        $published = $this->contentPost($customer, [
            'title' => 'Published Client Post',
            'status' => 'published',
            'published_at' => now()->subDay(),
            'published_url' => 'https://instagram.com/p/client-update',
        ]);
        $published->platformSchedules()->create([
            'platform' => 'linkedin',
            'published_at' => now()->subDay(),
            'status' => 'published',
            'published_url' => 'https://linkedin.com/posts/client-update',
        ]);

        $hidden = $this->contentPost($customer, ['client_visible' => false]);
        $draft = $this->contentPost($customer, ['status' => 'idea']);
        $failed = $this->contentPost($customer, ['status' => 'failed']);
        $other = $this->contentPost($otherCustomer);
        $deleted = $this->contentPost($customer);
        $deleted->delete();

        Sanctum::actingAs($user);

        $index = $this->getJson('/api/v1/client/content')->assertOk()->assertCachedPrivately()
            ->assertDontSee('Confidential internal notes')
            ->assertDontSee('Confidential publishing notes');
        $this->assertEqualsCanonicalizing(
            [$scheduled->id, $published->id],
            array_column($index->json('data.items'), 'id')
        );

        $this->getJson("/api/v1/client/content/{$published->id}")->assertOk()
            ->assertJsonPath('data.caption', 'Client-facing caption')
            ->assertJsonPath('data.published_url', 'https://instagram.com/p/client-update')
            ->assertDontSee('Confidential internal notes')
            ->assertDontSee('Confidential publishing notes');

        foreach ([$hidden, $draft, $failed, $other, $deleted] as $inaccessible) {
            $this->getJson("/api/v1/client/content/{$inaccessible->id}")
                ->assertNotFound()->assertCachedPrivately();
        }

        $query = http_build_query([
            'customer' => $customer->id,
            'platform' => 'linkedin',
            'status' => 'published',
            'date_from' => now()->subDays(2)->format('Y-m-d'),
            'date_to' => now()->format('Y-m-d'),
            'search' => 'Client-facing',
        ]);
        $filtered = $this->getJson("/api/v1/client/content?{$query}")->assertOk();
        $this->assertSame([$published->id], array_column($filtered->json('data.items'), 'id'));

        $this->getJson("/api/v1/client/content?customer={$otherCustomer->id}")->assertNotFound();
    }

    public function test_unsafe_external_urls_are_not_sent_to_the_portal(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer]);
        $post = $this->contentPost($customer, [
            'status' => 'published',
            'published_at' => now(),
            'published_url' => 'javascript:alert(document.cookie)',
        ]);
        $post->platformSchedules()->create([
            'platform' => 'instagram',
            'status' => 'published',
            'published_url' => 'https://username:password@example.com/post',
        ]);
        $post->update(['drive_link' => 'https://username@example.com/folder']);
        $post->platformSchedules()->create([
            'platform' => 'facebook',
            'status' => 'published',
            'published_url' => 'https://example.com/post?by=team@example.com',
        ]);
        $project = $this->project($customer);
        $project->deliverables()->create(['title' => 'Design file', 'proof_url' => 'https://username:password@example.com/proof']);
        $project->deliverables()->create(['title' => 'Live page', 'proof_url' => 'https://example.com/proof']);

        Sanctum::actingAs($user);
        $response = $this->getJson("/api/v1/client/content/{$post->id}")->assertOk()
            ->assertDontSee('javascript:alert', false)
            ->assertDontSee('username', false)
            ->assertJsonPath('data.drive_link', null);
        $links = array_column($response->json('data.platform_schedules'), 'published_url', 'platform');
        $this->assertNull($links['instagram']);
        $this->assertSame('https://example.com/post?by=team@example.com', $links['facebook']);
        $deliverables = $this->getJson("/api/v1/client/projects/{$project->id}")->assertOk()->json('data.deliverables');
        $this->assertEqualsCanonicalizing([null, 'https://example.com/proof'], array_column($deliverables, 'proof_url'));
    }

    public function test_disabled_customer_is_removed_from_portal_scope_immediately(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer]);
        $project = $this->project($customer);
        $post = $this->contentPost($customer);
        $media = $this->media($post);

        Sanctum::actingAs($user);
        $this->getJson("/api/v1/client/projects/{$project->id}")->assertOk();
        $customer->update(['portal_enabled' => false]);

        foreach (['overview', "projects/{$project->id}", "content/{$post->id}", "media/{$media->id}"] as $path) {
            $response = $this->getJson("/api/v1/client/{$path}");
            $this->assertContains($response->status(), [403, 404], $path);
        }
    }

    public function test_client_role_cannot_mutate_staff_records(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer]);
        $project = $this->project($customer);
        $originalTitle = $project->title;

        $this->actingAs($user)->post(route('projects.store'), [
            'title' => 'Client Created Project',
        ])->assertRedirect(route('portal.dashboard'));
        $this->actingAs($user)->patch(route('projects.update', $project), [
            'title' => 'Client Updated Project',
            'status' => 'active',
        ])->assertRedirect(route('portal.dashboard'));
        $this->actingAs($user)->get(route('admin.client-reporting.index'))
            ->assertRedirect(route('portal.dashboard'));

        $this->assertSame($originalTitle, $project->refresh()->title);
        $this->assertDatabaseMissing('projects', ['title' => 'Client Created Project']);
    }
}
