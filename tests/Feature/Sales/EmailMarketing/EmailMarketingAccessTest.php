<?php

namespace Tests\Feature\Sales\EmailMarketing;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The rule under test is the one the user asked for: lead email belongs to
 * admin and the sales team, and to nobody else.
 *
 * Two independent layers enforce it, so both are tested separately. A permission
 * grant alone must not open the door (someone could add the grant later), and the
 * structural sales gate must not lock admin out (Gate::before does not run inside
 * route middleware).
 */
class EmailMarketingAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin']
        );

        $this->seed(RolePermissionSeeder::class);

        config(['marketing.enabled' => true]);
    }

    public function test_a_non_sales_role_cannot_reach_any_lead_email_screen(): void
    {
        $marketing = User::factory()->create();
        $marketing->assignRbacRole('marketing_manager');

        foreach ([
            route('marketing.templates.index', [], false),
            route('leads.email.templates', [], false),
            route('lead_segments.index', [], false),
            route('lead_segments.create', [], false),
        ] as $url) {
            $this->actingAs($marketing)->get($url)->assertForbidden();
        }

        $this->actingAs($marketing)->post(route('leads.email.send', [], false), [
            'lead_ids' => [1],
            'marketing_template_id' => 1,
        ])->assertForbidden();

        // The bulk follow-up endpoints mail the same way, so they are gated the
        // same way — the structural gate runs before the permission check, so
        // even a marketing role that was handed the send permission stops here.
        foreach ([
            route('leads.followups_bulk.store', [], false),
            route('leads.followups_bulk.preview', [], false),
            route('leads.followups_bulk.email_overdue', [], false),
        ] as $url) {
            $this->actingAs($marketing)->post($url, [
                'lead_ids' => [1],
                'marketing_template_id' => 1,
            ])->assertForbidden();
        }
    }

    public function test_a_permission_grant_on_its_own_does_not_open_lead_email(): void
    {
        // The exact scenario the structural gate exists for: the capability is
        // handed out, but the holder is not in the sales team.
        $marketing = User::factory()->create();
        $marketing->assignRbacRole('marketing_manager');
        $marketing->givePermissionTo('email_marketing.view', 'email_marketing.send');

        $this->actingAs($marketing)->get(route('marketing.templates.index', [], false))
            ->assertForbidden();
    }

    public function test_a_salesperson_can_read_templates_but_not_author_one(): void
    {
        $rep = User::factory()->create();
        $rep->assignRbacRole('sales');

        $this->actingAs($rep)->get(route('marketing.templates.index', [], false))->assertOk();

        $this->actingAs($rep)->get(route('marketing.templates.create', [], false))
            ->assertForbidden();

        $this->actingAs($rep)->post(route('marketing.templates.store', [], false), [
            'name' => 'Sneaked in',
            'subject' => 'Hello',
            'html_body' => '<p>Hi</p>',
        ])->assertForbidden();
    }

    public function test_a_sales_manager_can_author_templates(): void
    {
        $manager = User::factory()->create();
        $manager->assignRbacRole('sales_manager');

        $this->actingAs($manager)->post(route('marketing.templates.store', [], false), [
            'name' => 'Meeting reminder',
            'subject' => 'Reminder: {{subject}}',
            'html_body' => '<p>Hi {{first_name}}, we talk at {{followup_time}}.</p>',
            'is_active' => '1',
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('marketing_templates', ['name' => 'Meeting reminder']);
    }

    public function test_admin_passes_the_sales_gate_even_though_it_is_not_their_department(): void
    {
        $admin = User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail();

        $this->actingAs($admin)->get(route('marketing.templates.index', [], false))->assertOk();
        $this->actingAs($admin)->get(route('marketing.suppressions.index', [], false))->assertOk();
    }

    public function test_the_sending_mailbox_is_the_marketing_one_and_not_the_default(): void
    {
        $this->app['config']->set('mail.default', 'smtp');

        $manager = User::factory()->create();
        $manager->assignRbacRole('sales_manager');

        // The decision point is one method on purpose; asserting it here is what
        // stops a later refactor from quietly moving campaign mail onto the
        // account that sends payslips.
        $service = app(\App\Services\EmailLogService::class);

        $mailable = new \App\Mail\MarketingCampaignMail(
            new \App\Models\MarketingCampaignRecipient,
            'Subject',
            '<p>Body</p>',
            'http://localhost/unsubscribe/abc123',
        );

        $this->assertSame('marketing_smtp', $service->mailer($mailable));

        // A template test signs itself with mail.marketing_from as well, so it
        // has to authenticate on the same mailbox: on the default account the
        // From header would contradict the login, which is the exact mismatch
        // the campaign send is kept off the payslip mailbox to avoid.
        $this->assertSame('marketing_smtp', $service->mailer(new \App\Mail\MarketingTestMail('a@b.c', 'S', '<p>x</p>')));
    }
}
