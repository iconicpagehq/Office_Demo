<?php

namespace App\Console\Commands;

use App\Models\WaCampaign;
use App\Models\WaConnectionLog;
use App\Models\WaSession;
use App\Services\WaCampaignService;
use App\Services\WhatsappGatewayException;
use App\Services\WhatsappGatewayService;
use Illuminate\Console\Command;

/**
 * The clock behind WhatsApp campaigns.
 *
 * One tick does three things in this order: fold the message log back into the
 * report, hand out the next bounded batch, and close a campaign that has run out
 * of rows. Doing them in that order matters — reconciling first is what stops a
 * campaign whose sends all failed from being refilled with the same rows and
 * burning through the daily cap on a message that never leaves.
 *
 * It no-ops when the gateway is offline. A campaign that kept queueing while the
 * number was down would mark every recipient `failed`, and the manager would
 * resume it tomorrow against a list that has already been written off.
 */
class SendWhatsappCampaigns extends Command
{
    protected $signature = 'wa:campaigns:tick
                            {--campaign= : Only advance this campaign id}
                            {--dry-run : Report what would be sent, queue nothing}';

    protected $description = 'Advance the WhatsApp campaigns that are due';

    /** Campaigns one tick may touch, so a stuck list cannot hold the minute hostage. */
    private const CAMPAIGNS_PER_TICK = 5;

    public function handle(WaCampaignService $service, WhatsappGatewayService $gateway): int
    {
        if (! config('whatsapp.enabled')) {
            $this->warn('wa:campaigns:tick skipped — WA_ENABLED is false.');

            return self::SUCCESS;
        }

        $due = WaCampaign::query()
            ->dispatchable()
            ->when($this->option('campaign'), fn ($q) => $q->where('id', (int) $this->option('campaign')))
            ->orderBy('id')
            ->limit(self::CAMPAIGNS_PER_TICK)
            ->get();

        if ($due->isEmpty()) {
            $this->line('No WhatsApp campaign is due.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            foreach ($due as $campaign) {
                $this->line(sprintf(
                    '#%d %s — %s, %d pending of %d, %d left in today\'s budget',
                    $campaign->id,
                    $campaign->name,
                    $campaign->status,
                    $campaign->recipients()->pending()->count(),
                    $campaign->recipient_count,
                    max(0, $service->budgetLeft($campaign)),
                ));
            }

            return self::SUCCESS;
        }

        foreach ($due as $campaign) {
            $sessionKey = WaSession::resolveSessionKeyForUser($campaign->created_by);

            if (! $this->lineIsUsable($gateway, $sessionKey)) {
                $this->warn("Campaign #{$campaign->id}: WhatsApp ({$sessionKey}) is not connected — waiting for the next tick.");

                continue;
            }

            $service->reconcile($campaign);

            if ($campaign->refresh()->status !== WaCampaign::STATUS_RUNNING && $campaign->recipients()->pending()->doesntExist()) {
                continue;
            }

            $handled = $service->dispatchBatch($campaign);

            if ($handled > 0) {
                $this->line("Campaign #{$campaign->id}: {$handled} recipient(s) processed.");
            }
        }

        return self::SUCCESS;
    }

    /**
     * The gateway, not the mirrored row, decides whether a send can go out — the
     * row only remembers the last state the gateway reported, and a process that
     * died mid-session leaves it saying "connected".
     */
    private function lineIsUsable(WhatsappGatewayService $gateway, string $sessionKey = 'default'): bool
    {
        try {
            $status = $gateway->status($sessionKey);
        } catch (WhatsappGatewayException) {
            return false;
        }

        if (! ($status['gateway_online'] ?? false)) {
            return $this->mirrorIsConnected($sessionKey);
        }

        $state = (string) ($status['state'] ?? '');

        if ($state !== WaSession::STATE_CONNECTED) {
            WaConnectionLog::record(
                $state === '' ? 'disconnected' : $state,
                WaConnectionLog::SOURCE_ERROR,
                "Campaign tick skipped: WhatsApp ({$sessionKey}) is not connected.",
            );

            return false;
        }

        return true;
    }

    private function mirrorIsConnected(string $sessionKey = 'default'): bool
    {
        return WaSession::forKey($sessionKey)->isConnected();
    }
}
