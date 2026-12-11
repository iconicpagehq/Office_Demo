<?php

namespace App\Services;

use App\Mail\MarketingCampaignMail;
use App\Models\EmailMailbox;
use App\Models\LeadActivity;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * The per-recipient loop. One implementation, called from inside the HTTP
 * request for a 1-lead send and from cron for a 5,000-lead one.
 *
 * If the two paths differed, the bug would only ever show up at volume — which
 * is the one time a mail engine cannot afford to be wrong.
 */
class MarketingDispatcher
{
    public function __construct(
        private readonly MarketingTemplateRenderer $renderer,
        private readonly EmailLogService $transport,
        private readonly MarketingTracking $tracking,
    ) {
    }

    /**
     * @param  list<MarketingCampaignRecipient>  $rows
     * @return array{sent: int, failed: int, skipped: int, retried: int, connection_failures: int}
     */
    public function run(array $rows): array
    {
        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'retried' => 0, 'connection_failures' => 0];

        foreach ($rows as $row) {
            $campaign = $row->campaign;

            if ($campaign === null) {
                $row->markSkipped(MarketingCampaignRecipient::SKIP_INVALID_EMAIL, 'The campaign no longer exists.');
                $result['skipped']++;

                continue;
            }

            // Re-checked at delivery time: an unsubscribe or a bounce can have
            // landed after the recipients were snapshotted minutes ago.
            if (MarketingSuppression::isSuppressed($row->email)) {
                $row->markSkipped(MarketingCampaignRecipient::SKIP_SUPPRESSED);
                $result['skipped']++;

                continue;
            }

            $content = $campaign->contentForSend();

            if (trim($content['html_body'] ?? '') === '') {
                $row->markFailed('The template body is empty.');
                $result['failed']++;

                continue;
            }

            $unsubscribeUrl = $this->unsubscribeUrl($row);

            $rendered = $this->renderer->forRecipient(
                $row,
                (string) ($content['subject'] ?? ''),
                (string) $content['html_body'],
                $unsubscribeUrl,
            );

            $rendered['html'] = $this->tracking->decorate($row, $rendered['html']);

            if ($row->isDirty()) {
                $row->saveQuietly();
            }

            $mailbox = EmailMailbox::connectedForUser($campaign->created_by);
            $fromOverride = $mailbox ? [
                'address' => $mailbox->email,
                'name' => $mailbox->user?->name ?: (string) config('mail.marketing_from.name', config('app.name')),
                'reply_to' => $mailbox->email,
            ] : null;

            $mailable = new MarketingCampaignMail($row, $rendered['subject'], $rendered['html'], $unsubscribeUrl, $fromOverride);

            try {
                $this->transport->deliver($mailable, mailbox: $mailbox);
                $row->markSent();
                $result['sent']++;

                $this->afterDelivery($row, $campaign);
            } catch (Throwable $e) {
                $this->recordFailure($row, $campaign, $e, $result);
            }

            $sleep = (int) config('marketing.sleep_ms', 0);

            if ($sleep > 0) {
                usleep($sleep * 1000);
            }
        }

        return $result;
    }

    /**
     * Write-back that belongs to the lead rather than to the send: the timeline
     * entry a salesperson sees on the same screen they mailed from.
     */
    private function afterDelivery(MarketingCampaignRecipient $row, MarketingCampaign $campaign): void
    {
        // A follow-up send belongs on the timeline too: "I invited this lead on
        // Tuesday" is only useful to the salesperson if the invite itself is
        // visible on the lead, not only on the campaign.
        if (! in_array($campaign->kind, [MarketingCampaign::KIND_ONE_CLICK, MarketingCampaign::KIND_FOLLOWUP], true)) {
            return;
        }

        $name = optional($campaign->template)->name
            ?? (string) ($campaign->template_snapshot['name'] ?? 'Email');

        // lead_activities.user_id is NOT NULL, so an entry is only written when
        // there is somebody to attribute it to.
        $userId = $campaign->created_by ?? $row->lead?->assigned_to ?? $row->lead?->created_by;

        if ($userId !== null) {
            LeadActivity::create([
                'lead_id' => $row->lead_id,
                'user_id' => $userId,
                'activity_type' => 'emailed',
                'description' => "Emailed: {$name}",
                'old_value' => null,
                'new_value' => $name,
            ]);
        }

        $campaign->template?->markUsed();
    }

    private function recordFailure(
        MarketingCampaignRecipient $row,
        MarketingCampaign $campaign,
        Throwable $e,
        array &$result,
    ): void {
        $message = Str::limit($e->getMessage(), 480);

        if ($this->isConnectionFailure($e)) {
            $result['connection_failures']++;
        }

        if ($this->isPermanent($e)) {
            // A hard bounce is not a reason to retry; it is a reason to stop
            // mailing that address on every later send as well.
            $row->markFailed($message, true);
            MarketingSuppression::suppress(
                $row->email,
                MarketingSuppression::REASON_BOUNCED,
                $row->lead_id,
                $campaign->created_by,
                'Hard bounce: '.$message,
            );
            $result['failed']++;

            return;
        }

        $row->markRetry($message, (int) config('marketing.max_attempts', 3));
        $result['retried']++;
    }

    /**
     * 5xx = the remote server refused this address specifically. Retrying it
     * every tick is how a mailbox gets throttled for the same three people.
     */
    private function isPermanent(Throwable $e): bool
    {
        $code = (int) $e->getCode();

        if ($code >= 500 && $code < 600) {
            return true;
        }

        $message = strtolower($e->getMessage());

        if (preg_match('/\b(5\d\d)\b/', $message, $matches) === 1) {
            return true;
        }

        foreach ([
            'user unknown',
            'recipient address rejected',
            'address rejected',
            'does not accept',
            'mailbox unavailable',
            'no such user',
            'spamhaus',
        ] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A transport that could not be reached at all. This is the signal the
     * circuit breaker watches: auth or connection errors repeat themselves.
     */
    private function isConnectionFailure(Throwable $e): bool
    {
        if (! $e instanceof TransportExceptionInterface) {
            return false;
        }

        $message = strtolower($e->getMessage());

        foreach (['smtp error', 'connection', 'timed out', 'timeout', 'could not authenticate', 'authentication', 'ssl', 'socket'] as $needle) {
            if (str_contains($message, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function unsubscribeUrl(MarketingCampaignRecipient $row): string
    {
        $token = $row->unsubscribe_token ?: Str::random(48);

        if ($row->unsubscribe_token !== $token) {
            $row->forceFill(['unsubscribe_token' => $token])->saveQuietly();
        }

        // A plain route with an unguessable random token, not a signed URL: the
        // link has to survive being opened on a phone from a mail client that
        // strips query parameters, and must still work months from now.
        return URL::route('marketing.unsubscribe.show', ['token' => $token]);
    }
}
