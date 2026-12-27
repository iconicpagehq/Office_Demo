<?php

namespace Tests\Feature\ClientPortal;

use App\Models\Brand;
use App\Models\ContentMonthlyPlan;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\User;
use Laravel\Sanctum\Sanctum;

class ContentMonthlyPlanTest extends ClientPortalTestCase
{
    private Customer $client;
    private Brand $brand;
    private User $manager;
    private User $portal;
    private string $month;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = $this->customer();
        $this->brand = Brand::create(['customer_id' => $this->client->id, 'name' => 'Plan Brand', 'is_active' => true]);
        $this->manager = $this->marketing('marketing_manager');
        $this->portal = $this->portalUser([$this->client]);
        $this->month = now()->addMonthNoOverflow()->format('Y-m');
    }

    private function marketing(string $role): User
    {
        $user = User::factory()->create(['department' => 'marketing']);
        $user->assignRbacRole($role);

        return $user->fresh();
    }

    private function planPost(string $status = 'planned', array $attributes = []): ContentPost
    {
        return $this->contentPost($this->client, array_merge([
            'brand_id' => $this->brand->id,
            'status' => $status,
            'client_visible' => false,
            'scheduled_at' => $this->month . '-10 11:00:00',
        ], $attributes));
    }

    private function send(?User $as = null)
    {
        Sanctum::actingAs($as ?? $this->manager);

        return $this->postJson('/api/content/monthly-plans/send', ['brand_id' => $this->brand->id, 'month' => $this->month]);
    }

    private function sentPlan(): ContentMonthlyPlan
    {
        $this->send()->assertOk();

        return ContentMonthlyPlan::firstOrFail();
    }

    private function asClient(?User $user = null): void
    {
        Sanctum::actingAs($user ?? $this->portal);
    }

    private function url(ContentMonthlyPlan $plan, string $suffix = ''): string
    {
        return "/api/v1/client/monthly-plans/{$plan->id}{$suffix}";
    }

    private function fingerprint(ContentMonthlyPlan $plan): string
    {
        return $this->getJson($this->url($plan))->assertOk()->json('data.fingerprint');
    }

    public function test_only_a_manager_can_send_and_only_ready_posts_go(): void
    {
        $ready = $this->planPost('planned');
        $reviewed = $this->planPost('pending_review');
        $idea = $this->planPost('idea');
        $internalRejection = $this->planPost('changes_requested');
        $otherMonth = $this->planPost('planned', ['scheduled_at' => now()->addMonths(3)]);

        $this->send($this->marketing('marketing'))->assertForbidden();
        $this->send()->assertOk();

        foreach ([$ready, $reviewed] as $post) {
            $this->assertSame('pending_review', $post->refresh()->status);
            $this->assertTrue($post->client_visible);
        }
        foreach ([$idea, $internalRejection, $otherMonth] as $post) {
            $this->assertNull($post->refresh()->monthly_plan_id);
            $this->assertFalse($post->client_visible);
        }
        $this->assertSame(1, $this->portal->notifications()->count());
    }

    public function test_unapproved_posts_stay_hidden_until_they_are_in_a_sent_plan(): void
    {
        $internal = $this->planPost('pending_review', ['client_visible' => true]);
        $this->asClient();
        $this->getJson("/api/v1/client/content/{$internal->id}")->assertNotFound();

        $this->sentPlan();

        $this->asClient();
        $this->getJson("/api/v1/client/content/{$internal->id}")->assertOk();
    }

    public function test_the_overview_counts_what_awaits_the_client_and_crm_knows_who_approves(): void
    {
        $post = $this->planPost();
        $this->planPost();
        Sanctum::actingAs($this->manager);
        $this->getJson("/api/content/posts/{$post->id}")->assertOk()->assertJsonPath('data.post.needs_client_approval', true);
        $plan = $this->sentPlan();

        $this->asClient();
        $this->getJson('/api/v1/client/overview')->assertOk()
            ->assertJsonPath('data.content.awaiting_approval', 2)
            ->assertJsonPath('data.content.this_week', 0);

        $this->postJson($this->url($plan, '/approve'), ['fingerprint' => $this->fingerprint($plan)])->assertOk();
        $post->refresh()->update(['scheduled_at' => now()]);
        $post->refresh()->update(['status' => 'approved', 'approved_at' => now()]);
        $post->update(['status' => 'scheduled']);
        $this->getJson('/api/v1/client/overview')->assertOk()
            ->assertJsonPath('data.content.this_week', 1);
    }

    public function test_a_month_sheet_is_saved_once_and_a_first_link_keeps_the_approval(): void
    {
        $payload = ['brand_id' => $this->brand->id, 'month' => $this->month, 'rows' => [
            ['date' => $this->month . '-05', 'title' => 'Styling tip', 'post_type' => 'reel_short', 'platforms' => ['instagram']],
            ['date' => $this->month . '-07', 'title' => 'Full look', 'post_type' => 'carousel', 'platforms' => ['instagram']],
        ]];
        Sanctum::actingAs($this->manager);
        $this->postJson('/api/content/monthly-plans/sheet', $payload)->assertOk();
        $this->postJson('/api/content/monthly-plans/sheet', $payload)->assertOk();
        $this->assertSame(2, ContentPost::count());
        $this->getJson("/api/content/monthly-plans/sheet?brand_id={$this->brand->id}&month={$this->month}")
            ->assertOk()->assertJsonCount(2, 'data.rows')->assertJsonPath('data.rows.0.platforms.0', 'instagram');

        $plan = $this->sentPlan();
        $this->asClient();
        $this->postJson($this->url($plan, '/approve'), ['fingerprint' => $this->fingerprint($plan)])->assertOk();

        $post = ContentPost::orderBy('scheduled_at')->firstOrFail();
        $link = fn (string $url) => ['brand_id' => $this->brand->id, 'month' => $this->month, 'rows' => [['id' => $post->id, 'drive_link' => $url]]];
        Sanctum::actingAs($this->manager);
        $this->postJson('/api/content/monthly-plans/sheet', $link('https://drive.google.com/a'))->assertOk();
        $this->assertSame('scheduled', $post->refresh()->status);
        $this->assertNotNull($post->approved_at);

        $this->postJson('/api/content/monthly-plans/sheet', $link('https://drive.google.com/b'))->assertOk();
        $this->assertSame('pending_review', $post->refresh()->status);
        $this->assertNull($post->approved_at);
    }

    public function test_sheet_rows_outside_the_month_are_refused(): void
    {
        Sanctum::actingAs($this->manager);
        $this->postJson('/api/content/monthly-plans/sheet', ['brand_id' => $this->brand->id, 'month' => $this->month, 'rows' => [
            ['date' => now()->addMonthsNoOverflow(3)->format('Y-m-d'), 'title' => 'Later'],
        ]])->assertStatus(422);
        $this->assertSame(0, ContentPost::count());
    }

    public function test_approving_the_month_schedules_every_post(): void
    {
        $first = $this->planPost();
        $second = $this->planPost();
        $plan = $this->sentPlan();

        $this->asClient();
        $this->postJson($this->url($plan, '/approve'), ['fingerprint' => $this->fingerprint($plan)])
            ->assertOk()->assertJsonPath('data.status', 'approved');

        $this->assertSame('scheduled', $first->refresh()->status);
        $this->assertSame('scheduled', $second->refresh()->status);
        $this->assertDatabaseHas('content_approvals', ['content_post_id' => $first->id, 'reviewer_id' => $this->portal->id, 'action' => 'approved']);
        $this->assertSame(1, $this->manager->notifications()->count());
    }

    public function test_a_flagged_post_blocks_approval_until_fixed_and_sent_again(): void
    {
        $post = $this->planPost();
        $this->planPost();
        $plan = $this->sentPlan();

        $this->asClient();
        $this->postJson($this->url($plan, "/posts/{$post->id}/flag"), ['comment' => 'Use the new logo'])
            ->assertOk()->assertJsonFragment(['change_comment' => 'Use the new logo']);
        $this->postJson($this->url($plan, '/approve'), ['fingerprint' => $this->fingerprint($plan)])->assertUnprocessable();
        $this->postJson($this->url($plan, '/request-changes'), [])->assertOk();
        $this->postJson($this->url($plan, '/approve'), ['fingerprint' => $this->fingerprint($plan)])->assertUnprocessable();

        $this->send()->assertOk();
        $this->assertSame('pending_review', $post->refresh()->status);

        $this->asClient();
        $this->postJson($this->url($plan, '/approve'), ['fingerprint' => $this->fingerprint($plan)])->assertOk();
    }

    public function test_approval_is_refused_when_the_content_changed_after_it_was_opened(): void
    {
        $post = $this->planPost();
        $plan = $this->sentPlan();
        $this->asClient();
        $seen = $this->fingerprint($plan);

        $post->update(['caption' => 'Rewritten while the client was reading']);

        $this->postJson($this->url($plan, '/approve'), ['fingerprint' => $seen])->assertUnprocessable();
        $this->assertSame('pending_review', $post->refresh()->status);
    }

    public function test_a_post_added_after_approval_needs_its_own_approval(): void
    {
        $first = $this->planPost();
        $plan = $this->sentPlan();
        $this->asClient();
        $this->postJson($this->url($plan, '/approve'), ['fingerprint' => $this->fingerprint($plan)])->assertOk();

        $late = $this->planPost();
        $this->send()->assertOk();

        $this->assertSame('scheduled', $first->refresh()->status);
        $this->assertSame('pending_review', $late->refresh()->status);
        $this->assertSame(1, ContentMonthlyPlan::count());
        $this->assertSame('sent', $plan->refresh()->status);
    }

    public function test_another_customer_cannot_see_or_act_on_a_plan(): void
    {
        $post = $this->planPost();
        $plan = $this->sentPlan();
        $this->asClient($this->portalUser([$this->customer()]));

        $this->getJson('/api/v1/client/monthly-plans')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson($this->url($plan))->assertNotFound();
        $this->postJson($this->url($plan, '/approve'), ['fingerprint' => 'x'])->assertNotFound();
        $this->postJson($this->url($plan, '/request-changes'), ['note' => 'x'])->assertNotFound();
        $this->postJson($this->url($plan, "/posts/{$post->id}/flag"), ['comment' => 'x'])->assertNotFound();
        $this->getJson("/api/v1/client/content/{$post->id}")->assertNotFound();
        $this->assertSame('pending_review', $post->refresh()->status);
    }

    public function test_a_post_outside_the_plan_cannot_be_flagged(): void
    {
        $this->planPost();
        $outside = $this->planPost('scheduled', ['client_visible' => true]);
        $plan = $this->sentPlan();
        $this->asClient();

        $this->postJson($this->url($plan, "/posts/{$outside->id}/flag"), ['comment' => 'x'])->assertNotFound();
        $this->assertSame('scheduled', $outside->refresh()->status);
    }

    public function test_the_staff_overview_lists_flagged_comments(): void
    {
        $post = $this->planPost();
        $plan = $this->sentPlan();
        $this->asClient();
        $this->postJson($this->url($plan, "/posts/{$post->id}/flag"), ['comment' => 'Wrong date'])->assertOk();

        Sanctum::actingAs($this->manager);
        $this->getJson("/api/content/monthly-plans?month={$this->month}")
            ->assertOk()
            ->assertJsonPath('data.rows.0.plan.flagged.0.comment', 'Wrong date')
            ->assertJsonPath('data.can_send', true);
    }
}
