<?php

namespace Tests\Feature\ClientPortal;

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
        $this->task($project, 'completed', ['title' => 'Internal completed task']);
        $this->task($project, 'completed', ['title' => 'Another internal completed task']);
        $this->task($project, 'cancelled', ['title' => 'Internal cancelled task']);
        $this->task($project, 'open', ['title' => 'Internal remaining task']);
        $secondProject = $this->project($secondCustomer, ['title' => 'Brand Refresh']);

        $hidden = $this->project($firstCustomer, ['title' => 'Hidden Project', 'client_visible' => false]);
        $archived = $this->project($firstCustomer, ['title' => 'Archived Project', 'status' => 'archived']);
        $other = $this->project($otherCustomer, ['title' => 'Other Customer Project']);

        $dashboard = $this->actingAs($user)->get(route('portal.dashboard'));
        $dashboard->assertOk()
            ->assertSee('Website Launch')
            ->assertSee('Brand Refresh')
            ->assertDontSee('Hidden Project')
            ->assertDontSee('Archived Project')
            ->assertDontSee('Other Customer Project')
            ->assertPrivateHeader();
        $this->assertSame(2, $dashboard->viewData('projectCount'));
        $this->assertSame(25, $dashboard->viewData('averageProgress'));

        $index = $this->actingAs($user)->get(route('portal.projects.index'));
        $index->assertOk()
            ->assertSee('Website Launch')
            ->assertSee('Brand Refresh')
            ->assertDontSee('Hidden Project')
            ->assertDontSee('Archived Project')
            ->assertDontSee('Other Customer Project');

        $detail = $this->actingAs($user)->get(route('portal.projects.show', $project));
        $detail->assertOk()
            ->assertSee('50%')
            ->assertSee('Client-safe progress update')
            ->assertDontSee('Internal project description')
            ->assertDontSee('Internal completed task')
            ->assertDontSee('Internal cancelled task')
            ->assertDontSee('Internal remaining task');

        $this->actingAs($user)->get(route('portal.projects.show', $secondProject))
            ->assertOk()->assertSee('0%');

        foreach ([$hidden, $archived, $other] as $inaccessible) {
            $this->actingAs($user)->get(route('portal.projects.show', $inaccessible))
                ->assertNotFound()->assertPrivateHeader();
        }

        $this->actingAs($user)->get(route('portal.projects.index', ['customer' => $otherCustomer->id]))
            ->assertNotFound();
        $this->actingAs($user)->get(route('portal.projects.index', ['customer' => [$firstCustomer->id]]))
            ->assertNotFound();
        $this->actingAs($user)->get(route('portal.dashboard', ['customer' => 'not-an-id']))
            ->assertNotFound();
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
        $this->project($otherCustomer, ['title' => 'Matching Launch', 'status' => 'active']);

        $response = $this->actingAs($user)->get(route('portal.projects.index', [
            'customer' => $customer->id,
            'search' => 'Design phase',
            'status' => 'active',
        ]));

        $response->assertOk()->assertSee('Matching Launch')->assertDontSee('Different Project');
        $this->assertSame([$matching->id], $response->viewData('projects')->pluck('id')->all());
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

        $hidden = $this->contentPost($customer, ['title' => 'Hidden Client Post', 'client_visible' => false]);
        $draft = $this->contentPost($customer, ['title' => 'Draft Client Post', 'status' => 'idea']);
        $failed = $this->contentPost($customer, ['title' => 'Failed Client Post', 'status' => 'failed']);
        $other = $this->contentPost($otherCustomer, ['title' => 'Other Customer Post']);
        $deleted = $this->contentPost($customer, ['title' => 'Deleted Client Post']);
        $deleted->delete();

        $index = $this->actingAs($user)->get(route('portal.social.index'));
        $index->assertOk()
            ->assertSee('Scheduled Client Post')
            ->assertSee('Published Client Post')
            ->assertDontSee('Hidden Client Post')
            ->assertDontSee('Draft Client Post')
            ->assertDontSee('Failed Client Post')
            ->assertDontSee('Other Customer Post')
            ->assertDontSee('Deleted Client Post')
            ->assertDontSee('Confidential internal notes')
            ->assertDontSee('Confidential publishing notes')
            ->assertPrivateHeader();

        $detail = $this->actingAs($user)->get(route('portal.social.show', $published));
        $detail->assertOk()
            ->assertSee('Client-facing caption')
            ->assertSee('https://instagram.com/p/client-update', false)
            ->assertDontSee('Confidential internal notes')
            ->assertDontSee('Confidential publishing notes');

        foreach ([$hidden, $draft, $failed, $other, $deleted] as $inaccessible) {
            $this->actingAs($user)->get(route('portal.social.show', $inaccessible))
                ->assertNotFound()->assertPrivateHeader();
        }

        $filtered = $this->actingAs($user)->get(route('portal.social.index', [
            'customer' => $customer->id,
            'platform' => 'linkedin',
            'status' => 'published',
            'date_from' => now()->subDays(2)->format('Y-m-d'),
            'date_to' => now()->format('Y-m-d'),
            'search' => 'Client-facing',
        ]));
        $filtered->assertOk()->assertSee('Published Client Post')->assertDontSee('Scheduled Client Post');
        $this->assertSame([$published->id], $filtered->viewData('posts')->pluck('id')->all());

        $this->actingAs($user)->get(route('portal.social.index', ['customer' => $otherCustomer->id]))
            ->assertNotFound();
    }

    public function test_unsafe_external_urls_are_not_rendered_in_portal_pages(): void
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

        $this->actingAs($user)->get(route('portal.social.show', $post))
            ->assertOk()
            ->assertDontSee('javascript:alert', false)
            ->assertDontSee('username:password', false);
    }

    public function test_disabled_customer_is_removed_from_portal_scope_immediately(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer]);
        $project = $this->project($customer);
        $post = $this->contentPost($customer);
        $media = $this->media($post);

        $this->actingAs($user)->get(route('portal.projects.show', $project))->assertOk();
        $customer->update(['portal_enabled' => false]);

        $this->actingAs($user)->get(route('portal.dashboard'))->assertNotFound();
        $this->actingAs($user)->get(route('portal.projects.show', $project))->assertNotFound();
        $this->actingAs($user)->get(route('portal.social.show', $post))->assertNotFound();
        $this->actingAs($user)->get(route('portal.media.show', $media))->assertNotFound();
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
