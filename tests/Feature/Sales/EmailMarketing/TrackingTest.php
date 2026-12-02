<?php

namespace Tests\Feature\Sales\EmailMarketing;

use App\Models\Lead;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingTemplate;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/** Tracking is proved against rendered messages and public requests, not a faked mailable. */
class TrackingTest extends TestCase
{
    use RefreshDatabase;

    private User $manager;

    private Lead $lead;

    protected function setUp(): void
    {
        parent::setUp();

        User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin']
        );

        $this->seed(RolePermissionSeeder::class);

        $this->manager = User::factory()->withRbacRole('sales_manager')->create(['name' => 'Meera Nair']);
        $this->lead = Lead::factory()->create([
            'name' => 'Asha Rao',
            'email' => 'asha@example.com',
            'company' => 'Rao Textiles',
            'status' => 'new',
            'source' => 'website',
            'created_by' => $this->manager->id,
            'assigned_to' => $this->manager->id,
        ]);

        config([
            'marketing.enabled' => true,
            'marketing.recurring_enabled' => true,
            'marketing.sync_send_max' => 10,
            'marketing.sleep_ms' => 0,
            'marketing.cooldown_hours' => 24,
            'marketing.per_user_daily_cap' => 0,
            'marketing.open_tracking' => true,
            'marketing.click_tracking' => true,
            'mail.mailers.marketing_smtp' => ['transport' => 'array'],
            'mail.marketing_from' => [
                'address' => 'marketing@iconicpages.test',
                'name' => 'Iconic Pages',
                'reply_to' => 'hitesh@iconicpages.test',
            ],
        ]);
    }

    /** @param array<string, mixed> $overrides */
    private function campaign(array $overrides = []): MarketingCampaign
    {
        $template = MarketingTemplate::factory()->create([
            'subject' => 'Hello {{first_name}}',
            'html_body' => '<p>Hi {{name}}.</p><p><a href="https://example.com/pricing?plan=pro&amp;source=campaign#details">Pricing</a></p>',
            'created_by' => $this->manager->id,
        ]);

        $this->actingAs($this->manager)
            ->post(route('marketing.campaigns.store'), array_merge([
                'name' => 'Tracked campaign '.uniqid(),
                'marketing_template_id' => $template->id,
                'filters' => ['status' => 'new'],
                'action' => 'send',
                'open_tracking' => false,
                'click_tracking' => false,
            ], $overrides))
            ->assertSessionHasNoErrors();

        return MarketingCampaign::query()->latest('id')->firstOrFail();
    }

    private function message(): Email
    {
        $messages = Mail::mailer('marketing_smtp')
            ->getSymfonyTransport()
            ->messages()
            ->map(fn ($sent) => $sent->getOriginalMessage())
            ->all();

        $this->assertCount(1, $messages);

        return $messages[0];
    }

    private function recipient(): MarketingCampaignRecipient
    {
        return MarketingCampaignRecipient::query()->sole();
    }

    public function test_tracking_off_leaves_the_template_untouched_and_creates_no_click_token(): void
    {
        $campaign = $this->campaign();
        $html = $this->message()->getHtmlBody();
        $recipient = $this->recipient();

        $this->assertSame(MarketingCampaign::STATUS_SENT, $campaign->status);
        $this->assertStringContainsString('https://example.com/pricing', $html);
        $this->assertStringNotContainsString('/m/o/', $html);
        $this->assertStringNotContainsString('/m/c/', $html);
        $this->assertNull($recipient->click_token);
        $this->assertSame([], $recipient->tracking_links);
    }

    public function test_an_opted_in_message_contains_token_only_urls_and_freezes_its_destinations(): void
    {
        $template = MarketingTemplate::factory()->create([
            'subject' => 'Pricing for {{first_name}}',
            'html_body' => '<p><a href="https://example.com/pricing?plan=pro&amp;source=campaign#details">Pricing</a>'
                .'<a href="mailto:sales@example.com">Email</a><a href="tel:+911234567890">Call</a></p>',
            'created_by' => $this->manager->id,
        ]);

        $this->actingAs($this->manager)->post(route('marketing.campaigns.store'), [
            'name' => 'Tracked links',
            'marketing_template_id' => $template->id,
            'filters' => ['status' => 'new'],
            'action' => 'send',
            'open_tracking' => '1',
            'click_tracking' => '1',
        ])->assertSessionHasNoErrors();

        $recipient = $this->recipient();
        $html = $this->message()->getHtmlBody();
        $openUrl = route('marketing.tracking.open', ['token' => $recipient->click_token]);
        $clickUrl = route('marketing.tracking.click', [
            'token' => $recipient->click_token,
            'linkIndex' => 0,
        ]);

        $this->assertSame(48, strlen((string) $recipient->click_token));
        $this->assertNotSame($recipient->unsubscribe_token, $recipient->click_token);
        $this->assertSame([
            'https://example.com/pricing?plan=pro&source=campaign#details',
        ], $recipient->tracking_links);
        $this->assertStringContainsString('src="'.$openUrl.'"', $html);
        $this->assertStringContainsString('href="'.$clickUrl.'"', $html);
        $this->assertStringContainsString('href="mailto:sales@example.com"', $html);
        $this->assertStringContainsString('href="tel:+911234567890"', $html);

        $this->assertMatchesRegularExpression('~/m/o/[A-Za-z0-9]{48}\.gif$~', $openUrl);
        $this->assertMatchesRegularExpression('~/m/c/[A-Za-z0-9]{48}/0$~', $clickUrl);

        foreach ([$openUrl, $clickUrl] as $url) {
            $parts = parse_url($url);
            $this->assertArrayNotHasKey('query', $parts);
            $this->assertArrayNotHasKey('fragment', $parts);
            $this->assertStringNotContainsString($this->lead->email, $url);
            $this->assertStringNotContainsString('example.com/pricing', $url);
            $this->assertStringNotContainsString('plan=pro', $url);
        }
    }

    public function test_a_guest_pixel_records_only_the_first_open_and_never_writes_campaign_counters(): void
    {
        $campaign = $this->campaign(['open_tracking' => true]);
        $recipient = $this->recipient();
        $url = route('marketing.tracking.open', ['token' => $recipient->click_token]);

        $this->app['auth']->forgetGuards();

        $response = $this->get($url)->assertOk();
        $this->assertSame('image/gif', $response->headers->get('Content-Type'));
        $cacheControl = (string) $response->headers->get('Cache-Control');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);
        $this->assertSame('no-cache', $response->headers->get('Pragma'));
        $this->assertSame('0', $response->headers->get('Expires'));
        $this->assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
        $this->assertStringStartsWith('GIF89a', $response->getContent());

        $firstOpen = $recipient->fresh()->opened_at?->toDateTimeString();
        $this->assertNotNull($firstOpen);
        $this->travel(5)->minutes();
        $this->get($url)->assertOk();

        $recipient->refresh();
        $this->assertSame($firstOpen, $recipient->opened_at?->toDateTimeString());
        $this->assertNull($recipient->clicked_at);
        $this->assertSame(0, (int) $campaign->fresh()->opened_count);
        $this->assertSame(0, (int) $campaign->fresh()->clicked_count);

        $this->actingAs($this->manager)
            ->getJson(route('marketing.campaigns.progress', $campaign))
            ->assertOk()
            ->assertJsonPath('opened_count', 1)
            ->assertJsonPath('clicked_count', 0);
    }

    public function test_bad_tokens_unsubscribe_tokens_unsent_rows_and_bad_indexes_are_not_trackable(): void
    {
        $this->campaign(['open_tracking' => true, 'click_tracking' => true]);
        $recipient = $this->recipient();
        $unknown = Str::random(48);

        $this->get(route('marketing.tracking.open', ['token' => $unknown]))->assertNotFound();
        $this->get(route('marketing.tracking.click', ['token' => $unknown, 'linkIndex' => 0]))->assertNotFound();
        $this->get(route('marketing.tracking.open', ['token' => 'short']))->assertNotFound();
        $this->get(route('marketing.tracking.open', ['token' => $recipient->unsubscribe_token]))->assertNotFound();
        $this->get(route('marketing.tracking.click', [
            'token' => $recipient->click_token,
            'linkIndex' => 99,
        ]))->assertNotFound();

        foreach (['pending', 'sending', 'failed', 'skipped', 'cancelled'] as $status) {
            $recipient->forceFill(['status' => $status, 'sent_at' => now()])->save();

            $this->get(route('marketing.tracking.open', ['token' => $recipient->click_token]))->assertNotFound();
            $this->get(route('marketing.tracking.click', [
                'token' => $recipient->click_token,
                'linkIndex' => 0,
            ]))->assertNotFound();
        }

        $recipient->forceFill(['status' => 'sent', 'sent_at' => null])->save();
        $this->get(route('marketing.tracking.open', ['token' => $recipient->click_token]))->assertNotFound();
        $this->get(route('marketing.tracking.click', [
            'token' => $recipient->click_token,
            'linkIndex' => 0,
        ]))->assertNotFound();
        $this->assertNull($recipient->fresh()->opened_at);
        $this->assertNull($recipient->fresh()->clicked_at);
    }

    public function test_a_click_redirects_to_the_frozen_url_and_records_only_the_first_click(): void
    {
        $campaign = $this->campaign(['click_tracking' => true]);
        $recipient = $this->recipient();
        $destination = 'https://example.com/pricing?plan=pro&source=campaign#details';
        $url = route('marketing.tracking.click', [
            'token' => $recipient->click_token,
            'linkIndex' => 0,
        ]);

        $this->app['auth']->forgetGuards();
        $this->get($url)->assertRedirect($destination);

        $firstClick = $recipient->fresh()->clicked_at?->toDateTimeString();
        $this->assertNotNull($firstClick);
        $this->travel(5)->minutes();
        $this->get($url)->assertRedirect($destination);

        $recipient->refresh();
        $this->assertSame($firstClick, $recipient->clicked_at?->toDateTimeString());
        $this->assertNull($recipient->opened_at);
        $this->assertSame(0, (int) $campaign->fresh()->clicked_count);

        $this->actingAs($this->manager)
            ->getJson(route('marketing.campaigns.progress', $campaign))
            ->assertOk()
            ->assertJsonPath('clicked_count', 1)
            ->assertJsonPath('opened_count', 0);
    }

    public function test_a_tampered_destination_is_revalidated_and_fails_closed(): void
    {
        $this->campaign(['click_tracking' => true]);
        $recipient = $this->recipient();
        $url = route('marketing.tracking.click', [
            'token' => $recipient->click_token,
            'linkIndex' => 0,
        ]);

        foreach ([
            'javascript:alert(1)',
            'data:text/html,hello',
            '//evil.example/path',
            'https://user:pass@example.com/path',
            'https://example.com:99999/path',
            'https://example.com/a path',
            'https://example.com\\@evil.example/',
        ] as $unsafe) {
            $recipient->forceFill(['tracking_links' => [$unsafe]])->save();
            $this->get($url)->assertNotFound();
        }

        $this->assertNull($recipient->fresh()->clicked_at);
    }

    public function test_global_switches_stop_new_events_without_breaking_delivered_redirects(): void
    {
        $this->campaign(['open_tracking' => true, 'click_tracking' => true]);
        $recipient = $this->recipient();
        $openUrl = route('marketing.tracking.open', ['token' => $recipient->click_token]);
        $clickUrl = route('marketing.tracking.click', [
            'token' => $recipient->click_token,
            'linkIndex' => 0,
        ]);

        config(['marketing.open_tracking' => false, 'marketing.click_tracking' => false]);

        $this->get($openUrl)->assertOk();
        $this->get($clickUrl)->assertRedirect('https://example.com/pricing?plan=pro&source=campaign#details');
        $this->assertNull($recipient->fresh()->opened_at);
        $this->assertNull($recipient->fresh()->clicked_at);

        config(['marketing.open_tracking' => true, 'marketing.click_tracking' => true]);
        $this->get($openUrl)->assertOk();
        $this->get($clickUrl)->assertRedirect('https://example.com/pricing?plan=pro&source=campaign#details');
        $this->assertNotNull($recipient->fresh()->opened_at);
        $this->assertNotNull($recipient->fresh()->clicked_at);
    }

    public function test_wizard_create_update_and_preview_share_the_effective_tracking_settings(): void
    {
        $campaign = $this->campaign([
            'action' => 'draft',
            'open_tracking' => true,
            'click_tracking' => true,
        ]);

        $this->assertTrue($campaign->open_tracking);
        $this->assertTrue($campaign->click_tracking);

        $preview = $this->actingAs($this->manager)->postJson(route('marketing.campaigns.preview'), [
            'marketing_template_id' => $campaign->marketing_template_id,
            'filters' => ['status' => 'new'],
            'open_tracking' => true,
            'click_tracking' => true,
        ])->assertOk()->json();

        $this->assertStringContainsString('/m/o/', $preview['html']);
        $this->assertStringContainsString('/m/c/', $preview['html']);
        $this->assertSame(0, $campaign->recipients()->count());
        $this->assertSame(0, MarketingCampaignRecipient::query()->whereNotNull('click_token')->count());

        $this->actingAs($this->manager)->put(route('marketing.campaigns.update', $campaign), [
            'name' => $campaign->name,
            'marketing_template_id' => $campaign->marketing_template_id,
            'filters' => ['status' => 'new'],
            'action' => 'draft',
            'open_tracking' => false,
            'click_tracking' => false,
        ])->assertSessionHasNoErrors();

        $campaign->refresh();
        $this->assertFalse($campaign->open_tracking);
        $this->assertFalse($campaign->click_tracking);

        config(['marketing.open_tracking' => false, 'marketing.click_tracking' => false]);
        $this->campaign([
            'action' => 'draft',
            'open_tracking' => true,
            'click_tracking' => true,
        ]);

        $disabled = MarketingCampaign::query()->latest('id')->firstOrFail();
        $this->assertFalse($disabled->open_tracking);
        $this->assertFalse($disabled->click_tracking);

        $preview = $this->postJson(route('marketing.campaigns.preview'), [
            'marketing_template_id' => $disabled->marketing_template_id,
            'filters' => ['status' => 'new'],
            'open_tracking' => true,
            'click_tracking' => true,
        ])->assertOk()->json();

        $this->assertStringNotContainsString('/m/o/', $preview['html']);
        $this->assertStringNotContainsString('/m/c/', $preview['html']);
    }

    public function test_recurring_runs_inherit_both_tracking_choices(): void
    {
        $definition = $this->campaign([
            'action' => 'repeat',
            'recurrence' => 'weekly',
            'recurrence_time' => '09:00',
            'open_tracking' => true,
            'click_tracking' => true,
        ]);

        $this->travel(8)->days();
        $this->artisan('marketing:run-recurring')->assertExitCode(0);

        $run = MarketingCampaign::query()->where('parent_campaign_id', $definition->id)->sole();
        $this->assertTrue($run->open_tracking);
        $this->assertTrue($run->click_tracking);
        $this->assertSame(0, $definition->recipients()->count());
    }
}
