<?php

namespace App\Http\Controllers;

use App\Models\MarketingCampaignRecipient;
use App\Services\MarketingTracking;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * Public, token-only tracking endpoints reached from a recipient's email.
 *
 * Redirects keep working when tracking is switched off later; the switch stops
 * new events without breaking links that have already left the mailbox.
 */
class MarketingTrackingController extends Controller
{
    private const PIXEL = 'R0lGODlhAQABAAD/ACwAAAAAAQABAAACADs=';

    public function __construct(private readonly MarketingTracking $tracking)
    {
    }

    public function open(string $token): Response
    {
        $recipient = $this->recipient($token);

        if ($recipient->campaign?->openTrackingEnabled()) {
            $recipient->markOpened();
        }

        return response(base64_decode(self::PIXEL, true) ?: '', 200, [
            'Content-Type' => 'image/gif',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function click(string $token, int $linkIndex): RedirectResponse
    {
        $recipient = $this->recipient($token);
        $links = (array) ($recipient->tracking_links ?? []);

        abort_unless(array_key_exists($linkIndex, $links) && is_string($links[$linkIndex]), 404);

        $url = $this->tracking->safeWebUrl($links[$linkIndex]);

        abort_if($url === null, 404);

        if ($recipient->campaign?->clickTrackingEnabled()) {
            $recipient->markClicked();
        }

        return redirect()->away($url);
    }

    private function recipient(string $token): MarketingCampaignRecipient
    {
        abort_if($token === '' || strlen($token) < 16, 404);

        $recipient = MarketingCampaignRecipient::query()
            ->with('campaign')
            ->where('click_token', $token)
            ->firstOrFail();

        abort_unless(
            $recipient->status === MarketingCampaignRecipient::STATUS_SENT && $recipient->sent_at !== null,
            404,
        );

        return $recipient;
    }
}
