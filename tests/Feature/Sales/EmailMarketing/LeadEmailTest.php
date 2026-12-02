<?php

namespace Tests\Feature\Sales\EmailMarketing;

use App\Mail\MarketingCampaignMail;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use App\Models\MarketingTemplate;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * The one-click promise: tick leads on the leads screen, pick a template, send.
 *
 * These tests assert what actually left the app (per-recipient mail, to the right
 * addresses, with the lead's own merge values) rather than that a job was pushed.
 */
class LeadEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $rep;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();

        User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin']
        );

        $this->seed(RolePermissionSeeder::class);

        $this->rep = User::factory()->create();
        $this->rep->assignRbacRole('sales');

        $this->other = User::factory()->create();
        $this->other->assignRbacRole('sales');

        config([
            'marketing.enabled' => true,
            // A two-lead selection must go out inside the request, or these
            // assertions would describe a queue that has not run yet.
            'marketing.sync_send_max' => 10,
            'marketing.sleep_ms' => 0,
            'marketing.cooldown_hours' => 24,
            'marketing.per_user_daily_cap' => 0,
        ]);
    }

    private function lead(?User $owner = null, ?string $email = null): Lead
    {
        $owner ??= $this->rep;

        return Lead::factory()->create([
            'name' => 'Asha Rao',
            'email' => $email ?? 'asha@example.com',
            'company' => 'Rao Textiles',
            'created_by' => $owner->id,
            'assigned_to' => $owner->id,
        ]);
    }

    public function test_one_click_send_mail_to_two_selected_leads_with_their_own_merge_values(): void
    {
        Mail::fake();

        $template = MarketingTemplate::factory()->create([
            'subject' => 'Hello {{first_name}}',
            'html_body' => '<p>Hi {{name}}, about {{company}}.</p>',
            'created_by' => $this->rep->id,
        ]);

        $leadA = $this->lead(email: 'asha@example.com');
        $leadB = $this->lead(email: 'vikram@example.com');
        $leadB->update(['name' => 'Vikram Shah', 'company' => 'Shah Logistics']);

        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'lead_ids' => [$leadA->id, $leadB->id],
                'marketing_template_id' => $template->id,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        Mail::assertSent(MarketingCampaignMail::class, 2);
        Mail::assertSent(function (MarketingCampaignMail $mail) {
            return $mail->recipient->email === 'asha@example.com'
                && str_contains($mail->renderedHtml, 'Rao Textiles')
                && $mail->renderedSubject === 'Hello Asha';
        });

        $this->assertSame(2, MarketingCampaignRecipient::query()->where('status', 'sent')->count());

        $campaign = MarketingCampaign::query()->latest('id')->firstOrFail();
        $this->assertSame(MarketingCampaign::STATUS_SENT, $campaign->status);
        $this->assertSame(2, (int) $campaign->sent_count);

        // The timeline entry is what tells the next caller this lead was emailed.
        $this->assertSame(2, LeadActivity::query()->where('activity_type', 'emailed')->count());
    }

    public function test_a_suppressed_address_is_skipped_and_reported_not_mailed(): void
    {
        Mail::fake();

        $template = MarketingTemplate::factory()->create();
        $good = $this->lead(email: 'fine@example.com');
        $blocked = $this->lead(email: 'gone@example.com');

        MarketingSuppression::suppress('gone@example.com');

        $response = $this->actingAs($this->rep)->post(route('leads.email.send'), [
            'lead_ids' => [$good->id, $blocked->id],
            'marketing_template_id' => $template->id,
        ]);

        $response->assertSessionHasNoErrors();

        Mail::assertSent(MarketingCampaignMail::class, 1);
        $this->assertSame(1, MarketingCampaignRecipient::query()->where('status', 'sent')->count());

        // The campaign row exists to explain the gap, not to hide it.
        $campaign = MarketingCampaign::query()->latest('id')->firstOrFail();
        $this->assertSame(1, (int) $campaign->recipient_count);
    }

    public function test_the_same_template_is_not_sent_twice_inside_the_cooldown_window(): void
    {
        Mail::fake();

        $template = MarketingTemplate::factory()->create();
        $lead = $this->lead();

        $this->actingAs($this->rep)->post(route('leads.email.send'), [
            'lead_ids' => [$lead->id],
            'marketing_template_id' => $template->id,
        ])->assertSessionHas('success');

        Mail::assertSent(MarketingCampaignMail::class, 1);

        $second = $this->actingAs($this->rep)->post(route('leads.email.send'), [
            'lead_ids' => [$lead->id],
            'marketing_template_id' => $template->id,
        ]);

        $second->assertSessionHas('error');
        Mail::assertSent(MarketingCampaignMail::class, 1);

        // Overriding it is allowed, but only when the sender asks for it.
        $this->actingAs($this->rep)->post(route('leads.email.send'), [
            'lead_ids' => [$lead->id],
            'marketing_template_id' => $template->id,
            'ignore_cooldown' => '1',
        ])->assertSessionHas('success');

        Mail::assertSent(MarketingCampaignMail::class, 2);
    }

    public function test_a_lead_outside_the_sellers_data_scope_cannot_be_mailed_through_this_route(): void
    {
        Mail::fake();

        $template = MarketingTemplate::factory()->create();
        $foreign = $this->lead($this->other, 'not-mine@example.com');

        $this->actingAs($this->rep)->post(route('leads.email.send'), [
            'lead_ids' => [$foreign->id],
            'marketing_template_id' => $template->id,
        ])->assertSessionHas('error');

        Mail::assertNothingSent();
        $this->assertSame(0, MarketingCampaignRecipient::query()->count());
    }

    public function test_a_lead_without_a_usable_email_is_filtered_out(): void
    {
        Mail::fake();

        $template = MarketingTemplate::factory()->create();
        $broken = $this->lead(email: 'not-an-email');

        $this->actingAs($this->rep)->post(route('leads.email.send'), [
            'lead_ids' => [$broken->id],
            'marketing_template_id' => $template->id,
        ])->assertSessionHas('error');

        Mail::assertNothingSent();
    }

    public function test_preview_shows_the_rendered_mail_and_an_honest_count_before_sending(): void
    {
        Mail::fake();

        $template = MarketingTemplate::factory()->create([
            'subject' => 'Hi {{first_name}}',
            'html_body' => '<p>{{name}} from {{company}}</p>',
        ]);

        $mine = $this->lead(email: 'mine@example.com');
        $foreign = $this->lead($this->other, 'foreign@example.com');
        $blocked = $this->lead(email: 'blocked@example.com');
        MarketingSuppression::suppress('blocked@example.com');

        $response = $this->actingAs($this->rep)->postJson(route('leads.email.preview'), [
            'lead_ids' => [$mine->id, $foreign->id, $blocked->id],
            'marketing_template_id' => $template->id,
        ]);

        // The foreign lead never enters the count: the preview reads the same
        // data scope as the send, so "of 2" means two leads this rep may mail.
        $response->assertOk()
            ->assertJsonPath('subject', 'Hi Asha')
            ->assertJsonPath('sendable', 1)
            ->assertJsonPath('total', 2);

        $this->assertStringContainsString('Asha Rao from Rao Textiles', $response->json('html'));
        $this->assertSame(
            [MarketingCampaignRecipient::SKIP_SUPPRESSED],
            array_column($response->json('skipped'), 'reason'),
        );

        // Nothing may be written by a preview.
        $this->assertSame(0, MarketingCampaignRecipient::query()->count());
        Mail::assertNothingSent();
    }

    public function test_a_template_written_as_blade_code_is_mailed_as_text(): void
    {
        Mail::fake();

        // A result nobody would ever type into a template: if Blade were ever
        // asked to compile this body, 121932631112635269 would appear in the
        // mail. Nothing else in the message contains that digit run.
        $template = MarketingTemplate::factory()->create([
            'subject' => '{{ 123456789 * 987654321 }}',
            'html_body' => "<p>@php echo 'x'; @endphp</p><p>{{ config('app.name') }}</p>",
        ]);

        $lead = $this->lead();

        $this->actingAs($this->rep)->post(route('leads.email.send'), [
            'lead_ids' => [$lead->id],
            'marketing_template_id' => $template->id,
        ]);

        Mail::assertSent(function (MarketingCampaignMail $mail) {
            return $mail->renderedSubject === '{{ 123456789 * 987654321 }}'
                && ! str_contains($mail->renderedHtml, '121932631112635269')
                && str_contains($mail->renderedHtml, "@php echo 'x'; @endphp")
                && str_contains($mail->renderedHtml, "{{ config('app.name') }}");
        });
    }

    public function test_the_unsubscribe_link_in_a_sent_mail_stops_the_next_send_to_that_address(): void
    {
        Mail::fake();

        $template = MarketingTemplate::factory()->create();
        $other = MarketingTemplate::factory()->create(['name' => 'Another body']);
        $lead = $this->lead();

        $this->actingAs($this->rep)->post(route('leads.email.send'), [
            'lead_ids' => [$lead->id],
            'marketing_template_id' => $template->id,
        ]);

        $recipient = MarketingCampaignRecipient::query()->firstOrFail();

        // The link must be reachable straight from the mail, with no session and
        // no CSRF token — that is what an RFC 8058 one-click post looks like.
        $link = null;
        Mail::assertSent(function (MarketingCampaignMail $mail) use (&$link, $recipient) {
            $link = $mail->unsubscribeUrl;

            return str_contains($link, $recipient->unsubscribe_token);
        });

        $this->assertNotNull($link);

        $this->post($link)->assertOk();

        $this->assertDatabaseHas('marketing_suppressions', [
            'email' => 'asha@example.com',
            'reason' => MarketingSuppression::REASON_UNSUBSCRIBED,
        ]);

        // A different template: the cooldown guard would not have caught this one.
        $this->actingAs($this->rep)->post(route('leads.email.send'), [
            'lead_ids' => [$lead->id],
            'marketing_template_id' => $other->id,
        ])->assertSessionHas('error');

        Mail::assertSent(MarketingCampaignMail::class, 1);
    }
}
