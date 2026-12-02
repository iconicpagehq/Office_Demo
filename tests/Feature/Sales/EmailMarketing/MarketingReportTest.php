<?php

namespace Tests\Feature\Sales\EmailMarketing;

use App\Models\Lead;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use App\Models\MarketingTemplate;
use App\Models\User;
use App\Services\MarketingReportService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

class MarketingReportTest extends TestCase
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
        $this->outsider = User::factory()->withRbacRole('sales_manager')->create(['name' => 'Vikram Rao']);
    }

    private function campaign(User $owner, array $attributes = []): MarketingCampaign
    {
        return MarketingCampaign::create(array_merge([
            'name' => 'Campaign '.uniqid(),
            'kind' => MarketingCampaign::KIND_CAMPAIGN,
            'status' => MarketingCampaign::STATUS_SENT,
            'created_by' => $owner->id,
            'started_at' => now()->subHour(),
            'completed_at' => now(),
            'open_tracking' => true,
            'click_tracking' => true,
        ], $attributes));
    }

    private function recipient(MarketingCampaign $campaign, string $status = MarketingCampaignRecipient::STATUS_SENT, array $attributes = []): MarketingCampaignRecipient
    {
        $lead = Lead::factory()->create([
            'created_by' => $campaign->created_by ?? $this->manager->id,
            'assigned_to' => $campaign->created_by ?? $this->manager->id,
        ]);

        return MarketingCampaignRecipient::create(array_merge([
            'marketing_campaign_id' => $campaign->id,
            'lead_id' => $lead->id,
            'email' => 'lead'.$lead->id.'@example.com',
            'name' => 'Lead '.$lead->id,
            'status' => $status,
            'sent_at' => $status === MarketingCampaignRecipient::STATUS_SENT ? now()->subMinutes(30) : null,
        ], $attributes));
    }

    public function test_reports_keep_the_existing_sales_and_permission_boundaries(): void
    {
        $campaign = $this->campaign($this->manager, ['name' => 'Manager send']);

        $marketing = User::factory()->create();
        $marketing->assignRbacRole('marketing_manager');
        $marketing->givePermissionTo('email_marketing.reports', 'email_marketing.export');

        $this->actingAs($marketing)->get(route('marketing.reports.index'))->assertForbidden();
        $this->actingAs($this->rep)->get(route('marketing.reports.index'))->assertForbidden();

        $this->actingAs($this->manager)->get(route('marketing.reports.index'))
            ->assertOk()
            ->assertSee('Manager send')
            ->assertDontSee(route('marketing.reports.export', absolute: false), false);

        $this->actingAs($this->manager)
            ->get(route('marketing.reports.export', ['format' => 'csv']))
            ->assertForbidden();

        $this->actingAs($this->manager)
            ->get(route('marketing.reports.recipients.export', [$campaign, 'format' => 'csv']))
            ->assertForbidden();

        $this->actingAs($this->admin)->get(route('marketing.reports.index'))->assertOk();
        $this->actingAs($this->admin)
            ->get(route('marketing.reports.export', ['format' => 'csv']))
            ->assertOk()
            ->assertDownload();
    }

    public function test_reports_are_in_the_lead_email_menu_for_managers_and_admin_only(): void
    {
        $leadEmail = collect(config('navigation.sections'))
            ->flatMap(fn (array $section) => $section['items'] ?? [])
            ->first(fn (array $item) => ($item['label'] ?? null) === 'Lead Email');

        $reports = collect($leadEmail['children'])->firstWhere('label', 'Reports');

        $this->assertSame('marketing.reports.index', $reports['route']);
        $this->assertSame('email_marketing.reports', $reports['permission']);

        $this->actingAs($this->manager)->get(route('leads.index'))
            ->assertSee(route('marketing.reports.index', absolute: false), false);

        $this->actingAs($this->rep)->get(route('leads.index'))
            ->assertDontSee(route('marketing.reports.index', absolute: false), false);
    }

    public function test_every_send_metric_comes_from_recipient_rows_not_cached_counters(): void
    {
        $campaign = $this->campaign($this->manager, ['name' => 'Truthful funnel']);
        $campaign->forceFill([
            'recipient_count' => 999,
            'sent_count' => 999,
            'failed_count' => 999,
            'opened_count' => 999,
            'clicked_count' => 999,
            'unsubscribed_count' => 999,
        ])->save();

        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SENT, [
            'opened_at' => now()->subMinutes(20),
            'clicked_at' => now()->subMinutes(10),
        ]);
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SENT);
        $unsubscribed = $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SENT);
        MarketingSuppression::suppress($unsubscribed->email, MarketingSuppression::REASON_UNSUBSCRIBED);
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_FAILED, ['failed_at' => now()]);
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_PENDING);
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SENDING);
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SKIPPED, ['skip_reason' => MarketingCampaignRecipient::SKIP_BOUNCED]);
        $campaign->forceFill(['pre_queue_skipped_count' => 4])->save();

        $this->actingAs($this->manager)->get(route('marketing.reports.index'))
            ->assertOk()
            ->assertViewHas('campaigns', fn ($rows) => $rows->contains(
                fn (MarketingCampaign $row) => $row->is($campaign)
                    && $row->recipient_rows_count === 7
                    && $row->queued_count === 2
                    && $row->sent_recipient_count === 3
                    && $row->failed_recipient_count === 1
                    && $row->skipped_recipient_count === 1
                    && $row->pre_queue_skipped_count === 4
                    && $row->opened_recipient_count === 1
                    && $row->clicked_recipient_count === 1
                    && $row->current_unsubscribed_count === 1
            ))
            ->assertSee('Mailbox accepted these messages; inbox delivery is not confirmed.')
            ->assertSee('It is current state, not an unsubscribe attributed to this campaign.')
            ->assertDontSee('Open rate', false)
            ->assertDontSee('Click rate', false);
    }

    public function test_untracked_sends_show_off_instead_of_a_zero_rate(): void
    {
        $campaign = $this->campaign($this->manager, [
            'name' => 'No tracking',
            'open_tracking' => false,
            'click_tracking' => false,
        ]);
        $this->recipient($campaign);

        $this->actingAs($this->manager)->get(route('marketing.reports.index'))
            ->assertOk()
            ->assertViewHas('campaigns', fn ($rows) => $rows->contains(
                fn (MarketingCampaign $row) => $row->is($campaign)
                    && $row->opened_recipient_count === 0
                    && $row->clicked_recipient_count === 0
            ))
            ->assertSee('>Off</td>', false);
    }

    public function test_managers_see_their_own_sends_while_admin_sees_the_mailbox(): void
    {
        $this->campaign($this->manager, ['name' => 'Meera owns this']);
        $this->campaign($this->outsider, ['name' => 'Vikram owns this']);

        $this->actingAs($this->manager)->get(route('marketing.reports.index'))
            ->assertSee('Meera owns this')
            ->assertDontSee('Vikram owns this');

        $this->actingAs($this->admin)->get(route('marketing.reports.index'))
            ->assertSee('Meera owns this')
            ->assertSee('Vikram owns this');

        $this->actingAs($this->outsider)
            ->get(route('marketing.reports.recipients.export', [$this->campaign($this->manager), 'format' => 'csv']))
            ->assertForbidden();
    }

    public function test_type_status_date_and_literal_name_filters_are_applied(): void
    {
        $this->campaign($this->manager, [
            'name' => '100% reactivation',
            'kind' => MarketingCampaign::KIND_ONE_CLICK,
            'status' => MarketingCampaign::STATUS_SENT,
            'created_at' => now()->setDate(2026, 11, 10),
        ]);
        $this->campaign($this->manager, [
            'name' => '1000 reactivation',
            'kind' => MarketingCampaign::KIND_ONE_CLICK,
            'status' => MarketingCampaign::STATUS_SENT,
            'created_at' => now()->setDate(2026, 11, 11),
        ]);
        $this->campaign($this->manager, [
            'name' => 'Wizard draft',
            'kind' => MarketingCampaign::KIND_CAMPAIGN,
            'status' => MarketingCampaign::STATUS_DRAFT,
            'created_at' => now()->setDate(2026, 11, 12),
        ]);

        $this->actingAs($this->manager)->get(route('marketing.reports.index', [
            'q' => '100%',
            'kind' => 'quick',
            'status' => 'sent',
            'from' => '2026-11-01',
            'to' => '2026-11-30',
        ]))
            ->assertOk()
            ->assertSee('100% reactivation')
            ->assertDontSee('1000 reactivation')
            ->assertDontSee('Wizard draft');
    }

    public function test_the_ninety_day_trend_is_scoped_and_fills_days_without_events(): void
    {
        $mine = $this->campaign($this->manager);
        $this->recipient($mine, MarketingCampaignRecipient::STATUS_SENT, [
            'sent_at' => now()->subDays(2),
            'opened_at' => now()->subDay(),
            'clicked_at' => now()->subDay(),
        ]);
        $this->recipient($this->campaign($this->outsider), MarketingCampaignRecipient::STATUS_SENT, [
            'sent_at' => now(),
            'opened_at' => now(),
            'clicked_at' => now(),
        ]);

        $trend = app(MarketingReportService::class)->trend($this->manager);

        $this->assertCount(90, $trend['days']);
        $this->assertSame(['sent' => 1, 'opened' => 1, 'clicked' => 1], $trend['totals']);
        $this->assertSame(now()->subDay()->toDateString(), $trend['days'][88]['date']);
        $this->assertSame(1, $trend['days'][88]['opened']);
        $this->assertSame(1, $trend['days'][88]['clicked']);
        $this->assertSame(0, $trend['days'][0]['sent']);
    }

    public function test_recurring_definitions_are_excluded_but_their_runs_are_reported(): void
    {
        $definition = $this->campaign($this->manager, [
            'name' => 'Weekly definition',
            'recurrence' => MarketingCampaign::RECURRENCE_WEEKLY,
            'status' => MarketingCampaign::STATUS_SCHEDULED,
        ]);
        $run = $this->campaign($this->manager, [
            'name' => 'Weekly actual run',
            'parent_campaign_id' => $definition->id,
        ]);

        $this->actingAs($this->manager)->get(route('marketing.reports.index'))
            ->assertOk()
            ->assertDontSee('Weekly definition')
            ->assertSee('Weekly actual run')
            ->assertViewHas('campaigns', fn ($rows) => $rows->contains(fn (MarketingCampaign $row) => $row->is($run)));
    }

    public function test_pre_queue_skips_survive_counter_refresh_and_stay_separate(): void
    {
        $campaign = $this->campaign($this->manager, [
            'status' => MarketingCampaign::STATUS_SENDING,
            'pre_queue_skipped_count' => 2,
            'skipped_count' => 2,
        ]);
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SKIPPED, [
            'skip_reason' => MarketingCampaignRecipient::SKIP_BOUNCED,
        ]);

        $campaign->refreshCounters();

        $this->assertSame(2, $campaign->fresh()->pre_queue_skipped_count);
        $this->assertSame(3, $campaign->fresh()->skipped_count);
        $this->assertSame(1, app(MarketingReportService::class)->campaigns($this->manager)->firstOrFail()->skipped_recipient_count);
    }

    public function test_campaign_csv_export_is_scoped_and_neutralises_spreadsheet_formulas(): void
    {
        $template = MarketingTemplate::factory()->create(['name' => '@SUM(1)']);
        $this->campaign($this->manager, [
            'name' => '=1+1',
            'marketing_template_id' => $template->id,
        ]);
        $this->campaign($this->outsider, ['name' => 'Not in my export']);

        $response = $this->actingAs($this->admin)
            ->get(route('marketing.reports.export', ['format' => 'csv']))
            ->assertOk()
            ->assertDownload();

        $content = file_get_contents($response->baseResponse->getFile()->getPathname());

        $this->assertStringContainsString("'=1+1", $content);
        $this->assertStringContainsString("'@SUM(1)", $content);
        $this->assertStringContainsString('Not in my export', $content);
    }

    public function test_xlsx_export_opens_as_a_workbook_and_formula_like_text_is_a_string(): void
    {
        $this->campaign($this->manager, ['name' => ' +cmd']);

        $response = $this->actingAs($this->admin)
            ->get(route('marketing.reports.export', ['format' => 'xlsx']))
            ->assertOk()
            ->assertDownload();

        $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();

        $this->assertSame('Campaign ID', $sheet->getCell('A1')->getValue());
        $this->assertSame("' +cmd", $sheet->getCell('B2')->getValue());
        $this->assertSame('s', $sheet->getCell('B2')->getDataType());
    }

    public function test_recipient_export_uses_frozen_rows_current_suppression_and_the_status_filter(): void
    {
        $campaign = $this->campaign($this->manager, ['name' => 'Frozen audience']);
        $sent = $this->recipient($campaign, MarketingCampaignRecipient::STATUS_SENT, [
            'name' => ' +recipient',
            'click_token' => 'SECRET_CLICK_TOKEN',
            'unsubscribe_token' => 'SECRET_UNSUBSCRIBE_TOKEN',
            'merge_payload' => ['secret' => 'SECRET_MERGE_VALUE'],
        ]);
        MarketingSuppression::suppress($sent->email, MarketingSuppression::REASON_UNSUBSCRIBED);
        $this->recipient($campaign, MarketingCampaignRecipient::STATUS_FAILED, ['error_message' => '@SUM(1)']);

        $sent->lead->forceFill(['name' => 'Changed live lead', 'email' => 'changed@example.com'])->save();

        $response = $this->actingAs($this->admin)
            ->get(route('marketing.reports.recipients.export', [
                $campaign,
                'format' => 'csv',
                'status' => MarketingCampaignRecipient::STATUS_SENT,
            ]))
            ->assertOk()
            ->assertDownload();

        $content = file_get_contents($response->baseResponse->getFile()->getPathname());

        $this->assertStringContainsString("' +recipient", $content);
        $this->assertStringContainsString($sent->email, $content);
        $this->assertStringContainsString('unsubscribed', $content);
        $this->assertStringNotContainsString('Changed live lead', $content);
        $this->assertStringNotContainsString('changed@example.com', $content);
        $this->assertStringNotContainsString('@SUM(1)', $content);
        $this->assertStringNotContainsString('SECRET_CLICK_TOKEN', $content);
        $this->assertStringNotContainsString('SECRET_UNSUBSCRIBE_TOKEN', $content);
        $this->assertStringNotContainsString('SECRET_MERGE_VALUE', $content);
    }

    public function test_invalid_report_filters_and_formats_are_refused(): void
    {
        $this->actingAs($this->admin)->get(route('marketing.reports.index', ['status' => 'invented']))
            ->assertSessionHasErrors('status');

        $this->actingAs($this->admin)->get(route('marketing.reports.export', ['format' => 'html']))
            ->assertSessionHasErrors('format');
    }
}
