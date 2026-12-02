<?php

namespace Tests\Feature\Automation;

use App\Events\LeadCreated;
use App\Models\Automation;
use App\Models\AutomationEnrollment;
use App\Models\AutomationStepLog;
use App\Models\Lead;
use App\Models\LeadSegment;
use App\Models\MarketingTemplate;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Who may write a rule, and what the editor is allowed to say.
 *
 * The engine reads these rows and then contacts people, so the interesting
 * question is not whether the endpoints return JSON — it is whether a request can
 * store a rule that reaches further than the person who wrote it. Both halves are
 * tested: the grants (view is wide, authoring is not) and the payload (closed
 * vocabulary, real templates, named audience).
 */
class AutomationApiTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private User $rep;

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

        $this->rep = User::factory()->create();
        $this->rep->assignRbacRole('sales');

        config([
            'automation.enabled' => true,
            'automation.contact_cap' => 0,
            'automation.quiet_hours.email.from' => '00:00',
            'automation.quiet_hours.email.to' => '00:00',
            'marketing.enabled' => true,
            'whatsapp.enabled' => true,
        ]);

        Mail::fake();
        Queue::fake();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'New lead nurture',
            'trigger' => Automation::TRIGGER_LEAD_CREATED,
            'trigger_config' => [],
            'entry_rule' => Automation::ENTRY_ONCE,
            'filters' => ['status' => 'new'],
            'steps' => [['type' => Automation::STEP_SEND_EMAIL, 'template_id' => MarketingTemplate::factory()->create()->id]],
            'status' => Automation::STATUS_DRAFT,
        ], $overrides);
    }

    public function test_a_rep_may_read_the_rules_but_cannot_write_one(): void
    {
        $rule = Automation::create([
            'name' => 'Onboarding',
            'status' => Automation::STATUS_ACTIVE,
            'trigger' => Automation::TRIGGER_LEAD_CREATED,
            'trigger_config' => [],
            'steps' => [['type' => Automation::STEP_WAIT, 'hours' => 24]],
            'audience' => ['filters' => ['status' => 'new']],
            'entry_rule' => Automation::ENTRY_ONCE,
            'created_by' => $this->manager->id,
        ]);

        $this->actingAs($this->rep)->getJson('/api/automations')->assertOk();
        $this->actingAs($this->rep)->postJson('/api/automations', $this->payload())->assertForbidden();
        $this->actingAs($this->rep)->postJson('/api/automations/'.$rule->id.'/pause')->assertForbidden();
        $this->actingAs($this->rep)->deleteJson('/api/automations/'.$rule->id)->assertForbidden();

        // The grant is the whole story for a manager, on the same rows.
        $this->actingAs($this->manager)->postJson('/api/automations', $this->payload())->assertCreated();
    }

    public function test_a_role_outside_sales_is_stopped_before_the_permission_is_read(): void
    {
        $marketing = User::factory()->create();
        $marketing->assignRbacRole('marketing_manager');
        $marketing->givePermissionTo('automations.view', 'automations.create');

        $this->actingAs($marketing)->getJson('/api/automations')->assertForbidden();
        $this->actingAs($marketing)->postJson('/api/automations', $this->payload())->assertForbidden();
    }

    public function test_a_manager_cannot_open_a_rule_another_manager_wrote(): void
    {
        $other = User::factory()->create();
        $other->assignRbacRole('sales_manager');

        $theirs = Automation::create([
            'name' => 'Their rule',
            'status' => Automation::STATUS_DRAFT,
            'trigger' => Automation::TRIGGER_LEAD_CREATED,
            'trigger_config' => [],
            'steps' => [['type' => Automation::STEP_WAIT, 'hours' => 12]],
            'audience' => ['filters' => ['source' => 'website']],
            'entry_rule' => Automation::ENTRY_ONCE,
            'created_by' => $other->id,
        ]);

        $this->actingAs($this->manager)->getJson('/api/automations/'.$theirs->id)->assertForbidden();
        $this->actingAs($this->manager)->getJson('/api/automations/'.$theirs->id.'/runs')->assertForbidden();
        $this->actingAs($this->manager)->postJson('/api/automations/'.$theirs->id.'/activate')->assertForbidden();

        $index = $this->actingAs($this->manager)->getJson('/api/automations')->assertOk();
        $this->assertSame([], $index->json('data.data'), 'Someone else\'s rule must not appear in my list.');

        // Admin sees everything: the kill switch has to be reachable from above.
        $admin = User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail();
        $this->actingAs($admin)->getJson('/api/automations/'.$theirs->id)->assertOk();
    }

    public function test_a_rule_has_to_name_the_audience_it_is_for(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/automations', $this->payload(['filters' => []]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('segment_ids');
    }

    public function test_a_step_outside_the_vocabulary_is_refused_and_a_valid_save_keeps_only_whitelisted_keys(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/automations', $this->payload([
                'steps' => [['type' => 'send_sms', 'template_id' => 1]],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('step 1');

        $this->actingAs($this->manager)
            ->postJson('/api/automations', $this->payload([
                'steps' => [['type' => Automation::STEP_WAIT, 'hours' => 6, 'sql' => 'drop table leads']],
            ]))
            ->assertCreated();

        $saved = Automation::query()->latest('id')->firstOrFail();
        $this->assertSame([['type' => Automation::STEP_WAIT, 'hours' => 6]], (array) $saved->steps);
    }

    public function test_a_rule_naming_a_template_that_does_not_exist_is_refused(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/automations', $this->payload([
                'steps' => [['type' => Automation::STEP_SEND_EMAIL, 'template_id' => 9993]],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('steps');
    }

    public function test_a_rejoin_rule_has_to_say_how_long_the_lead_has_to_wait(): void
    {
        $this->actingAs($this->manager)
            ->postJson('/api/automations', $this->payload(['entry_rule' => Automation::ENTRY_REJOIN]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('rejoin_after_days');
    }

    public function test_activating_needs_steps_and_archiving_clears_the_leads_waiting_inside(): void
    {
        $rule = Automation::create([
            'name' => 'Nurture',
            'status' => Automation::STATUS_DRAFT,
            'trigger' => Automation::TRIGGER_LEAD_CREATED,
            'trigger_config' => [],
            'steps' => [['type' => Automation::STEP_WAIT, 'hours' => 48]],
            'audience' => ['filters' => ['status' => 'new']],
            'entry_rule' => Automation::ENTRY_ONCE,
            'created_by' => $this->manager->id,
        ]);

        $empty = Automation::create([
            'name' => 'Empty',
            'status' => Automation::STATUS_DRAFT,
            'trigger' => Automation::TRIGGER_LEAD_CREATED,
            'trigger_config' => [],
            'steps' => [],
            'audience' => ['filters' => ['status' => 'new']],
            'entry_rule' => Automation::ENTRY_ONCE,
            'created_by' => $this->manager->id,
        ]);

        $this->actingAs($this->manager)->postJson('/api/automations/'.$empty->id.'/activate')
            ->assertStatus(422);

        $this->actingAs($this->manager)->postJson('/api/automations/'.$rule->id.'/activate')
            ->assertOk()
            ->assertJsonPath('data.status', Automation::STATUS_ACTIVE);

        $lead = Lead::factory()->create([
            'status' => 'new',
            'source' => 'website',
            'created_by' => $this->manager->id,
            'assigned_to' => $this->manager->id,
        ]);
        event(new LeadCreated($lead, $this->manager->id));

        $this->assertSame(1, AutomationEnrollment::query()->where('automation_id', $rule->id)->count());

        $this->actingAs($this->manager)->postJson('/api/automations/'.$rule->id.'/archive')
            ->assertOk()
            ->assertJsonPath('data.status', Automation::STATUS_ARCHIVED);

        $enrollment = AutomationEnrollment::query()->where('automation_id', $rule->id)->firstOrFail();
        $this->assertSame(AutomationEnrollment::STATUS_STOPPED, $enrollment->status);
        $this->assertSame(AutomationEnrollment::STOP_RULE_PAUSED, $enrollment->stop_reason);
    }

    public function test_the_audience_estimate_refuses_a_filter_that_is_not_the_actors(): void
    {
        $other = User::factory()->create();
        $other->assignRbacRole('sales');

        $private = LeadSegment::create([
            'name' => 'Their private list',
            'rules' => ['filters' => ['status' => 'new']],
            'is_shared' => false,
            'created_by' => $other->id,
        ]);

        $this->actingAs($this->rep)
            ->postJson('/api/automations/estimate', ['segment_ids' => [$private->id]])
            ->assertForbidden();

        $this->actingAs($this->rep)
            ->postJson('/api/automations/estimate', ['filters' => ['status' => 'new']])
            ->assertOk()
            ->assertJsonStructure(['success', 'data' => ['leads']]);
    }

    public function test_a_leads_timeline_is_read_through_the_leads_own_policy(): void
    {
        // The rep's own rule and lead: a sequence only reaches contacts its owner
        // may mail, so the audience below resolves for the rep either way.
        $rule = Automation::create([
            'name' => 'Nurture',
            'status' => Automation::STATUS_ACTIVE,
            'trigger' => Automation::TRIGGER_LEAD_CREATED,
            'trigger_config' => [],
            'steps' => [['type' => Automation::STEP_WAIT, 'hours' => 1]],
            'audience' => ['filters' => ['status' => 'new']],
            'entry_rule' => Automation::ENTRY_ONCE,
            'created_by' => $this->rep->id,
        ]);

        $mine = Lead::factory()->create([
            'status' => 'new',
            'source' => 'website',
            'created_by' => $this->rep->id,
            'assigned_to' => $this->rep->id,
        ]);

        $theirs = Lead::factory()->create([
            'status' => 'new',
            'source' => 'website',
            'created_by' => $this->manager->id,
            'assigned_to' => $this->manager->id,
        ]);

        event(new LeadCreated($mine, $this->rep->id));
        $enrollment = AutomationEnrollment::query()->where('lead_id', $mine->id)->firstOrFail();
        AutomationStepLog::record($enrollment, Automation::STEP_WAIT, AutomationStepLog::OUTCOME_DEFERRED, null, 'Waiting 1h.');

        $this->actingAs($this->rep)->getJson('/api/automations/lead/'.$theirs->id)->assertForbidden();

        $this->actingAs($this->rep)->getJson('/api/automations/lead/'.$mine->id)
            ->assertOk()
            ->assertJsonPath('data.logs.0.action', Automation::STEP_WAIT)
            ->assertJsonPath('data.suppressed.email', false);

        // One lead's history is not a page of everyone else's: the run list stays
        // with the rule's owner, and the rep wrote this one, so use a rule they
        // do not own to show the boundary.
        $notMine = Automation::create([
            'name' => 'Manager rule',
            'status' => Automation::STATUS_ACTIVE,
            'trigger' => Automation::TRIGGER_LEAD_CREATED,
            'trigger_config' => [],
            'steps' => [['type' => Automation::STEP_WAIT, 'hours' => 1]],
            'audience' => ['filters' => ['status' => 'new']],
            'entry_rule' => Automation::ENTRY_ONCE,
            'created_by' => $this->manager->id,
        ]);

        $this->actingAs($this->rep)->getJson('/api/automations/'.$notMine->id.'/runs')->assertForbidden();
        $this->actingAs($this->manager)->getJson('/api/automations/'.$notMine->id.'/runs')->assertOk();
    }

    public function test_the_health_readout_names_the_infrastructure_that_is_missing(): void
    {
        Automation::create([
            'name' => 'Nurture',
            'status' => Automation::STATUS_ACTIVE,
            'trigger' => Automation::TRIGGER_LEAD_CREATED,
            'trigger_config' => [],
            'steps' => [['type' => Automation::STEP_WAIT, 'hours' => 48]],
            'audience' => ['filters' => ['status' => 'new']],
            'entry_rule' => Automation::ENTRY_ONCE,
            'created_by' => $this->manager->id,
        ]);

        $lead = Lead::factory()->create([
            'email' => 'secret.person@example.com',
            'status' => 'new',
            'source' => 'website',
            'created_by' => $this->manager->id,
            'assigned_to' => $this->manager->id,
        ]);
        event(new LeadCreated($lead, $this->manager->id));

        $health = $this->actingAs($this->manager)->getJson('/api/health/automation')->assertOk();

        // Nothing has ticked in this process, which is exactly what a dead cron
        // looks like from the screen — and the only thing a rule can be blamed for.
        $health->assertJsonPath('data.scheduler.last_tick_at', null)
            ->assertJsonPath('data.scheduler.firing', false)
            ->assertJsonPath('data.rules.active', 1)
            ->assertJsonPath('data.enrollments.due_now', 1)
            ->assertJsonStructure([
                'data' => [
                    'flags' => ['automation_enabled', 'email_enabled', 'whatsapp_enabled'],
                    'quiet_hours' => ['email' => ['from', 'to', 'open_now'], 'whatsapp' => ['from', 'to', 'open_now']],
                    'rules' => ['active', 'draft', 'paused', 'archived'],
                    'enrollments' => ['due_now', 'pending', 'completed', 'stopped', 'failed'],
                    'outcomes_24h',
                    'queue' => ['readable', 'depth', 'failed_jobs', 'whatsapp_queued'],
                    'whatsapp' => ['state', 'gateway'],
                ],
            ]);

        // Infrastructure facts only: a health screen must not become a way to read
        // who is inside a sequence.
        $this->assertStringNotContainsString(
            'secret.person@example.com',
            json_encode($health->json(), JSON_THROW_ON_ERROR),
        );

        $this->artisan('automation:run')->assertExitCode(0);

        $after = $this->actingAs($this->manager)->getJson('/api/health/automation')->assertOk();
        $this->assertTrue($after->json('data.scheduler.firing'));
        $this->assertSame(0, $after->json('data.enrollments.due_now'));
        $this->assertSame(1, $after->json('data.enrollments.pending'), 'A waiting step is counted, not lost.');
        $this->assertSame(1, $after->json('data.outcomes_24h.deferred'));

        $admin = User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail();
        $this->actingAs($admin)->getJson('/api/health/automation')->assertOk();
    }

    public function test_the_editor_metadata_is_the_same_vocabulary_the_runner_reads(): void
    {
        $meta = $this->actingAs($this->manager)->getJson('/api/automations/meta')->assertOk();

        $meta->assertJsonPath('data.step_types', Automation::STEP_TYPES);
        $meta->assertJsonPath('data.triggers', Automation::TRIGGERS);
        $meta->assertJsonPath('data.entry_rules', Automation::ENTRY_RULES);
        $this->assertSame(
            array_keys((array) config('automation.condition_fields')),
            array_keys($meta->json('data.conditions')),
        );
    }
}
