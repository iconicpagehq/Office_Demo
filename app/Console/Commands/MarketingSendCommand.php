<?php

namespace App\Console\Commands;

use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\User;
use App\Services\MarketingCampaignService;
use App\Services\MarketingDispatcher;
use Illuminate\Console\Command;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The only thing that moves mail at volume in this app.
 *
 * A queue worker is not an option on shared Hostinger hosting — nothing keeps it
 * alive between web requests — so the recipient table is the work queue and this
 * command is drained by a cron tick every minute. That also means the command
 * must be safe to overlap: rows are claimed under a short locked transaction, so
 * two ticks cannot send the same lead twice.
 */
class MarketingSendCommand extends Command
{
    protected $signature = 'marketing:send
                            {--campaign= : Only drain recipients of this campaign id}
                            {--limit= : Rows this tick (defaults to the configured batch)}
                            {--dry-run : Report what would be claimed, send nothing}';

    protected $description = 'Send the next batch of queued lead emails';

    /** Scheduled campaigns a single tick may start, newest deadline first. */
    private const DUE_PER_TICK = 5;

    public function handle(MarketingDispatcher $dispatcher, MarketingCampaignService $service): int
    {
        if (! config('marketing.enabled')) {
            $this->warn('marketing:send skipped — MARKETING_ENABLED is false.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            $due = MarketingCampaignRecipient::query()->due()->count();
            $this->line(sprintf('Dry run: %d recipient row(s) are due.', $due));

            return self::SUCCESS;
        }

        $this->reclaimStaleRows();

        // A campaign a person scheduled and went home from. This is the only
        // caller scopeDue() has ever had, which is what makes `scheduled_at` on
        // a campaign row a promise rather than a column.
        $this->startDueCampaigns($service);

        $budget = $this->budget();

        if ($budget <= 0) {
            $this->warn(sprintf(
                'Mailbox budget spent — %d sent in the last hour against a ceiling of %d. Cron will pick them up when it rolls over.',
                $this->sentLastHour(),
                (int) config('marketing.max_per_hour')
            ));

            return self::SUCCESS;
        }

        $campaignIds = $this->option('campaign')
            ? [(int) $this->option('campaign')]
            : [];

        $rows = MarketingCampaignRecipient::claim($budget, $campaignIds);

        if ($rows === []) {
            $this->finishCampaigns($campaignIds, $service);
            $this->line('Nothing due.');

            return self::SUCCESS;
        }

        $result = $dispatcher->run($rows);

        $this->table(['sent', 'failed', 'skipped', 'retried', 'connection failures'], [[
            $result['sent'],
            $result['failed'],
            $result['skipped'],
            $result['retried'],
            $result['connection_failures'],
        ]]);

        $touched = collect($rows)->pluck('marketing_campaign_id')->unique()->all();

        if ($result['connection_failures'] >= (int) config('marketing.circuit_breaker', 3)) {
            // The transport is down, not the addresses. Retrying into it only
            // burns the hour's budget on failures, so pause and let a human look.
            MarketingCampaign::query()
                ->whereIn('id', $touched)
                ->where('status', MarketingCampaign::STATUS_SENDING)
                ->update([
                    'status' => MarketingCampaign::STATUS_PAUSED,
                    'updated_at' => now(),
                ]);

            $this->error(sprintf(
                '%d connection failures in one tick — paused campaign(s) %s. Check the SMTP credentials and Hostinger\'s outbound limit before resuming.',
                $result['connection_failures'],
                implode(', ', $touched)
            ));
        }

        $this->finishCampaigns($touched, $service);

        return self::SUCCESS;
    }

    /**
     * Rows stuck in `sending` are a killed PHP process, not a send in flight.
     * Returning them to `pending` is what lets the next tick finish the job.
     */
    private function reclaimStaleRows(): void
    {
        $reclaimed = MarketingCampaignRecipient::query()
            ->staleSending((int) config('marketing.stale_sending_minutes', 15))
            ->update(['status' => MarketingCampaignRecipient::STATUS_PENDING, 'updated_at' => now()]);

        if ($reclaimed > 0) {
            $this->line("Reclaimed {$reclaimed} row(s) left mid-send by an interrupted run.");
        }
    }

    /**
     * Start the one-off campaigns whose scheduled time has arrived.
     *
     * The audience is resolved here, in the creator's own data scope (D25), at
     * the moment the mail is queued — not when the campaign was written. That is
     * what makes "email everyone interested as of Monday" mean Monday's list
     * rather than Friday's snapshot of it.
     */
    private function startDueCampaigns(MarketingCampaignService $service): void
    {
        if ($this->option('campaign') !== null) {
            return;
        }

        $due = MarketingCampaign::query()->due()->orderBy('id')->limit(self::DUE_PER_TICK)->get();

        foreach ($due as $campaign) {
            $actor = $campaign->created_by !== null ? User::find($campaign->created_by) : null;

            if ($actor === null) {
                // No scope can resolve this audience. Mailing it as an admin
                // would send to leads the person who scheduled it may not see,
                // and saying so on the row is the only honest outcome.
                $this->markFailed($campaign, 'The person who scheduled this campaign no longer exists, so its audience could not be resolved.');

                continue;
            }

            try {
                $result = $service->prepare($campaign, $actor);
            } catch (HttpException $e) {
                // A segment that went private since the campaign was scheduled.
                $this->markFailed($campaign, $e->getMessage() !== '' ? $e->getMessage() : 'The audience could not be resolved.');

                continue;
            }

            $this->line(sprintf(
                'Campaign "%s" started: %d recipient(s) queued, %d filtered out.',
                $campaign->name,
                $result['sendable'],
                count($result['skipped'])
            ));
        }
    }

    private function markFailed(MarketingCampaign $campaign, string $reason): void
    {
        $campaign->forceFill([
            'status' => MarketingCampaign::STATUS_FAILED,
            'notes' => $reason,
        ])->save();

        $this->error(sprintf('Campaign "%s" (#%d) failed: %s', $campaign->name, $campaign->id, $reason));
    }

    private function sentLastHour(): int
    {
        return MarketingCampaignRecipient::query()
            ->where('status', MarketingCampaignRecipient::STATUS_SENT)
            ->where('sent_at', '>=', now()->subMinutes((int) config('marketing.hourly_window', 60)))
            ->count();
    }

    private function budget(): int
    {
        $limit = $this->option('limit') !== null
            ? max(1, (int) $this->option('limit'))
            : (int) config('marketing.batch_per_run', 40);

        $ceiling = (int) config('marketing.max_per_hour', 0);

        if ($ceiling <= 0) {
            return $limit;
        }

        return max(0, min($limit, $ceiling - $this->sentLastHour()));
    }

    /**
     * @param  list<int>  $campaignIds
     */
    private function finishCampaigns(array $campaignIds, MarketingCampaignService $service): void
    {
        $campaigns = $campaignIds !== []
            ? MarketingCampaign::query()->whereIn('id', $campaignIds)->get()
            : MarketingCampaign::query()->inFlight()->get();

        foreach ($campaigns as $campaign) {
            $service->complete($campaign);
        }
    }
}
