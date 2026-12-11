<?php

namespace App\Mail;

use App\Models\MarketingCampaignRecipient;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;
use Symfony\Component\Mime\Email;

/** Already-rendered HTML: no template text reaches the Blade compiler. */
class MarketingCampaignMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public MarketingCampaignRecipient $recipient,
        public string $renderedSubject,
        public string $renderedHtml,
        public string $unsubscribeUrl,
        public ?array $fromOverride = null,
    ) {
    }

    public function envelope(): Envelope
    {
        $from = $this->fromOverride ?: (array) config('mail.marketing_from');

        return new Envelope(
            from: new \Illuminate\Mail\Mailables\Address($from['address'], $from['name']),
            // The snapshot address passed validation and is the one the delivery log claims.
            to: [new \Illuminate\Mail\Mailables\Address($this->recipient->email, $this->recipient->name)],
            replyTo: ! empty($from['reply_to'])
                ? [new \Illuminate\Mail\Mailables\Address($from['reply_to'])]
                : [],
            subject: $this->renderedSubject,
        );
    }

    public function content(): \Illuminate\Mail\Mailables\Content
    {
        return new \Illuminate\Mail\Mailables\Content(
            view: 'emails.marketing.campaign',
            with: [
                'html' => $this->renderedHtml,
                'subject' => $this->renderedSubject,
                'recipient' => $this->recipient,
                'unsubscribeUrl' => $this->unsubscribeUrl,
            ],
        );
    }

    /** RFC 8058: the Post header is what lets Gmail and Outlook unsubscribe in one click. */
    public function build(): self
    {
        return $this->withSymfonyMessage(function (Email $message) {
            $message->getHeaders()->addTextHeader('List-Unsubscribe', '<'.$this->unsubscribeUrl.'>');
            $message->getHeaders()->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            $message->getHeaders()->addTextHeader('X-ICPG-Campaign', (string) $this->recipient->marketing_campaign_id);
        });
    }
}
