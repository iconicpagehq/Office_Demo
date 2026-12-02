<?php

namespace Tests\Feature\Automation;

use App\Events\FollowupCompleted;
use App\Events\LeadCreated;
use App\Events\LeadStatusChanged;
use App\Jobs\SendWhatsappMessage;
use App\Models\Automation;
use App\Models\AutomationEnrollment;
use App\Models\AutomationStepLog;
use App\Models\Lead;
use App\Models\LeadFollowup;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use App\Models\MarketingTemplate;
use App\Models\User;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * The safety cases for the cross-channel engine.
 *
 * Every test here asks the same question in a different costume: can a rule that
 * nobody is watching reach a contact the human-run screens would refuse? The
 * answer has to be no for suppression, the contact cap and quiet hours, and yes
 * for everything else — a step that quietly disappears is as bad as a send that
 * should not have happened.
 */
class AutomationEngineTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin']
        );

        $this->seed(RolePermissionSeeder::class);

        $this->manager = User::factory()->create();
        $this->manager->assignRbacRole('sales_manager');

        config([
            'automation.enabled' => true,
            'automation.batch_per_run' => 20,
            'automation.contact_cap' => 0,
            // from === to means "no window" in AutomationWindow, so the ordinary
            // tests never depend on the clock the suite happens to run under.
            'automation.quiet_hours.email.from' => '00:00',
            'automation.quiet_hours.email.to' => '00:00',
            'automation.quiet_hours.whatsapp.from' => '00:00',
            'automation.quiet_hours.whatsapp.to' => '00:00',
            'marketing.enabled' => true,
            'marketing.sync_send_max' => 10,
            'marketing.sleep_ms' => 0,
            'marketing.cooldown_hours' => 24,
            'whatsapp.enabled' => true,
        ]);

        Mail::fake();
        Queue::fake();
    }

    private function rule(array $overrides = []): Automation
    {
        return Automation::create(array_merge([
            'name' => 'New lead nurture',
            'status' => Automation::STATUS_ACTIVE,
            'trigger' => Automation::TRIGGER_LEAD_CREATED,
            'trigger_config' => [],
            'steps' => [['type' => Automation::STEP_SEND_EMAIL, 'template_id' => MarketingTemplate::factory()->create()->id]],
            'audience' => ['filters' => ['status' => 'new']],
            'entry_rule' => Automation::ENTRY_ONCE,
            'created_by' => $this->manager->id,
        ], $overrides));
    }

    private function lead(array $overrides = []): Lead
    {
        return Lead::factory()->create(array_merge([
            'name' => 'Asha Rao',
            'email' => 'asha@example.com',
            'phone' => '9876543210',
            'company' => 'Rao Textiles',
            'status' => 'new',
            'source' => 'website',
            'created_by' => $this->manager->id,
            'assigned_to' => $this->manager->id,
        ], $overrides));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function tick(int $times = 1): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->artisan('automation:run')->assertExitCode(0);
        }
    }

    public function test_the_engine_off_switch_enrolls_nobody_and_sends_nothing(): void
    {
        config(['automation.enabled' => false]);

        $this->rule();
        $lead = $this->lead();

        event(new LeadCreated($lead, $this->manager->id));
        $this->assertSame(0, AutomationEnrollment::query()->count());

        $this->artisan('automation:run')->assertExitCode(0);
        $this->assertSame(0, MarketingCampaignRecipient::query()->count());

        // Back on, the same lead joins: the switch pauses the engine, it does not
        // permanently mark the contacts it was off for.
        config(['automation.enabled' => true]);
        event(new LeadCreated($lead, $this->manager->id));
        $this->assertSame(1, AutomationEnrollment::query()->count());
    }

    public function test_a_lead_joins_a_rule_once_even_when_the_event_is_replayed(): void
    {
        $this->rule();
        $lead = $this->lead();

        event(new LeadCreated($lead, $this->manager->id));
        event(new LeadCreated($lead, $this->manager->id));
        $this->tick();

        $this->assertSame(1, AutomationEnrollment::query()->where('lead_id', $lead->id)->count());
        $this->assertSame(1, MarketingCampaignRecipient::query()->count());
    }

    public function test_a_status_rule_only_fires_for_the_status_it_was_written_for(): void
    {
        $this->rule([
            'trigger' => Automation::TRIGGER_LEAD_STATUS_CHANGED,
            'trigger_config' => ['to' => 'won'],
            'audience' => [],
            'entry_rule' => Automation::ENTRY_EVERY_EVENT,
        ]);

        $lead = $this->lead(['status' => 'new']);

        event(new LeadStatusChanged($lead, 'new', 'lost', $this->manager->id));
        $this->assertSame(0, AutomationEnrollment::query()->count());

        $lead->forceFill(['status' => 'won'])->save();
        event(new LeadStatusChanged($lead, 'new', 'won', $this->manager->id));
        $this->assertSame(1, AutomationEnrollment::query()->count());
    }

    public function test_a_suppressed_contact_is_never_mailed_by_a_sequence(): void
    {
        $template = MarketingTemplate::factory()->create();
        $this->rule(['steps' => [['type' => Automation::STEP_SEND_EMAIL, 'template_id' => $template->id]]]);

        $lead = $this->lead();
        MarketingSuppression::suppress($lead->email, MarketingSuppression::REASON_MANUAL, $lead->id, $this->manager->id);

        event(new LeadCreated($lead, $this->manager->id));
        $this->tick();

        $log = AutomationStepLog::query()->where('lead_id', $lead->id)->firstOrFail();

        $this->assertSame(AutomationStepLog::OUTCOME_SKIPPED, $log->outcome);
        $this->assertSame('email', $log->channel);
        $this->assertSame(
            0,
            MarketingCampaignRecipient::query()->whereIn('status', [
                MarketingCampaignRecipient::STATUS_PENDING,
                MarketingCampaignRecipient::STATUS_SENDING,
                MarketingCampaignRecipient::STATUS_SENT,
            ])->count(),
            'A sequence must not put a suppressed address back on the wire.'
        );
        Mail::assertNotSent(\App\Mail\MarketingCampaignMail::class);
    }

    public function test_the_contact_cap_stops_a_run_instead_of_skipping_one_step_at_a_time(): void
    {
        config(['automation.contact_cap' => 2]);

        $this->rule();
        $lead = $this->lead();

        foreach ([1, 2] as $i) {
            AutomationStepLog::record(
                AutomationEnrollment::query()->create([
                    'automation_id' => Automation::query()->value('id'),
                    'lead_id' => $lead->id,
                    'entry_key' => 'cap-filler-'.$i,
                    'status' => AutomationEnrollment::STATUS_COMPLETED,
                    'step_index' => 1,
                ]),
                Automation::STEP_SEND_EMAIL,
                AutomationStepLog::OUTCOME_QUEUED,
                'email',
                'Prior contact.',
            );
        }

        event(new LeadCreated($lead, $this->manager->id));
        $this->tick();

        $enrollment = AutomationEnrollment::query()
            ->where('lead_id', $lead->id)
            ->where('entry_key', Automation::TRIGGER_LEAD_CREATED)
            ->firstOrFail();

        $this->assertSame(AutomationEnrollment::STATUS_STOPPED, $enrollment->status);
        $this->assertSame(AutomationEnrollment::STOP_CONTACT_CAP, $enrollment->stop_reason);
        $this->assertSame(0, MarketingCampaignRecipient::query()->count());
    }

    public function test_a_wait_holds_the_sequence_and_the_next_step_runs_after_it(): void
    {
        $template = MarketingTemplate::factory()->create();

        $this->rule(['steps' => [
            ['type' => Automation::STEP_WAIT, 'hours' => 48],
            ['type' => Automation::STEP_SEND_EMAIL, 'template_id' => $template->id],
        ]]);

        $lead = $this->lead();
        event(new LeadCreated($lead, $this->manager->id));

        $this->tick();
        $enrollment = AutomationEnrollment::query()->firstOrFail();

        $this->assertSame(1, $enrollment->step_index);
        $this->assertSame(AutomationEnrollment::STATUS_PENDING, $enrollment->status);
        $this->assertTrue($enrollment->due_at->isFuture());
        $this->assertSame(0, MarketingCampaignRecipient::query()->count());

        $this->travel(49)->hours();
        $this->tick();

        $this->assertSame(1, MarketingCampaignRecipient::query()->count());
        $this->assertSame(2, $enrollment->fresh()->step_index);
    }

    public function test_quiet_hours_defer_the_step_to_the_next_opening_without_losing_it(): void
    {
        config([
            'automation.quiet_hours.email.from' => '22:00',
            'automation.quiet_hours.email.to' => '07:00',
        ]);

        $this->travelTo(\Illuminate\Support\Carbon::parse('today 23:00'));

        $this->rule();
        $lead = $this->lead();
        event(new LeadCreated($lead, $this->manager->id));

        $this->tick();

        $enrollment = AutomationEnrollment::query()->firstOrFail();
        $log = AutomationStepLog::query()->where('lead_id', $lead->id)->firstOrFail();

        $this->assertSame(AutomationStepLog::OUTCOME_DEFERRED, $log->outcome);
        $this->assertSame(AutomationEnrollment::STATUS_PENDING, $enrollment->status);
        $this->assertSame(0, $enrollment->step_index, 'A deferred step is still the step to run.');
        $this->assertSame('07:00', $enrollment->due_at->format('H:i'));
        $this->assertSame(0, MarketingCampaignRecipient::query()->count());
    }

    public function test_a_whatsapp_step_queues_on_the_gateway_and_honours_a_number_opt_out(): void
    {
        $snippet = WaTemplate::create([
            'name' => 'Nudge',
            'body' => 'Hi {{name}}, quick note about your project.',
            'created_by' => $this->manager->id,
        ]);

        $this->rule(['steps' => [['type' => Automation::STEP_SEND_WHATSAPP, 'wa_template_id' => $snippet->id]]]);
        $lead = $this->lead();

        event(new LeadCreated($lead, $this->manager->id));
        $this->tick();

        Queue::assertPushed(SendWhatsappMessage::class, 1);
        $this->assertSame('Hi Asha Rao, quick note about your project.', WaMessage::query()->firstOrFail()->body);

        $second = $this->lead(['email' => 'second@example.com', 'phone' => '9876500001']);
        MarketingSuppression::suppressPhone($second->phone, MarketingSuppression::REASON_UNSUBSCRIBED, $second->id);

        event(new LeadCreated($second, $this->manager->id));
        $this->tick();

        Queue::assertPushed(SendWhatsappMessage::class, 1);
        $this->assertSame(
            AutomationStepLog::OUTCOME_SKIPPED,
            AutomationStepLog::query()->where('lead_id', $second->id)->where('channel', 'whatsapp')->firstOrFail()->outcome,
        );
    }

    public function test_an_inbound_stop_reply_suppresses_the_number_and_ends_the_run(): void
    {
        $snippet = WaTemplate::create(['name' => 'Later', 'body' => 'Following up next week.', 'created_by' => $this->manager->id]);

        $this->rule(['steps' => [
            ['type' => Automation::STEP_WAIT, 'hours' => 24],
            ['type' => Automation::STEP_SEND_WHATSAPP, 'wa_template_id' => $snippet->id],
        ]]);

        $lead = $this->lead();
        event(new LeadCreated($lead, $this->manager->id));
        $this->tick();

        $this->assertSame(AutomationEnrollment::STATUS_PENDING, AutomationEnrollment::query()->firstOrFail()->status);

        app(\App\Services\WaEventProcessor::class)->handle('messages.upsert', [
            'messages' => [[
                'id' => 'STOP-ECHO-1',
                'remote_jid' => '919876543210@s.whatsapp.net',
                'text' => 'STOP',
                'type' => 'conversation',
                'from_me' => false,
            ]],
        ]);

        $this->assertTrue(MarketingSuppression::isPhoneSuppressed($lead->phone));
        $this->assertSame(
            AutomationEnrollment::STOP_OPT_OUT,
            AutomationEnrollment::query()->firstOrFail()->stop_reason,
        );
    }

    public function test_a_completed_followup_moves_a_lead_into_the_rule_that_listens_for_it(): void
    {
        $this->rule([
            'trigger' => Automation::TRIGGER_FOLLOWUP_COMPLETED,
            'audience' => [],
        ]);

        $lead = $this->lead();
        $followup = LeadFollowup::create([
            'lead_id' => $lead->id,
            'user_id' => $this->manager->id,
            'followup_date' => now()->subHour(),
            'followup_type' => 'call',
            'status' => 'pending',
        ]);

        event(new FollowupCompleted($followup, $this->manager->id));

        $this->assertSame(1, AutomationEnrollment::query()->where('lead_id', $lead->id)->count());
    }

    public function test_the_tick_advances_one_step_per_lead_per_run(): void
    {
        $template = MarketingTemplate::factory()->create();

        $this->rule(['steps' => [
            ['type' => Automation::STEP_SEND_EMAIL, 'template_id' => $template->id],
            ['type' => Automation::STEP_CREATE_FOLLOWUP, 'days' => 2, 'followup_type' => 'call'],
        ]]);

        $lead = $this->lead();
        event(new LeadCreated($lead, $this->manager->id));

        $this->tick();

        $this->assertSame(1, AutomationEnrollment::query()->firstOrFail()->step_index);
        $this->assertSame(0, LeadFollowup::query()->where('lead_id', $lead->id)->count());

        $this->tick();

        $this->assertSame(1, LeadFollowup::query()->where('lead_id', $lead->id)->count());
        $this->assertSame(2, AutomationEnrollment::query()->firstOrFail()->step_index);
        $this->assertSame(AutomationEnrollment::STATUS_PENDING, AutomationEnrollment::query()->firstOrFail()->status);

        // The run closes on the tick that finds no step waiting, not inside the
        // write that moved the pointer — so the count of ticks is the count of
        // steps plus one, and a trailing wait keeps the due_at it was given.
        $this->tick();

        $this->assertSame(AutomationEnrollment::STATUS_COMPLETED, AutomationEnrollment::query()->firstOrFail()->status);
        $this->assertSame(1, MarketingCampaignRecipient::query()->count());
    }

    public function test_a_dry_run_reports_the_next_moves_and_changes_nothing(): void
    {
        $this->rule();
        $lead = $this->lead();
        event(new LeadCreated($lead, $this->manager->id));

        $this->artisan('automation:run --dry-run')->assertExitCode(0);

        $enrollment = AutomationEnrollment::query()->firstOrFail();
        $this->assertSame(0, $enrollment->step_index);
        $this->assertSame(AutomationEnrollment::STATUS_PENDING, $enrollment->status);
        $this->assertSame(0, AutomationStepLog::query()->count());
        $this->assertSame(0, MarketingCampaignRecipient::query()->count());
    }

    public function test_a_row_held_by_a_dead_tick_runs_once_when_it_is_reclaimed(): void
    {
        config(['automation.stale_minutes' => 15]);

        $this->rule();
        $lead = $this->lead();
        event(new LeadCreated($lead, $this->manager->id));

        // What a PHP process killed mid-step leaves behind: the row held as
        // `running`, with its step still unwritten.
        $this->assertCount(1, AutomationEnrollment::claim(1));
        $this->assertSame(AutomationEnrollment::STATUS_RUNNING, AutomationEnrollment::query()->firstOrFail()->status);

        $this->tick();

        $this->assertSame(0, MarketingCampaignRecipient::query()->count());
        $this->assertSame(AutomationEnrollment::STATUS_RUNNING, AutomationEnrollment::query()->firstOrFail()->status);

        // It comes back only once the holder is provably gone, and then the step
        // runs exactly once — a second time would be the duplicate send.
        AutomationEnrollment::query()->update(['updated_at' => now()->subMinutes(20)]);

        $this->tick();

        $this->assertSame(1, MarketingCampaignRecipient::query()->count());
        $this->assertSame(1, AutomationEnrollment::query()->firstOrFail()->step_index);
        $this->assertSame(AutomationEnrollment::STATUS_PENDING, AutomationEnrollment::query()->firstOrFail()->status);
    }

    public function test_a_step_that_throws_is_written_up_then_retried_and_failed_loudly(): void
    {
        config(['automation.max_attempts' => 3, 'automation.retry_after_minutes' => 30]);

        $this->rule();
        $lead = $this->lead();
        event(new LeadCreated($lead, $this->manager->id));

        $campaigns = $this->mock(\App\Services\MarketingCampaignService::class);
        $campaigns->shouldReceive('followupSend')
            ->andThrow(new \RuntimeException('The mailbox refused the connection.'));

        $this->tick();

        $enrollment = AutomationEnrollment::query()->firstOrFail();
        $this->assertSame(AutomationEnrollment::STATUS_PENDING, $enrollment->status);
        $this->assertSame(1, $enrollment->attempts);
        $this->assertSame(0, $enrollment->step_index);
        $this->assertStringContainsString('refused the connection', (string) $enrollment->last_error);
        // Backing off rather than hammering a dead mailbox every minute.
        $this->assertTrue($enrollment->due_at->gt(now()->addMinutes(29)));
        $this->assertSame(
            AutomationStepLog::OUTCOME_FAILED,
            (string) AutomationStepLog::query()->latest('id')->value('outcome'),
        );

        $again = function () use ($enrollment): void {
            AutomationEnrollment::query()->whereKey($enrollment->id)->update(['due_at' => now()->subMinute()]);
            $this->tick();
        };

        $again();
        $this->assertSame(2, AutomationEnrollment::query()->firstOrFail()->attempts);

        // The last attempt gives up on the run instead of looping forever, and
        // says so on the row the health read-out counts.
        $again();

        $final = AutomationEnrollment::query()->firstOrFail();
        $this->assertSame(AutomationEnrollment::STATUS_FAILED, $final->status);
        $this->assertNull($final->due_at);
        $this->assertNotNull($final->finished_at);
        $this->assertSame(0, MarketingCampaignRecipient::query()->count());
        $this->assertSame(3, AutomationStepLog::query()->count());
    }
}
