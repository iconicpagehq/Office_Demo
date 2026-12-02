<?php

namespace Tests\Feature\Sales\EmailMarketing;

use App\Mail\MarketingCampaignMail;
use App\Models\Lead;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use App\Models\MarketingTemplate;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Opt-out has to work from a phone, with no session, and must not fire just
 * because a mail client scanned the links in a message.
 */
class UnsubscribeAndSuppressionTest extends TestCase
{
    use RefreshDatabase;

    private User $rep;

    private User $manager;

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

        $this->manager = User::factory()->create();
        $this->manager->assignRbacRole('sales_manager');

        config([
            'marketing.enabled' => true,
            'marketing.sync_send_max' => 10,
            'marketing.sleep_ms' => 0,
            'marketing.cooldown_hours' => 24,
            'marketing.unsubscribe_ttl_days' => 365,
        ]);

        Mail::fake();
    }

    /** @return array{0: string, 1: \App\Models\MarketingCampaignRecipient} */
    private function sentMail(?User $owner = null): array
    {
        $template = MarketingTemplate::factory()->create();
        $lead = $this->lead($owner);

        $this->actingAs($owner ?? $this->rep)->post(route('leads.email.send'), [
            'lead_ids' => [$lead->id],
            'marketing_template_id' => $template->id,
        ]);

        $recipient = MarketingCampaignRecipient::query()->firstOrFail();

        return [$recipient->unsubscribe_token, $recipient];
    }

    private function lead(?User $owner = null): Lead
    {
        $owner ??= $this->rep;

        return Lead::factory()->create([
            'name' => 'Asha Rao',
            'email' => 'asha@example.com',
            'company' => 'Rao Textiles',
            'created_by' => $owner->id,
            'assigned_to' => $owner->id,
        ]);
    }

    public function test_reading_the_opt_out_page_does_not_suppress_the_address(): void
    {
        [$token] = $this->sentMail();

        $this->get(route('marketing.unsubscribe.show', $token, false))->assertOk();

        $this->assertDatabaseMissing('marketing_suppressions', ['email' => 'asha@example.com']);
        $this->assertFalse(MarketingSuppression::isSuppressed('asha@example.com'));
    }

    public function test_the_opt_out_needs_no_session_and_no_csrf_token(): void
    {
        [$token] = $this->sentMail();

        $excluded = array_map(
            static fn ($middleware) => is_string($middleware) ? $middleware : $middleware->getName(),
            Route::getRoutes()->getByName('marketing.unsubscribe.store')->excludedMiddleware(),
        );

        $this->assertContains(
            \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
            $excluded,
        );

        // A guest with no session of any kind completes the opt-out.
        $this->post(route('marketing.unsubscribe.store', $token, false))->assertOk();

        $this->assertTrue(MarketingSuppression::isSuppressed('asha@example.com'));
    }

    public function test_confirming_once_suppresses_and_the_second_click_changes_nothing(): void
    {
        [$token, $recipient] = $this->sentMail();

        $this->post(route('marketing.unsubscribe.store', $token, false))->assertOk();
        $this->post(route('marketing.unsubscribe.store', $token, false))->assertOk();

        $this->assertSame(1, MarketingSuppression::query()->where('email', 'asha@example.com')->count());

        $recipient->refresh();
        $recipient->campaign->refresh();

        $this->assertSame(1, (int) $recipient->campaign->unsubscribed_count);

        $this->assertDatabaseHas('lead_activities', [
            'lead_id' => $recipient->lead_id,
            'activity_type' => 'unsubscribed',
        ]);

        // The rep who mailed the lead must now be told, on the same screen,
        // that the address is on the do-not-mail list.
        $this->actingAs($this->rep)->post(route('leads.email.send'), [
            'lead_ids' => [$recipient->lead_id],
            'marketing_template_id' => MarketingTemplate::factory()->create()->id,
        ])->assertSessionHas('error');

        Mail::assertSent(MarketingCampaignMail::class, 1);
    }

    public function test_a_link_older_than_the_window_is_refused(): void
    {
        [$token, $recipient] = $this->sentMail();

        $recipient->forceFill(['sent_at' => now()->subDays(400)])->save();

        $this->post(route('marketing.unsubscribe.store', $token, false))
            ->assertSee('no longer works', false);

        $this->postJson(route('marketing.unsubscribe.store', $token, false))->assertStatus(410);

        $this->assertDatabaseMissing('marketing_suppressions', ['email' => 'asha@example.com']);
    }

    public function test_an_unknown_token_is_a_404_rather_than_a_blank_page(): void
    {
        $this->get(route('marketing.unsubscribe.show', 'abcdefghijklmnopqrstuvwxyz', false))->assertNotFound();
        $this->post(route('marketing.unsubscribe.store', 'short', false))->assertNotFound();
    }

    public function test_opting_back_in_releases_an_unsubscribe_but_never_a_bounce(): void
    {
        [$token, $recipient] = $this->sentMail();

        $this->post(route('marketing.unsubscribe.store', $token, false));

        MarketingSuppression::query()->where('email', 'asha@example.com')
            ->update(['reason' => MarketingSuppression::REASON_BOUNCED]);

        $this->get(route('marketing.unsubscribe.resubscribe', $token, false))->assertOk();

        $this->assertTrue(MarketingSuppression::isSuppressed('asha@example.com'));
        $this->assertSame(
            MarketingSuppression::REASON_BOUNCED,
            MarketingSuppression::query()->where('email', 'asha@example.com')->value('reason'),
        );

        // Now as a genuine opt-out, which the same token may undo.
        MarketingSuppression::query()->where('email', 'asha@example.com')
            ->update(['reason' => MarketingSuppression::REASON_UNSUBSCRIBED]);

        $this->get(route('marketing.unsubscribe.resubscribe', $token, false))->assertOk();

        $this->assertFalse(MarketingSuppression::isSuppressed('asha@example.com'));
        $this->assertSame(0, (int) $recipient->campaign->fresh()->unsubscribed_count);
    }

    public function test_the_do_not_mail_list_is_limited_to_those_who_manage_it(): void
    {
        MarketingSuppression::suppress('quiet@example.com', MarketingSuppression::REASON_MANUAL);

        $this->actingAs($this->rep)
            ->get(route('marketing.suppressions.index'))->assertForbidden();

        $this->actingAs($this->manager)
            ->get(route('marketing.suppressions.index'))
            ->assertOk()
            ->assertSee('quiet@example.com');

        $this->actingAs($this->manager)
            ->post(route('marketing.suppressions.store'), [
                'email' => 'Unwanted@Example.com',
                'notes' => 'Asked on the phone not to be mailed.',
            ])->assertSessionHas('success');

        $this->assertDatabaseHas('marketing_suppressions', [
            'email' => 'unwanted@example.com',
            'reason' => MarketingSuppression::REASON_MANUAL,
            'created_by' => $this->manager->id,
        ]);

        $row = MarketingSuppression::query()->where('email', 'unwanted@example.com')->firstOrFail();

        $this->actingAs($this->manager)
            ->delete(route('marketing.suppressions.destroy', $row->id))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('marketing_suppressions', ['id' => $row->id]);
    }

    /**
     * The screen is one list for two channels, and a number is not an address:
     * saying STOP on WhatsApp must not silence this person's invoices, and an
     * unusable digit string must never be written as if it were a real opt-out.
     */
    public function test_a_number_is_blocked_on_its_own_channel_only(): void
    {
        MarketingSuppression::suppress('quiet@example.com', MarketingSuppression::REASON_MANUAL);

        // An address on the list says nothing about a number, before anything
        // in this test has written a phone row.
        $this->assertFalse(MarketingSuppression::isPhoneSuppressed('9876543210'));

        $this->actingAs($this->rep)
            ->post(route('marketing.suppressions.store'), [
                'channel' => 'whatsapp',
                'phone' => '9876543210',
            ])->assertForbidden();

        $this->actingAs($this->manager)
            ->post(route('marketing.suppressions.store'), [
                'channel' => 'whatsapp',
                'phone' => '+91 98765-43210',
                'notes' => 'Replied STOP after the site-visit blast.',
            ])->assertSessionHas('success');

        $this->assertDatabaseHas('marketing_suppressions', [
            'channel' => MarketingSuppression::CHANNEL_WHATSAPP,
            'phone' => '919876543210',
            'reason' => MarketingSuppression::REASON_MANUAL,
            'created_by' => $this->manager->id,
        ]);

        $this->assertTrue(MarketingSuppression::isPhoneSuppressed('9876543210'));
        $this->assertFalse(MarketingSuppression::isSuppressed('quiet@example.com') && MarketingSuppression::isPhoneSuppressed('quiet@example.com'));

        $this->actingAs($this->manager)
            ->get(route('marketing.suppressions.index'))
            ->assertOk()
            ->assertSee('919876543210')
            ->assertSee('quiet@example.com');

        $this->actingAs($this->manager)
            ->get(route('marketing.suppressions.index', ['channel' => 'whatsapp']))
            ->assertOk()
            ->assertSee('919876543210')
            ->assertDontSee('quiet@example.com');

        $row = MarketingSuppression::query()->where('phone', '919876543210')->firstOrFail();

        $this->actingAs($this->manager)
            ->delete(route('marketing.suppressions.destroy', $row->id))
            // The wording has to say what was released: "removed from the
            // suppression list" would read like the person is contactable by
            // mail too, which was never true.
            ->assertSessionHas('success', '919876543210 may receive automated messages again.');

        $this->assertDatabaseMissing('marketing_suppressions', ['id' => $row->id]);
        $this->assertTrue(MarketingSuppression::isSuppressed('quiet@example.com'));
    }

    public function test_an_unusable_number_is_refused_rather_than_stored(): void
    {
        $this->actingAs($this->manager)
            ->post(route('marketing.suppressions.store'), [
                'channel' => 'whatsapp',
                'phone' => '123',
            ])
            ->assertSessionHas('error', 'Enter a reachable number with its country code.');

        $this->assertDatabaseMissing('marketing_suppressions', ['channel' => MarketingSuppression::CHANNEL_WHATSAPP]);

        $this->actingAs($this->manager)
            ->postJson(route('marketing.suppressions.store'), [
                'channel' => 'whatsapp',
                'phone' => '123',
            ])->assertStatus(422)->assertJsonPath('success', false);
    }
}
