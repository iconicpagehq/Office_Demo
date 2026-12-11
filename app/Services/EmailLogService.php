<?php

namespace App\Services;

use App\Models\EmailLog;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;

/**
 * Shared plumbing for every outgoing email: the queue name, the local
 * development fallback, and the hand-off to the mail transport.
 *
 * The per-domain services (InvoiceEmailService, PayrollEmailService) decide
 * *what* to send and build the log row; this one only decides *how* it leaves
 * the application, so the two cannot drift apart on retry or transport rules.
 */
class EmailLogService
{
    /**
     * The mailer actually used for a send.
     *
     * Local development defaults to the log driver so a half-configured SMTP
     * host cannot turn a demo into a wall of auth failures. MAIL_FORCE_SMTP=true
     * opts back into real delivery.
     */
    public function mailer(?Mailable $mailable = null): string
    {
        $forceSmtp = filter_var(env('MAIL_FORCE_SMTP', false), FILTER_VALIDATE_BOOL);

        if (app()->environment('local') && ! $forceSmtp) {
            return 'log';
        }

        if ($mailable instanceof \App\Mail\PayslipMail && config('mail.mailers.payroll_smtp')) {
            return 'payroll_smtp';
        }

        if ($mailable instanceof \App\Mail\InvoiceMail && config('mail.mailers.billing_smtp')) {
            return 'billing_smtp';
        }

        if ($mailable instanceof \App\Mail\LeaveApprovedMail && config('mail.mailers.hr_smtp')) {
            return 'hr_smtp';
        }

        // Both marketing mailables sign themselves with marketing_from, so both must authenticate on that mailbox.
        if (
            ($mailable instanceof \App\Mail\MarketingCampaignMail || $mailable instanceof \App\Mail\MarketingTestMail)
            && config('mail.mailers.marketing_smtp')
        ) {
            return 'marketing_smtp';
        }

        if (
            config('mail.mailers.marketing_smtp')
            && config('marketing.lead_event_enabled')
            && in_array($mailable::class, (array) config('marketing.lead_event_mails', []), true)
        ) {
            return 'marketing_smtp';
        }

        return config('mail.default');
    }

    /**
     * @return array{address: string, name: string, reply_to: string|null}
     */
    public function senderFor(Mailable $mailable): array
    {
        if (property_exists($mailable, 'fromOverride') && is_array($mailable->fromOverride) && ! empty($mailable->fromOverride['address'])) {
            return [
                'address' => (string) $mailable->fromOverride['address'],
                'name' => (string) ($mailable->fromOverride['name'] ?? config('mail.from.name')),
                'reply_to' => isset($mailable->fromOverride['reply_to']) ? (string) $mailable->fromOverride['reply_to'] : null,
            ];
        }

        // A From that differs from the authenticated mailbox risks Hostinger rejection and spam filtering.
        if ($this->mailer($mailable) === 'marketing_smtp') {
            $from = (array) config('mail.marketing_from', []);

            return [
                'address' => (string) ($from['address'] ?? config('mail.from.address')),
                'name' => (string) ($from['name'] ?? config('mail.from.name')),
                'reply_to' => isset($from['reply_to']) && $from['reply_to'] !== '' ? (string) $from['reply_to'] : null,
            ];
        }

        return [
            'address' => (string) config('mail.from.address', 'sales@iconicpages.com'),
            'name' => (string) config('mail.from.name', config('app.name', 'Iconic Pages Sales')),
            'reply_to' => null,
        ];
    }

    /** Pass the logged address here so the envelope stays inspectable before delivery. */
    public function deliver(Mailable $mailable, ?string $address = null, ?string $name = null, ?\App\Models\EmailMailbox $mailbox = null): void
    {
        $mailer = $mailbox
            ? Mail::build($mailbox->smtpConfig())
            : Mail::mailer($this->mailer($mailable));

        if ($address !== null && $address !== '') {
            $mailer = $mailer->to($address, $name);
        }

        $mailer->send($mailable);
    }
}
