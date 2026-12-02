<?php

namespace App\Http\Controllers;

use App\Models\LeadActivity;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use App\Services\AutomationService;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Opt-out, reached only through the per-recipient token in the mail footer.
 *
 * There is no authentication here on purpose: a lead opens this from their
 * phone, in a mail client that may strip query parameters, months after the
 * send. The token is the credential, which is why it is a random 48-character
 * string stored on the recipient row rather than a signed URL that expires.
 */
class MarketingUnsubscribeController extends Controller
{
    /**
     * The confirmation page. Showing it — rather than suppressing on GET — is
     * what stops a link scanner in a mail client from unsubscribing the lead.
     */
    public function show(Request $request, string $token): View
    {
        $recipient = $this->recipient($token);

        return view('marketing.unsubscribe.show', [
            'recipient' => $recipient,
            'already' => MarketingSuppression::isSuppressed($recipient->email),
            'ttlDays' => (int) config('marketing.unsubscribe_ttl_days', 365),
            'expired' => $this->isExpired($recipient),
        ]);
    }

    /**
     * Confirmed opt-out, posted by the button or by an RFC 8058 client acting on
     * the List-Unsubscribe-Post header. Idempotent: the second click changes
     * nothing and still reports success, because the lead has no way to know
     * whether the first request landed.
     */
    public function store(Request $request, string $token, AutomationService $automations)
    {
        $recipient = $this->recipient($token);

        if ($this->isExpired($recipient)) {
            return $request->expectsJson()
                ? response()->json(['message' => 'That link is no longer valid.'], 410)
                : view('marketing.unsubscribe.expired');
        }

        $row = MarketingSuppression::suppress(
            $recipient->email,
            MarketingSuppression::REASON_UNSUBSCRIBED,
            $recipient->lead_id,
            null,
            'Unsubscribed from a campaign email.'
        );

        if ($row->wasRecentlyCreated) {
            $recipient->campaign()?->increment('unsubscribed_count');

            if ($recipient->lead_id && $actorId = $this->activityUser($recipient)) {
                // The email half of the same rule the WhatsApp STOP applies: the
                // contact closed this channel, so a sequence still holding steps
                // on it ends now instead of burning through silent skips.
                $stopped = $recipient->lead === null
                    ? []
                    : $automations->stopRunsAwaiting(
                        $recipient->lead,
                        MarketingSuppression::CHANNEL_EMAIL,
                        'Unsubscribed from marketing emails.',
                    );

                LeadActivity::query()->create([
                    'lead_id' => $recipient->lead_id,
                    // A lead-side opt-out has no acting user, and this column is
                    // NOT NULL, so the send's owner is the closest honest answer.
                    'user_id' => $actorId,
                    'activity_type' => 'unsubscribed',
                    'description' => 'Unsubscribed from marketing emails'.($stopped === []
                        ? ''
                        : ' — stopped '.count($stopped).' automated sequence(s).'),
                    'new_value' => $recipient->email,
                ]);
            }
        }

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unsubscribed.']);
        }

        return view('marketing.unsubscribe.done', [
            'email' => $recipient->email,
            'recipient' => $recipient,
        ]);
    }

    /**
     * Opt back in. Only the same token can do it — the address alone would let
     * anyone re-subscribe a lead who has since complained.
     */
    public function resubscribe(Request $request, string $token)
    {
        $recipient = $this->recipient($token);

        $row = MarketingSuppression::query()
            ->where('channel', MarketingSuppression::CHANNEL_EMAIL)
            ->where('email', MarketingSuppression::normalise($recipient->email))
            ->where('reason', MarketingSuppression::REASON_UNSUBSCRIBED)
            ->first();

        if ($row) {
            $row->delete();
            $recipient->campaign()?->decrement('unsubscribed_count');
        }

        return view('marketing.unsubscribe.resubscribed', [
            'email' => $recipient->email,
            'recipient' => $recipient,
        ]);
    }

    /**
     * The user a timeline entry may be attributed to. Null means "write no
     * entry" rather than "blame whoever happens to have id 1".
     */
    private function activityUser(MarketingCampaignRecipient $recipient): ?int
    {
        $recipient->loadMissing(['campaign', 'lead']);

        return $recipient->campaign?->created_by
            ?? $recipient->lead?->assigned_to
            ?? $recipient->lead?->created_by;
    }

    private function recipient(string $token): MarketingCampaignRecipient
    {
        $token = trim($token);

        abort_if($token === '' || strlen($token) < 16, 404);

        return MarketingCampaignRecipient::query()
            ->where('unsubscribe_token', $token)
            ->firstOrFail();
    }

    private function isExpired(MarketingCampaignRecipient $recipient): bool
    {
        $days = (int) config('marketing.unsubscribe_ttl_days', 365);

        if ($days <= 0) {
            return false;
        }

        return $recipient->sent_at !== null && $recipient->sent_at->lt(now()->subDays($days));
    }
}
