<?php

namespace Tests\Feature\Sales\EmailMarketing;

use App\Mail\LeadMeetingInviteMail;
use App\Mail\MarketingCampaignMail;
use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\LeadSegment;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use App\Models\MarketingTemplate;
use App\Models\User;
use App\Rbac\Rbac;
use App\Services\EmailLogService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\Models\Role;
use Tests\TestCase;
use Throwable;

/**
 * Bulk follow-up: one request, many leads, and the email that belongs to each
 * follow-up.
 *
 * The promise this file exists to hold is that a salesperson can select forty
 * leads and get forty follow-ups and forty mails — or zero of each — but never
 * twenty-two of one and thirty of the other, and never a mail addressed to a
 * meeting that does not exist.
 */
class FollowupBulkEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $rep;

    private User $teammate;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin']
        );

        $this->seed(RolePermissionSeeder::class);

        $this->manager = User::factory()->withRbacRole('sales_manager')->create(['name' => 'Meera Nair']);
        $this->rep = User::factory()->withRbacRole('sales')->create(['name' => 'Rahul Verma', 'manager_id' => $this->manager->id]);
        $this->teammate = User::factory()->withRbacRole('sales')->create(['name' => 'Sana Khan', 'manager_id' => $this->manager->id]);

        config([
            'marketing.enabled' => true,
            'marketing.sync_send_max' => 10,
            'marketing.sleep_ms' => 0,
            'marketing.cooldown_hours' => 24,
            'marketing.per_user_daily_cap' => 0,
        ]);

        Mail::fake();
    }

    private function lead(User $owner, array $attributes = []): Lead
    {
        return Lead::factory()->create(array_merge([
            'email' => 'lead'.str_pad((string) Lead::query()->count(), 3, '0', STR_PAD_LEFT).'@example.com',
            'status' => 'new',
            'source' => 'website',
            'company' => 'Rao Textiles',
            'created_by' => $owner->id,
            'assigned_to' => $owner->id,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function bulk(User $user, array $payload, bool $json = true): array
    {
        $response = $json
            ? $this->actingAs($user)->postJson(route('leads.followups_bulk.store'), $payload)
            : $this->actingAs($user)->post(route('leads.followups_bulk.store'), $payload);

        return $response->assertOk()->json();
    }

    /**
     * @return list<int>
     */
    private function scheduledFor(User $owner): array
    {
        return LeadFollowup::query()
            ->where('user_id', $owner->id)
            ->pluck('lead_id')
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return list<int>
     */
    private function recipientsOf(int $campaignId): array
    {
        return MarketingCampaignRecipient::query()
            ->where('marketing_campaign_id', $campaignId)
            ->orderBy('lead_id')
            ->pluck('lead_id')
            ->all();
    }

    public function test_one_request_schedules_every_targeted_lead_and_links_each_mail_to_its_own_follow_up(): void
    {
        // Large enough that the whole set still fits inside the request, so this
        // one test can see the mail rows and the delivery in the same breath.
        config(['marketing.sync_send_max' => 20]);

        $leads = collect(range(1, 12))->map(fn () => $this->lead($this->rep));

        $result = $this->bulk($this->rep, [
            'lead_ids' => $leads->pluck('id')->all(),
            'followup_date' => now()->addDays(2)->format('Y-m-d H:i'),
            'followup_type' => 'call',
            'send_email' => 1,
            'marketing_template_id' => MarketingTemplate::factory()->create()->id,
        ]);

        $this->assertSame(12, $result['created']);
        $this->assertSame(12, $result['sendable']);
        $this->assertCount(12, LeadFollowup::query()->get());
        $this->assertSame($leads->pluck('id')->sort()->values()->all(), $this->scheduledFor($this->rep));

        // The mail rows point at the follow-ups rather than at the leads alone —
        // that link is what makes "did Tuesday's invite go out" answerable from
        // the calendar event.
        $rows = MarketingCampaignRecipient::query()
            ->where('marketing_campaign_id', $result['campaign_id'])
            ->orderBy('lead_id')
            ->get();

        $this->assertCount(12, $rows);

        foreach ($rows as $row) {
            $followup = LeadFollowup::query()->where('lead_id', $row->lead_id)->sole();

            $this->assertSame($followup->id, $row->lead_followup_id);
        }

        $campaign = MarketingCampaign::query()->findOrFail($result['campaign_id']);
        $this->assertSame(MarketingCampaign::KIND_FOLLOWUP, $campaign->kind);

        Mail::assertSent(MarketingCampaignMail::class, 12);
    }

    public function test_a_request_that_fails_halfway_leaves_no_follow_ups_and_no_mail(): void
    {
        $leads = collect(range(1, 6))->map(fn () => $this->lead($this->rep));

        // The third insert blows up mid-transaction: exactly the crash the plan
        // refuses to leave in a half state, because a lead whose follow-up was
        // rolled back must not have an invite travelling to it.
        Event::listen('eloquent.created: '.LeadFollowup::class, function (object $event): void {
            if (LeadFollowup::query()->count() >= 3) {
                throw new RuntimeException('boom');
            }
        });

        $died = false;

        try {
            $response = $this->actingAs($this->rep)->postJson(route('leads.followups_bulk.store'), [
                'lead_ids' => $leads->pluck('id')->all(),
                'followup_date' => now()->addDay()->format('Y-m-d H:i'),
                'followup_type' => 'meeting',
                'send_email' => 1,
                'marketing_template_id' => MarketingTemplate::factory()->create()->id,
            ]);

            // Whether the framework rethrows or turns it into a 500 depends on
            // the exception handler; either way nothing below may have survived.
            $died = $response->status() >= 500;
        } catch (Throwable) {
            $died = true;
        }

        $this->assertTrue($died, 'The request should have died mid-transaction.');

        $this->assertSame(0, LeadFollowup::query()->count());
        $this->assertSame(0, MarketingCampaign::query()->count());
        $this->assertSame(0, MarketingCampaignRecipient::query()->count());

        Mail::assertNothingSent();
    }

    public function test_the_meeting_mail_is_built_from_the_follow_up_it_belongs_to(): void
    {
        $asha = $this->lead($this->rep, ['name' => 'Asha Rao', 'email' => 'asha@example.com']);
        $bilal = $this->lead($this->rep, ['name' => 'Bilal Sen', 'email' => 'bilal@example.com']);

        $result = $this->bulk($this->rep, [
            'lead_ids' => [$asha->id, $bilal->id],
            'followup_date' => '2026-12-03 15:30',
            'followup_type' => 'meeting',
            'meeting_platform' => 'google_meet',
            'agenda' => 'Proposal walkthrough',
            'send_email' => 1,
            'marketing_template_id' => MarketingTemplate::factory()->create()->id,
        ]);

        $payloads = MarketingCampaignRecipient::query()
            ->where('marketing_campaign_id', $result['campaign_id'])
            ->pluck('merge_payload', 'lead_id');

        $ashaLink = LeadFollowup::query()->where('lead_id', $asha->id)->value('meeting_link');
        $bilalLink = LeadFollowup::query()->where('lead_id', $bilal->id)->value('meeting_link');

        // Two leads in one request must not share a room.
        $this->assertNotSame($ashaLink, $bilalLink);
        $this->assertSame($ashaLink, $payloads[$asha->id]['meeting_link']);
        $this->assertSame($bilalLink, $payloads[$bilal->id]['meeting_link']);

        $this->assertSame('Thursday, December 3, 2026', $payloads[$asha->id]['followup_date']);
        $this->assertSame('3:30 PM', $payloads[$asha->id]['followup_time']);
        $this->assertSame('Proposal walkthrough', $payloads[$asha->id]['agenda']);
        $this->assertSame('Meeting', $payloads[$asha->id]['followup_type']);
    }

    public function test_scheduling_is_not_gated_on_the_lead_having_an_address(): void
    {
        $ok = $this->lead($this->rep, ['email' => 'ok@example.com']);
        $noAddress = $this->lead($this->rep, ['email' => '']);
        $optedOut = $this->lead($this->rep, ['email' => 'gone@example.com']);

        MarketingSuppression::suppress('gone@example.com', MarketingSuppression::REASON_UNSUBSCRIBED);

        $result = $this->bulk($this->rep, [
            'lead_ids' => [$ok->id, $noAddress->id, $optedOut->id],
            'followup_date' => now()->addDay()->format('Y-m-d H:i'),
            'followup_type' => 'call',
            'send_email' => 1,
            'marketing_template_id' => MarketingTemplate::factory()->create()->id,
        ]);

        // A follow-up is a diary entry, so all three get one; only the mail is
        // filtered, and the reason is reported rather than guessed at.
        $this->assertSame(3, $result['created']);
        $this->assertSame(1, $result['sendable']);
        $this->assertSame([$ok->id], $this->recipientsOf($result['campaign_id']));

        $reasons = collect($result['skipped'])->pluck('reason', 'lead_id');
        $this->assertSame(MarketingCampaignRecipient::SKIP_INVALID_EMAIL, $reasons[$noAddress->id]);
        $this->assertSame(MarketingCampaignRecipient::SKIP_SUPPRESSED, $reasons[$optedOut->id]);
    }

    public function test_a_rep_cannot_schedule_or_mail_a_lead_that_is_not_theirs(): void
    {
        $mine = $this->lead($this->rep);
        $theirs = $this->lead($this->teammate);

        $result = $this->bulk($this->rep, [
            'lead_ids' => [$mine->id, $theirs->id],
            'followup_date' => now()->addDay()->format('Y-m-d H:i'),
            'followup_type' => 'call',
            'send_email' => 1,
            'marketing_template_id' => MarketingTemplate::factory()->create()->id,
        ]);

        $this->assertSame([$mine->id], $this->scheduledFor($this->rep));
        $this->assertSame([], $this->scheduledFor($this->teammate));
        $this->assertSame(1, $result['matched']);
        $this->assertStringContainsString('1 of the leads you picked are not yours', $result['message']);
        $this->assertSame([$mine->id], $this->recipientsOf($result['campaign_id']));
    }

    public function test_nothing_is_scheduled_when_the_selection_is_entirely_out_of_scope(): void
    {
        $theirs = $this->lead($this->teammate);

        $this->actingAs($this->rep)
            ->postJson(route('leads.followups_bulk.store'), [
                'lead_ids' => [$theirs->id],
                'followup_date' => now()->addDay()->format('Y-m-d H:i'),
                'followup_type' => 'call',
            ])
            ->assertStatus(422)
            ->assertJson(['error' => 'None of those leads are yours to schedule.']);

        $this->assertSame(0, LeadFollowup::query()->count());
    }

    public function test_a_segment_as_the_target_schedules_exactly_the_leads_the_list_shows(): void
    {
        $segment = LeadSegment::create([
            'name' => 'Interested, not mailed',
            'rules' => ['groups' => [[['field' => 'status', 'operator' => 'in', 'value' => ['interested']]]]],
            'is_shared' => true,
            'created_by' => $this->manager->id,
        ]);

        $wanted = $this->lead($this->rep, ['status' => 'interested']);
        $alsoWanted = $this->lead($this->teammate, ['status' => 'interested']);
        $this->lead($this->rep, ['status' => 'new']);

        $listed = $this->actingAs($this->manager)->get(route('leads.index', ['segment' => $segment->id]))
            ->assertOk()->viewData('leads')->pluck('id')->sort()->values()->all();

        $result = $this->bulk($this->manager, [
            'segment_id' => $segment->id,
            'followup_date' => now()->addDay()->format('Y-m-d H:i'),
            'followup_type' => 'email',
        ]);

        // The same rules through the same resolver, so the diary and the list
        // cannot disagree about who is in this segment.
        $this->assertSame($listed, $this->scheduledFor($this->manager));
        $this->assertSame(2, $result['created']);
        $this->assertContains($wanted->id, $listed);
        $this->assertContains($alsoWanted->id, $listed);
    }

    public function test_the_overdue_sweep_mails_the_follow_up_that_is_already_late(): void
    {
        $late = $this->lead($this->rep, ['email' => 'late@example.com']);
        $alsoLate = $this->lead($this->rep, ['email' => 'also@example.com']);
        $notLate = $this->lead($this->rep, ['email' => 'future@example.com']);
        $someoneElses = $this->lead($this->teammate, ['email' => 'other@example.com']);

        $overdue = LeadFollowup::create([
            'lead_id' => $late->id, 'user_id' => $this->rep->id,
            'followup_date' => now()->subDays(4), 'followup_type' => 'call', 'status' => 'pending',
        ]);
        LeadFollowup::create([
            'lead_id' => $alsoLate->id, 'user_id' => $this->rep->id,
            'followup_date' => now()->subDay(), 'followup_type' => 'call', 'status' => 'pending',
        ]);
        // Neither of these belongs in the sweep: one is in the future, one is
        // already done, one is not the rep's to see.
        LeadFollowup::create([
            'lead_id' => $notLate->id, 'user_id' => $this->rep->id,
            'followup_date' => now()->addDays(3), 'followup_type' => 'call', 'status' => 'pending',
        ]);
        LeadFollowup::create([
            'lead_id' => $someoneElses->id, 'user_id' => $this->teammate->id,
            'followup_date' => now()->subDays(9), 'followup_type' => 'call', 'status' => 'pending',
        ]);

        $before = LeadFollowup::query()->count();

        $response = $this->actingAs($this->rep)->postJson(route('leads.followups_bulk.email_overdue'), [
            'marketing_template_id' => MarketingTemplate::factory()->create()->id,
        ])->assertOk();

        $result = $response->json();

        $this->assertSame(2, $result['sendable']);
        $this->assertSame(0, $result['created']);
        $this->assertSame($before, LeadFollowup::query()->count());

        $rows = MarketingCampaignRecipient::query()
            ->where('marketing_campaign_id', $result['campaign_id'])
            ->pluck('lead_followup_id', 'lead_id');

        $this->assertSame($overdue->id, $rows[$late->id]);
        $this->assertSame([$late->id, $alsoLate->id], array_keys($rows->all()));
        $this->assertArrayNotHasKey($someoneElses->id, $rows->all());
    }

    public function test_the_overdue_sweep_can_be_limited_to_follow_ups_older_than_a_date(): void
    {
        $old = $this->lead($this->rep, ['email' => 'old@example.com']);
        $recent = $this->lead($this->rep, ['email' => 'recent@example.com']);

        foreach ([$old, $recent] as $index => $lead) {
            LeadFollowup::create([
                'lead_id' => $lead->id,
                'user_id' => $this->rep->id,
                'followup_date' => now()->subDays($index === 0 ? 30 : 1),
                'followup_type' => 'call',
                'status' => 'pending',
            ]);
        }

        $result = $this->actingAs($this->rep)
            ->postJson(route('leads.followups_bulk.email_overdue'), [
                'marketing_template_id' => MarketingTemplate::factory()->create()->id,
                'overdue_days' => 7,
            ])
            ->assertOk()
            ->json();

        $this->assertSame([$old->id], $this->recipientsOf($result['campaign_id']));
    }

    public function test_a_small_sweep_goes_out_at_once_and_a_large_one_waits_for_cron(): void
    {
        config(['marketing.sync_send_max' => 2]);

        $template = MarketingTemplate::factory()->create(['html_body' => '<p>Hello {{name}}</p>']);

        $few = collect(range(1, 2))->map(fn () => $this->lead($this->rep));
        $result = $this->bulk($this->rep, [
            'lead_ids' => $few->pluck('id')->all(),
            'followup_date' => now()->addDay()->format('Y-m-d H:i'),
            'followup_type' => 'call',
            'send_email' => 1,
            'marketing_template_id' => $template->id,
        ]);

        $this->assertTrue($result['delivered']);
        $this->assertSame(MarketingCampaign::STATUS_SENT, MarketingCampaign::query()->findOrFail($result['campaign_id'])->status);

        $many = collect(range(1, 5))->map(fn () => $this->lead($this->rep));
        $second = $this->bulk($this->rep, [
            'lead_ids' => $many->pluck('id')->all(),
            'followup_date' => now()->addDay()->format('Y-m-d H:i'),
            'followup_type' => 'call',
            'send_email' => 1,
            'marketing_template_id' => $template->id,
        ]);

        $this->assertFalse($second['delivered']);
        $this->assertSame(MarketingCampaign::STATUS_SENDING, MarketingCampaign::query()->findOrFail($second['campaign_id'])->status);
        $this->assertSame(2, MarketingCampaignRecipient::query()->where('status', 'sent')->count());
    }

    public function test_the_cooldown_guard_holds_a_lead_somebody_already_mailed_but_an_override_sends_anyway(): void
    {
        $template = MarketingTemplate::factory()->create();
        $lead = $this->lead($this->rep);

        $first = $this->bulk($this->rep, [
            'lead_ids' => [$lead->id],
            'followup_date' => now()->addDay()->format('Y-m-d H:i'),
            'followup_type' => 'call',
            'send_email' => 1,
            'marketing_template_id' => $template->id,
        ]);

        $this->assertSame(1, $first['sendable']);

        $again = $this->bulk($this->rep, [
            'lead_ids' => [$lead->id],
            'followup_date' => now()->addDays(3)->format('Y-m-d H:i'),
            'followup_type' => 'call',
            'send_email' => 1,
            'marketing_template_id' => $template->id,
        ]);

        $this->assertSame(0, $again['sendable']);
        $this->assertStringContainsString('No email went out', $again['message']);

        $override = $this->bulk($this->rep, [
            'lead_ids' => [$lead->id],
            'followup_date' => now()->addDays(5)->format('Y-m-d H:i'),
            'followup_type' => 'call',
            'send_email' => 1,
            'ignore_cooldown' => 1,
            'marketing_template_id' => $template->id,
        ]);

        $this->assertSame(1, $override['sendable']);
    }

    public function test_the_preview_counts_the_leads_the_mail_can_actually_reach(): void
    {
        $ok = $this->lead($this->rep, ['email' => 'preview@example.com']);
        $noAddress = $this->lead($this->rep, ['email' => '']);

        $template = MarketingTemplate::factory()->create();

        $response = $this->actingAs($this->rep)->postJson(route('leads.followups_bulk.preview'), [
            'lead_ids' => [$ok->id, $noAddress->id],
            'marketing_template_id' => $template->id,
        ])->assertOk();

        $this->assertSame(2, $response->json('total'));
        $this->assertSame(1, $response->json('sendable'));
        $this->assertStringContainsString('1 of 2', $response->json('note'));
    }

    public function test_the_preview_answers_for_a_whole_segment_when_that_is_the_target(): void
    {
        // The modal offers "everyone in this saved filter" instead of the rows
        // ticked on the page, so the count it shows has to come from the rules.
        // If preview only understood lead_ids it would describe a different
        // audience than the send.
        $segment = LeadSegment::create([
            'name' => 'Website, new',
            'rules' => ['groups' => [[['field' => 'source', 'operator' => 'eq', 'value' => 'website']]]],
            'is_shared' => false,
            'created_by' => $this->rep->id,
        ]);

        $inScope = collect(range(1, 3))->map(fn () => $this->lead($this->rep));
        $this->lead($this->rep, ['source' => 'referral']);

        $response = $this->actingAs($this->rep)->postJson(route('leads.followups_bulk.preview'), [
            'segment_id' => $segment->id,
            'marketing_template_id' => MarketingTemplate::factory()->create()->id,
        ])->assertOk();

        // Three, not four: the referral lead is in this person's scope but not in
        // the segment, and the sendable figure is what the mail can reach.
        $this->assertSame(3, $response->json('total'));
        $this->assertSame(3, $response->json('sendable'));
        $this->assertSame(4, Lead::query()->where('assigned_to', $this->rep->id)->count());
        $this->assertCount(3, $inScope);
    }

    public function test_a_selection_that_names_no_target_is_refused_before_anything_is_written(): void
    {
        $this->actingAs($this->rep)
            ->postJson(route('leads.followups_bulk.store'), [
                'followup_date' => now()->addDay()->format('Y-m-d H:i'),
                'followup_type' => 'call',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('lead_ids');

        $this->assertSame(0, LeadFollowup::query()->count());
    }

    public function test_a_request_can_schedule_without_mailing_anybody(): void
    {
        $leads = collect(range(1, 3))->map(fn () => $this->lead($this->rep));

        $result = $this->bulk($this->rep, [
            'lead_ids' => $leads->pluck('id')->all(),
            'followup_date' => now()->addDay()->format('Y-m-d H:i'),
            'followup_type' => 'visit',
        ]);

        $this->assertSame(3, $result['created']);
        $this->assertSame(0, MarketingCampaign::query()->count());
        $this->assertSame(0, MarketingCampaignRecipient::query()->count());
        Mail::assertNothingSent();
    }

    public function test_a_role_without_the_sending_grant_can_still_schedule_but_not_mail(): void
    {
        $this->revokeSalesEmailGrant();

        $lead = $this->lead($this->rep);

        $this->actingAs($this->rep)
            ->postJson(route('leads.followups_bulk.store'), [
                'lead_ids' => [$lead->id],
                'followup_date' => now()->addDay()->format('Y-m-d H:i'),
                'followup_type' => 'call',
            ])
            ->assertOk();

        $this->assertSame(1, LeadFollowup::query()->count());

        $this->actingAs($this->rep)
            ->postJson(route('leads.followups_bulk.store'), [
                'lead_ids' => [$lead->id],
                'followup_date' => now()->addDay()->format('Y-m-d H:i'),
                'followup_type' => 'call',
                'send_email' => 1,
                'marketing_template_id' => MarketingTemplate::factory()->create()->id,
            ])
            ->assertForbidden();

        $this->assertSame(0, MarketingCampaign::query()->count());
    }

    public function test_an_inactive_template_is_named_rather_than_ignored(): void
    {
        $template = MarketingTemplate::factory()->create();
        $template->forceFill(['is_active' => false])->save();

        $this->actingAs($this->rep)
            ->postJson(route('leads.followups_bulk.store'), [
                'lead_ids' => [$this->lead($this->rep)->id],
                'followup_date' => now()->addDay()->format('Y-m-d H:i'),
                'followup_type' => 'call',
                'send_email' => 1,
                'marketing_template_id' => $template->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('marketing_template_id');

        $this->assertSame(0, LeadFollowup::query()->count());
    }

    public function test_a_meeting_invite_now_leaves_from_the_marketing_mailbox(): void
    {
        $lead = $this->lead($this->rep, ['email' => 'invite@example.com']);

        $this->actingAs($this->rep)->post(route('leads.followups.store', $lead), [
            'followup_date' => now()->addDays(2)->format('Y-m-d H:i'),
            'followup_type' => 'meeting',
            'meeting_platform' => 'jitsi',
            'agenda' => 'Intro call',
        ])->assertRedirect();

        Mail::assertSent(LeadMeetingInviteMail::class);

        $mailable = new LeadMeetingInviteMail($lead, LeadFollowup::query()->sole(), $this->rep);
        $transport = app(EmailLogService::class);

        $this->assertSame('marketing_smtp', $transport->mailer($mailable));
        $this->assertSame(
            (string) config('mail.marketing_from.address'),
            $transport->senderFor($mailable)['address'],
        );
    }

    public function test_turning_the_lead_event_mailer_off_puts_invites_back_on_the_default_mailer(): void
    {
        $lead = $this->lead($this->rep, ['email' => 'switch@example.com']);

        $this->actingAs($this->rep)->post(route('leads.followups.store', $lead), [
            'followup_date' => now()->addDays(2)->format('Y-m-d H:i'),
            'followup_type' => 'meeting',
            'agenda' => 'Intro call',
        ])->assertRedirect();

        config(['marketing.lead_event_enabled' => false]);

        $transport = app(EmailLogService::class);
        $mailable = new LeadMeetingInviteMail($lead, LeadFollowup::query()->sole(), $this->rep);

        // The escape hatch a Hostinger problem needs: one flag back to the
        // mailbox the rest of the app already uses, with the From header
        // following it instead of claiming to be somebody else.
        $this->assertNotSame('marketing_smtp', $transport->mailer($mailable));
        $this->assertSame((string) config('mail.from.address'), $transport->senderFor($mailable)['address']);
    }

    public function test_a_suppressed_lead_still_gets_a_meeting_invite_because_that_is_not_marketing(): void
    {
        $lead = $this->lead($this->rep, ['email' => 'opted@example.com']);
        MarketingSuppression::suppress('opted@example.com', MarketingSuppression::REASON_UNSUBSCRIBED);

        $this->actingAs($this->rep)->post(route('leads.followups.store', $lead), [
            'followup_date' => now()->addDays(2)->format('Y-m-d H:i'),
            'followup_type' => 'meeting',
            'agenda' => 'Intro call',
        ])->assertRedirect();

        // The do-not-mail list is about campaigns. A person who booked a meeting
        // with you still has to be told it moved.
        Mail::assertSent(LeadMeetingInviteMail::class);
    }

    public function test_the_word_followups_still_never_reads_as_a_lead_id(): void
    {
        $this->lead($this->rep);

        // The bulk routes own leads/followups/*, so a stray GET there has to be
        // a missing lead rather than a route that resolved to a controller.
        $this->actingAs($this->rep)->get('/leads/followups')->assertNotFound();
        $this->actingAs($this->rep)->get(route('leads.index'))->assertOk();
    }

    public function test_the_leads_list_hands_the_bulk_modal_to_a_salesperson(): void
    {
        $this->lead($this->rep);

        $this->actingAs($this->rep)->get(route('leads.index'))
            ->assertOk()
            ->assertSee('openFollowupBulkModal()', false)
            ->assertSee('name="send_email"', false)
            // The form action is plain HTML, so the path is readable; the fetch
            // routes go through @js, which escapes every slash.
            ->assertSee('/leads/followups/bulk', false);
    }

    /**
     * The role row, named the way the seeder names it. findByName() reads the
     * current guard, and once a request has run in the test that is no longer
     * the one the roles were created under.
     */
    private function revokeSalesEmailGrant(): void
    {
        $role = Role::query()
            ->where('name', 'sales')
            ->where('guard_name', Rbac::GUARD)
            ->firstOrFail();

        $role->revokePermissionTo(['followup_email.send', 'email_marketing.send']);
    }

    public function test_the_modal_drops_the_email_half_for_a_role_that_may_only_schedule(): void
    {
        // Rendering the mailing form to someone the endpoint will refuse is how
        // a tool gets blamed for "not working"; the page has to agree with the
        // permission the submit will be checked against.
        $this->revokeSalesEmailGrant();

        $this->lead($this->rep);

        $this->actingAs($this->rep)->get(route('leads.index'))
            ->assertOk()
            ->assertSee('openFollowupBulkModal()', false)
            ->assertSee('your role does not send the emails')
            ->assertDontSee('name="send_email"', false)
            ->assertDontSee('<select id="followup-bulk-template"', false);
    }

    public function test_the_calendar_offers_the_overdue_sweep_only_to_a_sender(): void
    {
        $lead = $this->lead($this->rep);

        LeadFollowup::create([
            'lead_id' => $lead->id,
            'user_id' => $this->rep->id,
            'followup_date' => now()->subDays(3)->format('Y-m-d H:i:s'),
            'followup_type' => 'call',
            'status' => 'pending',
        ]);

        $this->actingAs($this->rep)->get(route('leads.calendar'))
            ->assertOk()
            ->assertSee('openOverdueEmailModal()', false)
            ->assertSee('email-overdue', false);

        $this->revokeSalesEmailGrant();

        $this->actingAs($this->rep)->get(route('leads.calendar'))
            ->assertOk()
            ->assertDontSee('overdue-email-modal', false)
            ->assertSee('1 Overdue');
    }
}
