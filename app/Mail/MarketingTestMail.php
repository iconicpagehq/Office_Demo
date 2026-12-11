<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Same renderer and mailbox as a campaign, without enrolling the tester in suppression. */
class MarketingTestMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public string $toAddress,
        public string $renderedSubject,
        public string $renderedHtml,
        public ?array $fromOverride = null,
    ) {
    }

    public function envelope(): Envelope
    {
        $from = $this->fromOverride ?: (array) config('mail.marketing_from');

        return new Envelope(
            from: new Address($from['address'], $from['name']),
            to: [new Address($this->toAddress)],
            replyTo: ! empty($from['reply_to']) ? [new Address($from['reply_to'])] : [],
            subject: '[TEST] '.$this->renderedSubject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.marketing.campaign',
            with: [
                'html' => $this->renderedHtml,
                'subject' => $this->renderedSubject,
                'recipient' => null,
                'unsubscribeUrl' => '',
            ],
        );
    }
}
