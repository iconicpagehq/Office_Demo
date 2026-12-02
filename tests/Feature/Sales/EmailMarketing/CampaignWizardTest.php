<?php

namespace Tests\Feature\Sales\EmailMarketing;

use App\Models\Lead;
use App\Models\LeadSegment;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingTemplate;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * P7 — a campaign is an audience with a time attached, so the promises here are
 * all about what happens when nobody is standing in front of the screen.
 *
 * The through-line: scheduling writes a plan and sends nothing, a cadence is a
 * definition whose runs are separate campaigns (D22), pause means the queue
 * actually stops, and an audience that has become unusable is refused rather
 * than quietly widened or quietly emptied.
 */
class CampaignWizardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $manager;

    private User $rep;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin', 'is_active' => '1']
        );

        $this->seed(RolePermissionSeeder::class);

        $this->manager = User::factory()->withRbacRole('sales_manager')->create(['name' => 'Meera Nair']);
        $this->rep = User::factory()->withRbacRole('sales')->create(['name' => 'Rahul Verma']);
        $this->outsider = User::factory()->withRbacRole('sales')->create(['name' => 'Vikram Rao']);

        config([
            'marketing.enabled' => true,
            'marketing.recurring_enabled' => true,
            'marketing.sync_send_max' => 3,
            'marketing.sleep_ms' => 0,
            'marketing.cooldown_hours' => 24,
            'marketing.per_user_daily_cap' => 0,
            'marketing.max_per_hour' => 500,
            'marketing.recurring_max_per_run' => 500,
        ]);

        Mail::fake();
    }

    private function lead(User $owner, array $attributes = []): Lead
    {
        return Lead::factory()->create(array_merge([
            'email' => 'lead'.str_pad((string) Lead::query()->count(), 4, '0', STR_PAD_LEFT).'@example.com',
            'status' => 'new',
            'source' => 'website',
            'created_by' => $owner->id,
            'assigned_to' => $owner->id,
        ], $attributes));
    }

    /**
     * @param  list<array{field: string, operator: string, value: mixed}>  $rules
     */
    private function segment(User $owner, array $rules, bool $shared = false): LeadSegment
    {
        return LeadSegment::create([
            'name' => 'Segment '.uniqid(),
            'rules' => ['groups' => [$rules]],
            'is_shared' => $shared,
            'created_by' => $owner->id,
        ]);
    }

    private function template(array $attributes = []): MarketingTemplate
    {
        return MarketingTemplate::factory()->create(array_merge([
            'subject' => 'Weekly round-up',
            'html_body' => '<p>Hi {{name}}.</p>',
            'created_by' => $this->manager->id,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function wizard(User $actor, array $overrides = []): MarketingCampaign
    {
        $this->actingAs($actor)
            ->post(route('marketing.campaigns.store'), array_merge([
                'name' => 'Campaign '.uniqid(),
                'marketing_template_id' => $this->template()->id,
                'filters' => ['status' => 'new'],
                'action' => 'draft',
            ], $overrides))
            ->assertSessionHasNoErrors();

        return MarketingCampaign::query()->latest('id')->firstOrFail();
    }

    /**
     * @return list<int>
     */
    private function recipientLeadIds(MarketingCampaign $campaign): array
    {
        $ids = $campaign->recipients()->pluck('lead_id')->map(static fn ($id) => (int) $id)->all();

        sort($ids);

        return $ids;
    }

    public function test_the_wizard_asks_for_an_audience_a_template_and_a_when(): void
    {
        $this->actingAs($this->manager)
            ->get(route('marketing.campaigns.create'))
            ->assertOk()
            ->assertSee('Who this campaign is for')
            ->assertSee('Run the check')
            ->assertSee('Repeat on a cadence')
            ->assertSee('name="open_tracking"', false)
            ->assertSee('name="click_tracking"', false)
            ->assertSee('mail-client privacy prefetch')
            // The count and the copy both come from the server in step 3, so the
            // frame that renders them has to be sandboxed and on the page.
            ->assertSee('campaign-preview-frame')
            ->assertSee('sandbox=""', false);
    }

    public function test_a_campaign_that_names_no_audience_is_refused_because_every_lead_is_not_an_answer(): void
    {
        // Empty means "every lead this person can see", which is fine to look at
        // and not fine to mail unattended next Monday.
        $this->actingAs($this->manager)
            ->post(route('marketing.campaigns.store'), [
                'name' => 'Everything',
                'marketing_template_id' => $this->template()->id,
                'action' => 'schedule',
                'scheduled_at' => now()->addHours(3)->format('Y-m-d\TH:i'),
            ])
            ->assertSessionHasErrors('segment_ids');

        $this->assertSame(0, MarketingCampaign::query()->count());
        Mail::assertNothingSent();
    }

    public function test_a_salesperson_without_create_never_reaches_the_wizard(): void
    {
        $this->actingAs($this->rep)
            ->get(route('marketing.campaigns.create'))
            ->assertForbidden();

        $this->actingAs($this->rep)
            ->post(route('marketing.campaigns.store'), [
                'name' => 'Not yours',
                'marketing_template_id' => $this->template()->id,
                'filters' => ['status' => 'new'],
                'action' => 'send',
            ])
            ->assertForbidden();

        $this->assertSame(0, MarketingCampaign::query()->count());
        Mail::assertNothingSent();
    }

    public function test_saving_a_draft_writes_the_audience_and_queues_nothing(): void
    {
        $segment = $this->segment($this->manager, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]], true);

        $campaign = $this->wizard($this->manager, [
            'name' => 'Re-engagement',
            'segment_ids' => [$segment->id],
            'filters' => ['source' => 'website'],
            'action' => 'draft',
        ]);

        $this->assertSame(MarketingCampaign::STATUS_DRAFT, $campaign->status);
        $this->assertSame(MarketingCampaign::KIND_CAMPAIGN, $campaign->kind);
        $this->assertSame([$segment->id], $campaign->audience['segment_ids']);
        $this->assertSame(['source' => 'website'], $campaign->audience['filters']);
        $this->assertSame(0, $campaign->recipients()->count());
        $this->assertNull($campaign->started_at);
        Mail::assertNothingSent();
    }

    public function test_sending_now_mails_inline_only_when_the_whole_selection_fits_in_one_click(): void
    {
        collect(range(1, 2))->map(fn () => $this->lead($this->manager));

        $campaign = $this->wizard($this->manager, ['action' => 'send']);

        $this->assertSame(MarketingCampaign::STATUS_SENT, $campaign->status);
        $this->assertSame(2, $campaign->recipients()->where('status', MarketingCampaignRecipient::STATUS_SENT)->count());
        Mail::assertSentCount(2);

        // Over the inline ceiling the same action queues instead: a half-inline
        // send that reported "Sent" would be the one lie this screen cannot tell.
        collect(range(1, 4))->map(fn () => $this->lead($this->manager, ['status' => 'contacted']));

        $queued = $this->wizard($this->manager, [
            'action' => 'send',
            'filters' => ['status' => 'contacted'],
        ]);

        $this->assertSame(MarketingCampaign::STATUS_SENDING, $queued->status);
        $this->assertSame(4, $queued->recipients()->where('status', MarketingCampaignRecipient::STATUS_PENDING)->count());
        Mail::assertSentCount(2);
    }

    public function test_a_scheduled_campaign_sends_nothing_until_the_tick_and_the_tick_resolves_the_audience_then(): void
    {
        $mine = collect(range(1, 2))->map(fn () => $this->lead($this->manager));
        $this->lead($this->outsider);

        $campaign = $this->wizard($this->manager, [
            'action' => 'schedule',
            'scheduled_at' => now()->addHours(3)->format('Y-m-d\TH:i'),
        ]);

        $this->assertSame(MarketingCampaign::STATUS_SCHEDULED, $campaign->status);
        $this->assertTrue($campaign->scheduled_at->isFuture());
        $this->assertSame(0, $campaign->recipients()->count());
        Mail::assertNothingSent();

        // A lead added after the plan was written is in the send: the list is
        // whoever matches at 10:00, not whoever matched on Monday afternoon.
        $late = $this->lead($this->manager);

        $this->travel(4)->hours();

        $this->artisan('marketing:send')->assertExitCode(0);

        $expected = $mine->pluck('id')->map(static fn ($id) => (int) $id)->all();
        $expected[] = (int) $late->id;
        sort($expected);

        $this->assertSame($expected, $this->recipientLeadIds($campaign->fresh()));
        $this->assertSame(MarketingCampaign::STATUS_SENT, $campaign->fresh()->status);
        Mail::assertSentCount(3);
    }

    public function test_a_send_scheduled_by_a_deleted_person_fails_rather_than_being_mailed_as_an_admin(): void
    {
        $campaign = $this->wizard($this->manager, [
            'action' => 'schedule',
            'scheduled_at' => now()->addHours(3)->format('Y-m-d\TH:i'),
        ]);

        // The audience was chosen inside Meera's scope. Nobody else's scope can
        // answer for it, and mailing "the whole account" instead would be a
        // wider send than anyone agreed to.
        $this->manager->delete();

        $this->travel(4)->hours();

        $this->artisan('marketing:send')->assertExitCode(0);

        $this->assertSame(MarketingCampaign::STATUS_FAILED, $campaign->fresh()->status);
        $this->assertStringContainsString('no longer exists', $campaign->fresh()->notes);
        $this->assertSame(0, $campaign->recipients()->count());
        Mail::assertNothingSent();
    }

    public function test_a_recurring_row_is_a_definition_and_every_run_is_its_own_campaign(): void
    {
        $wanted = collect(range(1, 3))->map(fn () => $this->lead($this->manager));

        $definition = $this->wizard($this->manager, [
            'action' => 'repeat',
            'recurrence' => 'weekly',
            'recurrence_time' => '10:00',
        ]);

        $this->assertSame('weekly', $definition->recurrence);
        $this->assertSame(MarketingCampaign::STATUS_SCHEDULED, $definition->status);
        $this->assertTrue($definition->recurrence_next_at->isFuture());
        // The pointer and the deadline are one truth, so the two due-queries
        // cannot disagree about what is waiting.
        $this->assertTrue($definition->scheduled_at->equalTo($definition->recurrence_next_at));
        $this->assertSame(0, $definition->recipients()->count());
        Mail::assertNothingSent();

        $this->travel(8)->days();

        $this->artisan('marketing:run-recurring')->assertExitCode(0);

        $run = MarketingCampaign::query()->where('parent_campaign_id', $definition->id)->sole();
        $expected = $wanted->pluck('id')->map(static fn ($id) => (int) $id)->all();
        sort($expected);

        $this->assertSame(MarketingCampaign::KIND_CAMPAIGN, $run->kind);
        $this->assertSame($this->manager->id, (int) $run->created_by);
        $this->assertSame($expected, $this->recipientLeadIds($run));
        $this->assertSame(MarketingCampaign::STATUS_SENDING, $run->status);

        // D22: the definition never becomes the send, so last week's report
        // cannot be rewritten by this week's run.
        $definition->refresh();
        $this->assertSame(MarketingCampaign::STATUS_SCHEDULED, $definition->status);
        $this->assertSame(0, $definition->recipients()->count());
        $this->assertTrue($definition->recurrence_next_at->isFuture());
        $this->assertTrue($definition->recurrence_next_at->greaterThan($run->created_at));
        Mail::assertNothingSent();
    }

    public function test_each_run_freezes_that_week_s_copy_and_a_finished_run_is_never_reopened(): void
    {
        $template = $this->template(['subject' => 'Week one']);
        $this->lead($this->manager);

        $definition = $this->wizard($this->manager, [
            'marketing_template_id' => $template->id,
            'action' => 'repeat',
            'recurrence' => 'weekly',
            'recurrence_time' => '09:00',
        ]);

        $this->travel(8)->days();
        $this->artisan('marketing:run-recurring')->assertExitCode(0);
        $this->artisan('marketing:send')->assertExitCode(0);

        $first = MarketingCampaign::query()->where('parent_campaign_id', $definition->id)->sole();

        $this->assertSame(MarketingCampaign::STATUS_SENT, $first->status);
        $this->assertSame('Week one', $first->template_snapshot['subject']);
        Mail::assertSentCount(1);

        $template->forceFill(['subject' => 'Week two'])->save();

        $this->travel(8)->days();
        $this->artisan('marketing:run-recurring')->assertExitCode(0);

        $second = MarketingCampaign::query()
            ->where('parent_campaign_id', $definition->id)
            ->latest('id')
            ->firstOrFail();

        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('Week two', $second->template_snapshot['subject']);
        // A run leaves in `sending` for the next tick to drain; nothing is
        // mailed inside the command that created it.
        $this->assertSame(MarketingCampaign::STATUS_SENDING, $second->status);
        $this->assertSame(0, $second->recipients()->where('status', MarketingCampaignRecipient::STATUS_SENT)->count());

        // The finished run is untouched: same status, same single recipient.
        $this->assertSame(MarketingCampaign::STATUS_SENT, $first->refresh()->status);
        $this->assertSame(1, $first->recipients()->count());
    }

    public function test_a_cadence_run_is_capped_in_sql_rather_than_faking_per_lead_skip_reasons(): void
    {
        config(['marketing.recurring_max_per_run' => 2]);

        collect(range(1, 5))->map(fn () => $this->lead($this->manager));

        $definition = $this->wizard($this->manager, [
            'action' => 'repeat',
            'recurrence' => 'weekly',
            'recurrence_time' => '09:00',
        ]);

        $this->travel(8)->days();
        $this->artisan('marketing:run-recurring')->assertExitCode(0);

        $run = MarketingCampaign::query()->where('parent_campaign_id', $definition->id)->sole();

        $this->assertSame(2, $run->recipients()->count());
        // Nobody here was "skipped for cooldown" to make the arithmetic look
        // deliberate; the run simply carries its own ceiling.
        $this->assertSame(0, $run->recipients()->where('status', MarketingCampaignRecipient::STATUS_SKIPPED)->count());
        $this->assertSame(2, (int) $run->recipient_count);
    }

    public function test_pausing_stops_the_queue_from_claiming_the_rest_and_resuming_finishes_it(): void
    {
        collect(range(1, 4))->map(fn () => $this->lead($this->manager));

        $campaign = $this->wizard($this->manager, ['action' => 'send']);

        $this->assertSame(MarketingCampaign::STATUS_SENDING, $campaign->status);

        $this->artisan('marketing:send', ['--limit' => 2])->assertExitCode(0);

        $this->assertSame(2, $campaign->recipients()->where('status', MarketingCampaignRecipient::STATUS_SENT)->count());
        Mail::assertSentCount(2);

        $this->actingAs($this->manager)
            ->post(route('marketing.campaigns.pause', $campaign))
            ->assertSessionHas('warning', function (string $message) {
                return str_contains($message, '2 queued recipient(s) will not go out');
            });

        $this->assertSame(MarketingCampaign::STATUS_PAUSED, $campaign->fresh()->status);

        // Pause has to mean something to cron, not only to the colour on a list.
        $this->artisan('marketing:send')->assertExitCode(0);
        $this->artisan('marketing:send')->assertExitCode(0);

        $this->assertSame(2, $campaign->recipients()->where('status', MarketingCampaignRecipient::STATUS_SENT)->count());
        $this->assertSame(2, $campaign->recipients()->where('status', MarketingCampaignRecipient::STATUS_PENDING)->count());
        Mail::assertSentCount(2);

        $this->actingAs($this->manager)
            ->post(route('marketing.campaigns.resume', $campaign))
            ->assertSessionHas('success');

        $this->assertSame(MarketingCampaign::STATUS_SENDING, $campaign->fresh()->status);

        $this->artisan('marketing:send')->assertExitCode(0);

        $this->assertSame(4, $campaign->recipients()->where('status', MarketingCampaignRecipient::STATUS_SENT)->count());
        $this->assertSame(MarketingCampaign::STATUS_SENT, $campaign->fresh()->status);
        Mail::assertSentCount(4);
    }

    public function test_resuming_a_stale_cadence_moves_the_pointer_instead_of_firing_the_missed_runs(): void
    {
        $this->lead($this->manager);

        $definition = $this->wizard($this->manager, [
            'action' => 'repeat',
            'recurrence' => 'weekly',
            'recurrence_time' => '09:00',
        ]);

        $due = $definition->recurrence_next_at;

        $this->actingAs($this->manager)->post(route('marketing.campaigns.pause', $definition))->assertSessionHas('warning');
        $this->travel(3)->weeks();

        $this->actingAs($this->manager)->post(route('marketing.campaigns.resume', $definition))->assertSessionHas('success');

        $definition->refresh();
        $this->assertSame(MarketingCampaign::STATUS_SCHEDULED, $definition->status);
        $this->assertTrue($definition->recurrence_next_at->greaterThan($due));
        // Three weeks were missed and exactly zero sends were made up.
        $this->assertSame(0, MarketingCampaign::query()->where('parent_campaign_id', $definition->id)->count());
        Mail::assertNothingSent();

        $this->travelTo($definition->recurrence_next_at->copy()->addMinute());
        $this->artisan('marketing:run-recurring')->assertExitCode(0);

        $this->assertSame(1, MarketingCampaign::query()->where('parent_campaign_id', $definition->id)->count());
    }

    public function test_sending_a_campaign_that_already_ran_is_refused_instead_of_mailing_the_audience_twice(): void
    {
        collect(range(1, 2))->map(fn () => $this->lead($this->manager));

        $campaign = $this->wizard($this->manager, ['action' => 'send']);

        $this->assertSame(MarketingCampaign::STATUS_SENT, $campaign->status);
        Mail::assertSentCount(2);

        $this->actingAs($this->manager)
            ->post(route('marketing.campaigns.send', $campaign))
            ->assertSessionHas('error', function (string $message) {
                return str_contains($message, 'mail the same audience twice');
            });

        $this->assertSame(2, $campaign->recipients()->count());
        Mail::assertSentCount(2);
    }

    public function test_an_audience_bigger_than_the_hour_still_needs_the_typed_confirm_in_the_wizard(): void
    {
        config(['marketing.max_per_hour' => 10]);

        collect(range(1, 25))->map(fn () => $this->lead($this->manager));

        $campaign = $this->wizard($this->manager, ['action' => 'send']);

        $this->assertSame(MarketingCampaign::STATUS_DRAFT, $campaign->status);
        $this->assertSame(0, $campaign->recipients()->count());
        Mail::assertNothingSent();

        $this->actingAs($this->manager)
            ->put(route('marketing.campaigns.update', $campaign), [
                'name' => $campaign->name,
                'marketing_template_id' => $campaign->marketing_template_id,
                'filters' => ['status' => 'new'],
                'action' => 'send',
                'confirmed' => '1',
            ])
            ->assertSessionHas('success', function (string $message) {
                return str_contains($message, 'Queued 25 of 25');
            });

        $campaign->refresh();
        $this->assertSame(MarketingCampaign::STATUS_SENDING, $campaign->status);
        $this->assertSame(25, $campaign->recipients()->count());
        // Queued, not squeezed into the request: the ceiling is what it exists for.
        Mail::assertNothingSent();
    }

    public function test_a_saved_filter_that_is_not_yours_is_refused_without_naming_it(): void
    {
        $hidden = $this->segment($this->outsider, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]]);
        $this->lead($this->manager);

        $this->actingAs($this->manager)
            ->post(route('marketing.campaigns.store'), [
                'name' => 'Borrowed list',
                'marketing_template_id' => $this->template()->id,
                'segment_ids' => [$hidden->id],
                'action' => 'draft',
            ])
            ->assertSessionHasErrors('segment_ids');

        // A field error, not a 403 quoting the title: refusing somebody's
        // private filter should not confirm which private filters exist.
        $messages = session('errors')->getBag('default')->getMessages();
        $this->assertStringNotContainsString($hidden->name, $messages['segment_ids'][0]);
        $this->assertSame(0, MarketingCampaign::query()->count());
    }

    public function test_a_filter_that_goes_private_after_the_send_is_scheduled_fails_the_campaign_rather_than_widening_it(): void
    {
        $segment = $this->segment($this->outsider, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]], true);
        $this->lead($this->manager);

        $campaign = $this->wizard($this->manager, [
            'segment_ids' => [$segment->id],
            'filters' => [],
            'action' => 'schedule',
            'scheduled_at' => now()->addHours(3)->format('Y-m-d\TH:i'),
        ]);

        // Shared when the plan was made, unshared by the time cron arrives. The
        // audience must not silently widen to "everything I can see".
        $segment->forceFill(['is_shared' => false])->save();

        $this->travel(4)->hours();

        $this->artisan('marketing:send')->assertExitCode(0);

        $campaign->refresh();
        $this->assertSame(MarketingCampaign::STATUS_FAILED, $campaign->status);
        $this->assertStringContainsString('segment', strtolower($campaign->notes));
        $this->assertSame(0, $campaign->recipients()->count());
        Mail::assertNothingSent();
    }

    public function test_the_wizard_check_counts_on_the_server_and_says_when_a_confirm_is_coming(): void
    {
        collect(range(1, 3))->map(fn () => $this->lead($this->manager));
        $this->lead($this->outsider);

        $template = $this->template();

        $small = $this->actingAs($this->manager)
            ->postJson(route('marketing.campaigns.preview'), [
                'filters' => ['status' => 'new'],
                'marketing_template_id' => $template->id,
            ])
            ->assertOk()
            ->json();

        $this->assertSame(3, $small['total']);
        $this->assertSame(3, $small['sendable']);
        $this->assertFalse($small['confirm_required']);
        $this->assertStringContainsString('Hi', $small['html']);

        config(['marketing.max_per_hour' => 2]);

        $big = $this->actingAs($this->manager)
            ->postJson(route('marketing.campaigns.preview'), [
                'filters' => ['status' => 'new'],
                'marketing_template_id' => $template->id,
            ])
            ->assertOk()
            ->json();

        $this->assertSame(3, $big['total']);
        $this->assertNull($big['sendable']);
        $this->assertTrue($big['confirm_required']);
        $this->assertSame(2, $big['confirm_threshold']);
        // The cadence ceiling is stated here so the wizard can promise it before
        // the first run exists, rather than discovering it on a Monday.
        $this->assertSame(500, $big['recurring_cap']);
    }

    public function test_an_audience_with_nothing_mailable_in_it_is_reported_instead_of_rendered(): void
    {
        $this->lead($this->outsider, ['status' => 'contacted']);

        $this->actingAs($this->manager)
            ->postJson(route('marketing.campaigns.preview'), [
                'filters' => ['status' => 'contacted'],
                'marketing_template_id' => $this->template()->id,
            ])
            ->assertStatus(422)
            ->assertJsonPath('error', 'None of those leads are yours to mail.');
    }

    public function test_the_detail_screen_polls_counters_that_come_from_the_recipient_rows(): void
    {
        collect(range(1, 2))->map(fn () => $this->lead($this->manager));

        $campaign = $this->wizard($this->manager, ['action' => 'send']);
        $this->artisan('marketing:send')->assertExitCode(0);

        $this->actingAs($this->manager)
            ->get(route('marketing.campaigns.show', $campaign))
            ->assertOk()
            ->assertSee('id="cstat-opened"', false)
            ->assertSee('id="cstat-clicked"', false)
            ->assertSee('mail-client privacy prefetch')
            ->assertDontSee('Not measured');

        $this->actingAs($this->manager)
            ->getJson(route('marketing.campaigns.progress', $campaign))
            ->assertOk()
            ->assertJsonPath('status', MarketingCampaign::STATUS_SENT)
            ->assertJsonPath('sent_count', 2)
            ->assertJsonPath('opened_count', 0)
            ->assertJsonPath('clicked_count', 0)
            ->assertJsonPath('open_tracking', false)
            ->assertJsonPath('click_tracking', false)
            ->assertJsonPath('percent', 100)
            ->assertJsonPath('remaining', 0);
    }

    public function test_only_the_definition_is_listed_and_a_run_is_reachable_through_its_cadence(): void
    {
        $this->lead($this->manager);

        $definition = $this->wizard($this->manager, [
            'name' => 'Monday sweep',
            'action' => 'repeat',
            'recurrence' => 'weekly',
            'recurrence_time' => '09:00',
        ]);

        $this->travel(8)->days();
        $this->artisan('marketing:run-recurring')->assertExitCode(0);

        $run = MarketingCampaign::query()->where('parent_campaign_id', $definition->id)->sole();

        $list = $this->actingAs($this->manager)->get(route('marketing.campaigns.index'))->assertOk();

        $list->assertSee('Monday sweep');
        $this->assertStringNotContainsString($run->name, $list->getContent());

        $this->actingAs($this->manager)
            ->get(route('marketing.campaigns.show', $definition))
            ->assertOk()
            ->assertSee($run->name);
    }

    public function test_a_send_somebody_else_started_is_not_theirs_to_read(): void
    {
        $theirs = MarketingCampaign::create([
            'name' => 'Rahul private plan',
            'kind' => MarketingCampaign::KIND_CAMPAIGN,
            'audience' => ['filters' => ['status' => 'new']],
            'status' => MarketingCampaign::STATUS_DRAFT,
            'created_by' => $this->rep->id,
        ]);

        $this->actingAs($this->manager)->get(route('marketing.campaigns.show', $theirs))->assertForbidden();
        $this->actingAs($this->manager)->get(route('marketing.campaigns.index'))->assertOk()->assertDontSee('Rahul private plan');

        // Admin reads the whole mailbox (D25) — that is the audit the mailbox needs.
        $this->actingAs($this->admin)->get(route('marketing.campaigns.show', $theirs))->assertOk();
    }

    public function test_only_a_campaign_that_has_not_become_history_can_be_edited_or_deleted(): void
    {
        collect(range(1, 4))->map(fn () => $this->lead($this->manager));

        $draft = $this->wizard($this->manager, ['action' => 'draft']);
        $sent = $this->wizard($this->manager, ['action' => 'send']);

        $this->assertSame(MarketingCampaign::STATUS_SENDING, $sent->status);

        $this->actingAs($this->manager)->get(route('marketing.campaigns.edit', $draft))->assertOk();
        $this->actingAs($this->manager)->get(route('marketing.campaigns.edit', $sent))->assertForbidden();

        // sales_manager holds create and edit, never delete (D43).
        $this->actingAs($this->manager)->delete(route('marketing.campaigns.destroy', $draft))->assertForbidden();

        $this->actingAs($this->admin)
            ->delete(route('marketing.campaigns.destroy', $draft))
            ->assertRedirect(route('marketing.campaigns.index'));
        $this->assertNull(MarketingCampaign::query()->find($draft->id));

        $this->actingAs($this->admin)
            ->delete(route('marketing.campaigns.destroy', $sent))
            ->assertSessionHas('error', function (string $message) {
                return str_contains($message, 'delivery log');
            });
        $this->assertNotNull(MarketingCampaign::query()->find($sent->id));
    }

    public function test_the_quick_send_list_holds_the_leads_screen_sends_and_not_the_campaigns(): void
    {
        $this->lead($this->rep, ['status' => 'new']);

        // Owned by the same person, so the split being tested is `kind` and not
        // visibility: a campaign row must not surface among one-click sends.
        MarketingCampaign::create([
            'name' => 'Campaign row',
            'kind' => MarketingCampaign::KIND_CAMPAIGN,
            'audience' => ['filters' => ['status' => 'new']],
            'status' => MarketingCampaign::STATUS_DRAFT,
            'created_by' => $this->rep->id,
        ]);

        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'audience_target' => 'filter',
                'filters' => ['status' => 'new'],
                'marketing_template_id' => $this->template()->id,
            ])
            ->assertSessionHasNoErrors();

        $quick = MarketingCampaign::query()->where('kind', MarketingCampaign::KIND_ONE_CLICK)->sole();

        $this->actingAs($this->rep)
            ->get(route('marketing.campaigns.quick'))
            ->assertOk()
            ->assertSee($quick->name)
            ->assertDontSee('Campaign row');

        $this->actingAs($this->rep)
            ->get(route('marketing.campaigns.index'))
            ->assertOk()
            ->assertSee('Campaign row')
            ->assertDontSee($quick->name);
    }
}
