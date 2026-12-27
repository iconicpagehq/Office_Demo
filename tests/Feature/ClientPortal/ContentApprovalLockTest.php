<?php

namespace Tests\Feature\ClientPortal;

use App\Models\Brand;
use App\Models\ContentMonthlyPlan;
use App\Models\ContentPost;
use App\Models\Customer;
use App\Models\User;
use App\Services\ContentCalendarService;
use App\Services\ContentMonthlyPlanService;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class ContentApprovalLockTest extends ClientPortalTestCase
{
    private Customer $client;
    private Brand $brand;
    private User $portal;
    private ContentCalendarService $calendar;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->client = $this->customer();
        $this->brand = Brand::create(['customer_id' => $this->client->id, 'name' => 'Lock Brand', 'is_active' => true]);
        $this->portal = $this->portalUser([$this->client]);
        $this->calendar = app(ContentCalendarService::class);
    }

    private function draft(array $attributes = []): ContentPost
    {
        return $this->contentPost($this->client, array_merge([
            'brand_id' => $this->brand->id,
            'status' => 'planned',
            'client_visible' => false,
            'scheduled_at' => Carbon::parse('2027-03-10 11:00'),
        ], $attributes))->refresh();
    }

    private function clientApproved(): ContentPost
    {
        $post = $this->draft();
        $plans = app(ContentMonthlyPlanService::class);
        $plan = $plans->send($this->brand, Carbon::parse('2027-03-01'), $this->staff);
        $plans->approve($plan, $this->portal, $plans->fingerprint($plan));

        return $post->refresh();
    }

    private function marketer(): User
    {
        $user = User::factory()->create(['department' => 'marketing']);
        $user->assignRbacRole('marketing');

        return $user->fresh();
    }

    private function assertRefused(callable $action): void
    {
        try {
            $action();
            $this->fail('Expected the approval lock to refuse this.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }
    }

    private function assertNeedsApprovalAgain(ContentPost $post): void
    {
        $post->refresh();
        $this->assertSame('pending_review', $post->status);
        $this->assertNull($post->approved_at);
        $this->assertSame('sent', ContentMonthlyPlan::firstOrFail()->status);
    }

    public function test_an_unapproved_post_cannot_be_scheduled_or_published(): void
    {
        $post = $this->draft();

        foreach (['approved', 'scheduled', 'published'] as $status) {
            $this->assertRefused(fn () => $post->fresh()->update(['status' => $status]));
        }
        $this->assertRefused(fn () => $this->calendar->markPublished($post->fresh(), $this->staff));
        $this->assertRefused(fn () => $this->calendar->decideReview($post->fresh(), $this->staff, 'approved'));
        $this->assertRefused(fn () => $this->calendar->createPost(['brand_id' => $this->brand->id, 'title' => 'x', 'status' => 'scheduled', 'scheduled_at' => now()], $this->staff));
        $this->assertSame('planned', $post->refresh()->status);
    }

    public function test_client_approval_allows_publishing(): void
    {
        $post = $this->clientApproved();
        $this->assertSame('scheduled', $post->status);
        $this->assertNotNull($post->approved_at);

        $this->calendar->markPublished($post, $this->staff, null, 'https://example.com/p');
        $this->assertSame('published', $post->refresh()->status);
    }

    public function test_editing_the_caption_sends_it_back(): void
    {
        $post = $this->clientApproved();
        $this->calendar->updatePost($post, ['caption' => 'Different words'], $this->staff);
        $this->assertNeedsApprovalAgain($post);
        $this->assertSame('2027-03-10 11:00', $post->scheduled_at->format('Y-m-d H:i'));
    }

    public function test_moving_the_date_sends_it_back(): void
    {
        $post = $this->clientApproved();
        $this->calendar->reschedulePost($post, $this->staff, '2027-03-12 09:00');
        $this->assertNeedsApprovalAgain($post);
    }

    public function test_new_media_sends_it_back(): void
    {
        $post = $this->clientApproved();
        $this->calendar->uploadMedia($post, UploadedFile::fake()->create('new.png', 5, 'image/png'), $this->staff);
        $this->assertNeedsApprovalAgain($post);
    }

    public function test_resaving_the_same_content_keeps_approval(): void
    {
        $post = $this->clientApproved();
        $post->update(['caption' => "Line one\nLine two"]);
        $post->update(['status' => 'pending_review']);
        $plans = app(ContentMonthlyPlanService::class);
        $plan = ContentMonthlyPlan::firstOrFail();
        $plan->update(['status' => 'sent']);
        $plans->approve($plan, $this->portal, $plans->fingerprint($plan));

        $this->calendar->updatePost($post->refresh(), [
            'caption' => "Line one\r\nLine two",
            'assigned_to' => $this->staff->id,
            'status' => 'scheduled',
        ], $this->staff);

        $this->assertSame('scheduled', $post->refresh()->status);
        $this->assertNotNull($post->approved_at);
    }

    public function test_only_a_manager_can_turn_approval_off(): void
    {
        $post = $this->draft();
        $marketer = $this->marketer();

        $this->assertRefused(fn () => $this->calendar->updatePost($post, ['approval_required' => false], $marketer));
        $this->calendar->updatePost($post, ['approval_required' => false, 'status' => 'scheduled'], $this->staff);
        $this->assertSame('scheduled', $post->refresh()->status);
    }

    public function test_brands_without_a_portal_customer_use_internal_review(): void
    {
        $this->client->update(['portal_enabled' => false]);
        $post = $this->draft(['status' => 'pending_review']);

        $this->calendar->decideReview($post, $this->staff, 'approved');
        $this->calendar->schedulePost($post->refresh(), $this->staff, $post->scheduled_at);

        $this->assertSame('scheduled', $post->refresh()->status);
    }

    public function test_the_crm_form_date_is_saved(): void
    {
        $this->actingAs($this->staff)->postJson(route('content.posts.store'), [
            'brand_id' => $this->brand->id, 'title' => 'Dated', 'post_type' => 'single_image',
            'status' => 'planned', 'scheduled_date' => '2027-01-10', 'scheduled_time' => '11:00',
        ])->assertCreated();

        $this->assertSame('2027-01-10 11:00', ContentPost::where('title', 'Dated')->firstOrFail()->scheduled_at->format('Y-m-d H:i'));
    }
}
