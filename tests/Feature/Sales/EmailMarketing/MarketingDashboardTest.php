<?php

namespace Tests\Feature\Sales\EmailMarketing;

use App\Models\Lead;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use App\Models\MarketingTemplate;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Email Marketing dashboard, and where it lives in the menu.
 *
 * Two promises this file holds:
 *   1. A number on this screen is a count of rows that exist. Nothing is
 *      estimated, and the metrics no code writes (opens, clicks) are stated as
 *      unmeasured rather than rendered as 0 — a 0% open rate reads as a result.
 *   2. The screen sits under the Lead Email section and inherits its gate
 *      exactly: same permission, same structural sales-only rule, no new
 *      permission for someone to forget to tick.
 */
class MarketingDashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $rep;

    private User $teammate;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin', 'is_active' => '1']
        );

        $this->seed(RolePermissionSeeder::class);

        $this->rep = User::factory()->withRbacRole('sales')->create(['name' => 'Rahul Verma']);
        $this->teammate = User::factory()->withRbacRole('sales')->create(['name' => 'Sana Khan']);

        config([
            'marketing.enabled' => true,
            'marketing.per_user_daily_cap' => 150,
            'mail.marketing_from.address' => 'marketing@iconicpages.test',
            'mail.mailers.marketing_smtp.host' => 'smtp.hostinger.com',
        ]);
    }

    private function send(User $owner, string $name, string $kind = MarketingCampaign::KIND_ONE_CLICK): MarketingCampaign
    {
        return MarketingCampaign::create([
            'name' => $name,
            'kind' => $kind,
            'status' => MarketingCampaign::STATUS_SENT,
            'created_by' => $owner->id,
            'started_at' => now()->subHours(2),
        ]);
    }

    private function recipient(MarketingCampaign $campaign, string $status, array $attributes = []): MarketingCampaignRecipient
    {
        $lead = Lead::factory()->create(['created_by' => $campaign->created_by, 'assigned_to' => $campaign->created_by]);

        return MarketingCampaignRecipient::create(array_merge([
            'marketing_campaign_id' => $campaign->id,
            'marketing_template_id' => $campaign->marketing_template_id,
            'lead_id' => $lead->id,
            'email' => 'lead'.$lead->id.'@example.com',
            'status' => $status,
            'sent_at' => $status === MarketingCampaignRecipient::STATUS_SENT ? now()->subHours(2) : null,
        ], $attributes));
    }

    public function test_the_route_lives_under_the_lead_email_gate_and_no_new_permission(): void
    {
        $url = route('marketing.dashboard', [], false);

        $this->assertSame('/marketing/dashboard', $url);

        $marketing = User::factory()->create();
        $marketing->assignRbacRole('marketing_manager');

        // Structural gate first: even a role handed email_marketing.view by
        // accident stops here, because the route carries sales_only.
        $this->actingAs($marketing)->get($url)->assertForbidden();

        $this->actingAs($this->rep)->get($url)->assertOk();
        $this->actingAs($this->admin)->get($url)->assertOk();
    }

    public function test_the_dashboard_is_offered_inside_the_lead_email_submenu(): void
    {
        $leadEmail = collect(config('navigation.sections'))
            ->flatMap(fn (array $section) => $section['items'] ?? [])
            ->first(fn (array $item) => ($item['label'] ?? null) === 'Lead Email');

        $this->assertNotNull($leadEmail, 'The Lead Email section disappeared from the menu.');
        $this->assertSame('email_marketing.view', $leadEmail['permission']);

        $children = collect($leadEmail['children'])->pluck('label')->all();

        // First, because it is the screen a person opens, not the one they reach
        // once they already know what they want. Campaigns joined it in P7: a
        // scheduled send is the same object as a quick send, so it belongs beside
        // the copy it uses rather than in another section.
        $this->assertSame(['Dashboard', 'Campaigns', 'Reports', 'Email Templates', 'Do Not Mail List'], $children);

        $dashboard = $leadEmail['children'][0];
        $this->assertSame('marketing.dashboard', $dashboard['route']);
        $this->assertSame('email_marketing.view', $dashboard['permission']);

        // Rendered nav: the submenu actually reaches the screen for a sales rep.
        $this->actingAs($this->rep)
            ->get(route('leads.index'))
            ->assertSee('Lead Email')
            ->assertSee(route('marketing.dashboard', absolute: false), false);
    }

    public function test_every_headline_number_is_a_count_of_existing_rows(): void
    {
        $campaign = $this->send($this->rep, 'Diwali shortlist');

        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SENT);
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SENT);
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SKIPPED, [
            'skip_reason' => MarketingCampaignRecipient::SKIP_COOLDOWN,
        ]);
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_FAILED, [
            'error_message' => 'SMTP connect timeout',
        ]);
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_PENDING);

        $campaign->refreshCounters();

        $response = $this->actingAs($this->rep)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertViewHas('sent7', 2)
            ->assertViewHas('skipped7', 1)
            ->assertViewHas('failed7', 1)
            ->assertViewHas('queued', 1)
            ->assertViewHas('sentToday', 2)
            ->assertViewHas('recentSends', fn ($rows) => $rows->pluck('name')->contains('Diwali shortlist'));

        $response->assertSee('2 sent', false)
            ->assertSee('1 skipped', false)
            ->assertSee('1 failed', false);
    }

    public function test_skip_reasons_are_explained_instead_of_dumped_as_a_column_value(): void
    {
        $campaign = $this->send($this->rep, 'Website enquiry sweep');

        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SKIPPED, [
            'skip_reason' => MarketingCampaignRecipient::SKIP_SUPPRESSED,
        ]);
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SKIPPED, [
            'skip_reason' => MarketingCampaignRecipient::SKIP_DAILY_CAP,
        ]);

        $this->actingAs($this->rep)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertViewHas('skipReasons', fn ($reasons) => $reasons->has('suppressed') && $reasons->has('daily_cap'))
            ->assertSee('On the do-not-mail list')
            ->assertSee('Your daily sending allowance ran out')
            // The column value never reaches the page; only its description does.
            ->assertDontSee('daily_cap');
    }

    public function test_opens_and_clicks_are_named_as_unmeasured_and_never_rendered_as_zeros(): void
    {
        $campaign = $this->send($this->rep, 'Old customers');
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SENT);
        $campaign->refreshCounters();

        $response = $this->actingAs($this->rep)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertSee('Opens and clicks are tracked only when a campaign opts in');

        // The dead columns and the words they would have produced.
        foreach (['Open rate', 'Click rate', 'opened_count', 'clicked_count'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $response->getContent());
        }
    }

    public function test_a_salesperson_sees_their_own_sends_and_not_a_teammates(): void
    {
        $this->send($this->rep, 'Rahul shortlist');
        $this->send($this->teammate, 'Sana shortlist');

        $this->actingAs($this->rep)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertSee('Rahul shortlist')
            ->assertDontSee('Sana shortlist');
    }

    public function test_an_admin_sees_the_whole_mailbox(): void
    {
        $this->send($this->rep, 'Rahul shortlist');
        $this->send($this->teammate, 'Sana shortlist');

        $this->actingAs($this->admin)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertSee('Rahul shortlist')
            ->assertSee('Sana shortlist');
    }

    public function test_the_daily_allowance_is_counted_for_sales_and_stated_as_absent_for_admin(): void
    {
        $campaign = $this->send($this->rep, 'Morning sweep');
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SENT);

        $this->actingAs($this->rep)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertSee('1 of 150 sent today')
            ->assertSee('149 left before your daily ceiling');

        // Admins are exempt from the per-sender cap (D25), so showing them a
        // meter that never moves would be a lie about their own account.
        $this->actingAs($this->admin)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertSee('No per-person ceiling on your account');
    }

    public function test_the_screen_states_which_mailbox_the_mail_leaves_from(): void
    {
        $this->actingAs($this->rep)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertSee('marketing@iconicpages.test')
            ->assertSee('smtp.hostinger.com');
    }

    public function test_a_disabled_engine_is_said_loudly_instead_of_looking_like_a_quiet_week(): void
    {
        config(['marketing.enabled' => false]);

        $this->actingAs($this->rep)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertSee('Sending is switched off')
            ->assertSee('MARKETING_ENABLED=true');
    }

    public function test_no_segment_yet_becomes_a_way_to_make_one_rather_than_an_empty_box(): void
    {
        $this->actingAs($this->rep)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertSee('No segment exists yet')
            ->assertSee('Create your first filter')
            ->assertSee(route('lead_segments.create', absolute: false), false);
    }

    public function test_the_suppression_card_counts_the_list_the_senders_cannot_see(): void
    {
        MarketingSuppression::suppress('opted.out@example.com', MarketingSuppression::REASON_UNSUBSCRIBED);
        MarketingSuppression::suppress('dead@example.com', MarketingSuppression::REASON_BOUNCED);
        MarketingSuppression::suppress('ceo@rival.com', MarketingSuppression::REASON_MANUAL);

        $campaign = $this->send($this->rep, 'Stale list sweep');
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SKIPPED, [
            'skip_reason' => MarketingCampaignRecipient::SKIP_SUPPRESSED,
        ]);

        $this->actingAs($this->rep)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertSee('Unsubscribed')
            ->assertSee('Hard-bounced')
            // The manage link belongs to whoever may release an address.
            ->assertDontSee(route('marketing.suppressions.index', absolute: false), false);

        $this->actingAs($this->admin)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertSee(route('marketing.suppressions.index', absolute: false), false);
    }

    public function test_the_audience_card_accounts_for_the_leads_that_cannot_be_mailed(): void
    {
        Lead::factory()->count(3)->create([
            'created_by' => $this->rep->id,
            'assigned_to' => $this->rep->id,
            'email' => 'someone@example.com',
        ]);
        Lead::factory()->count(2)->create([
            'created_by' => $this->rep->id,
            'assigned_to' => $this->rep->id,
            // '' not null: leads.email is NOT NULL, and an empty address is what
            // a partial import actually leaves behind.
            'email' => '',
        ]);

        $this->actingAs($this->rep)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertViewHas('audience', fn (array $a) => $a['total'] === 5 && $a['noEmail'] === 2)
            ->assertSee('a send to everyone mails 3');
    }

    public function test_templates_are_ranked_by_work_actually_done(): void
    {
        // Ranking is deliberately mailbox-wide, not per sender: the useful
        // question is which body the team is actually putting in front of
        // leads, and templates are shared objects.
        $quiet = MarketingTemplate::factory()->create(['name' => 'Quiet note']);
        $busy = MarketingTemplate::factory()->create(['name' => 'Busy follow-up']);

        $mine = $this->send($this->rep, 'Ranked', MarketingCampaign::KIND_FOLLOWUP);
        $mine->forceFill(['marketing_template_id' => $busy->id])->save();
        $theirs = $this->send($this->teammate, 'Not mine', MarketingCampaign::KIND_ONE_CLICK);
        $theirs->forceFill(['marketing_template_id' => $quiet->id])->save();

        $this->recipient($mine, MarketingCampaignRecipient::STATUS_SENT, ['marketing_template_id' => $busy->id]);
        $this->recipient($mine, MarketingCampaignRecipient::STATUS_SENT, ['marketing_template_id' => $busy->id]);
        $this->recipient($theirs, MarketingCampaignRecipient::STATUS_SENT, ['marketing_template_id' => $quiet->id]);

        $this->actingAs($this->rep)->get(route('marketing.dashboard'))
            ->assertOk()
            ->assertViewHas('templates', fn ($rows) => $rows->first()->name === 'Busy follow-up'
                && $rows->first()->sent_7d_count === 2
                && $rows->last()->name === 'Quiet note')
            ->assertSee('Busy follow-up')
            ->assertDontSee('Not mine');
    }
}
