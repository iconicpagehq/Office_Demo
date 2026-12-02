<?php

namespace Tests\Feature\Sales\EmailMarketing;

use App\Models\Lead;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingTemplate;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;
use Tests\TestCase;

/** Mail::fake() never renders an envelope or a view; read the message from a real array transport. */
class MarketingMailTransportTest extends TestCase
{
    use RefreshDatabase;

    private User $rep;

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

        config([
            'marketing.enabled' => true,
            'marketing.sync_send_max' => 10,
            'marketing.sleep_ms' => 0,
            'marketing.cooldown_hours' => 24,
            'marketing.per_user_daily_cap' => 0,
            // Keep the real mailer name and replace only the network transport.
            'mail.mailers.marketing_smtp' => ['transport' => 'array'],
            'mail.marketing_from' => [
                'address' => 'marketing@iconicpages.test',
                'name' => 'Iconic Pages',
                'reply_to' => 'hitesh@iconicpages.test',
            ],
        ]);
    }

    /**
     * @return list<Email>
     */
    private function messages(): array
    {
        return Mail::mailer('marketing_smtp')
            ->getSymfonyTransport()
            ->messages()
            ->map(fn ($sent) => $sent->getOriginalMessage())
            ->all();
    }

    private function lead(): Lead
    {
        return Lead::factory()->create([
            'name' => 'Asha Rao',
            'email' => 'asha@example.com',
            'company' => 'Rao Textiles',
            'created_by' => $this->rep->id,
            'assigned_to' => $this->rep->id,
        ]);
    }

    public function test_a_one_click_send_leaves_a_message_the_lead_can_actually_receive(): void
    {
        $template = MarketingTemplate::factory()->create([
            'subject' => 'Hello {{first_name}}',
            'html_body' => '<p>Hi {{name}}, about {{company}}.</p>',
            'created_by' => $this->rep->id,
        ]);

        $lead = $this->lead();

        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'lead_ids' => [$lead->id],
                'marketing_template_id' => $template->id,
            ])
            ->assertSessionHasNoErrors();

        $messages = $this->messages();
        $this->assertCount(1, $messages, 'One lead, one message — a mailable that never reaches the transport is not a send.');

        $message = $messages[0];

        $recipients = $message->getTo();
        $this->assertCount(1, $recipients, 'The snapshot address must become a real To header.');
        $this->assertSame('asha@example.com', $recipients[0]->getAddress());
        $this->assertSame('Asha Rao', $recipients[0]->getName());
        $this->assertSame('Hello Asha', $message->getHeaders()->get('Subject')->getBodyAsString());
        $this->assertStringContainsString('about Rao Textiles.', $message->getHtmlBody());

        // The login and the From header must describe the same mailbox.
        $this->assertSame('marketing@iconicpages.test', $message->getFrom()[0]->getAddress());

        $token = MarketingCampaignRecipient::where('email', 'asha@example.com')->value('unsubscribe_token');
        $this->assertNotNull($token, 'The recipient row must carry the token the link points at.');

        $unsubscribe = $message->getHeaders()->get('List-Unsubscribe');
        $unsubscribePost = $message->getHeaders()->get('List-Unsubscribe-Post');
        $this->assertNotNull($unsubscribe);
        $this->assertNotNull($unsubscribePost);
        $this->assertStringContainsString($token, $unsubscribe->getBodyAsString());
        $this->assertSame('List-Unsubscribe=One-Click', $unsubscribePost->getBodyAsString());
    }

    public function test_a_test_send_uses_the_typed_address_and_no_unsubscribe_header(): void
    {
        $template = MarketingTemplate::factory()->create([
            'subject' => 'Hello {{first_name}}',
            'html_body' => '<p>Hi {{name}}.</p>',
            'created_by' => $this->rep->id,
        ]);

        $lead = $this->lead();

        $this->actingAs($this->rep)
            ->post(route('leads.email.test'), [
                'marketing_template_id' => $template->id,
                'lead_id' => $lead->id,
                'address' => 'review@iconicpages.test',
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $messages = $this->messages();
        $this->assertCount(1, $messages);

        $message = $messages[0];

        $recipients = $message->getTo();
        $this->assertCount(1, $recipients);
        $this->assertSame('review@iconicpages.test', $recipients[0]->getAddress());
        $this->assertSame('[TEST] Hello Asha', $message->getHeaders()->get('Subject')->getBodyAsString());
        $this->assertStringContainsString('Hi Asha Rao.', $message->getHtmlBody());

        // A template test must not enrol the tester in the suppression list.
        $this->assertNull($message->getHeaders()->get('List-Unsubscribe'));
    }

    public function test_a_meeting_invite_reaches_the_lead_with_the_link_in_the_body(): void
    {
        $lead = $this->lead();

        $this->actingAs($this->rep)
            ->post(route('leads.followups.store', $lead), [
                'followup_date' => now()->addDays(2)->format('Y-m-d\TH:i'),
                'followup_type' => 'meeting',
                'meeting_platform' => 'jitsi',
                'agenda' => 'Initial Demo',
                'send_email_to_lead' => '1',
                'description' => 'Demo scheduled with client',
            ])
            ->assertSessionHasNoErrors();

        $messages = $this->messages();
        $this->assertCount(1, $messages);

        $message = $messages[0];

        $recipients = $message->getTo();
        $this->assertCount(1, $recipients);
        $this->assertSame('asha@example.com', $recipients[0]->getAddress());
        $this->assertStringContainsString('meet.jit.si', $message->getHtmlBody());
        $this->assertSame('marketing@iconicpages.test', $message->getFrom()[0]->getAddress());

        // The lead replies to the person they met, and that person is not the mailbox.
        $replyTo = $message->getReplyTo();
        $this->assertCount(1, $replyTo);
        $this->assertSame($this->rep->email, $replyTo[0]->getAddress());
    }
}
