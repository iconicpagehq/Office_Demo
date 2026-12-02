<?php

namespace App\Console\Commands;

use App\Models\MarketingCampaign;
use App\Models\User;
use App\Services\MarketingCampaignService;
use Illuminate\Console\Command;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * The clock behind a recurring campaign.
 *
 * A cadence is a definition row, never a send (D22): each due tick creates a
 * new child campaign with its own snapshot and its own counters, then moves the
 * parent's pointer forward. That is what lets "every Monday, the re-engagement
 * template to this segment" be reportable per week instead of rewriting one
 * campaign's numbers forever — and it is why reopening a sent campaign is not
 * an option anyone has to remember to avoid.
 *
 * Nothing is mailed here. The child leaves in `sending`, and `marketing:send`
 * drains it under the mailbox budget on its own tick, so a cadence cannot
 * become a second, unthrottled transport.
 */
class MarketingRunRecurring extends Command
{
    protected $signature = 'marketing:run-recurring
                            {--campaign= : Only run this recurring campaign id}
                            {--dry-run : Report which cadences are due, create nothing}';

    protected $description = 'Start the recurring campaigns that are due';

    /** Cadences a single tick may start. */
    private const DUE_PER_TICK = 5;

    public function handle(MarketingCampaignService $service): int
    {
        if (! config('marketing.enabled')) {
            $this->warn('marketing:run-recurring skipped — MARKETING_ENABLED is false.');

            return self::SUCCESS;
        }

        // Off by config because a send nobody is watching is the one thing this
        // app lets an operator switch off without a code change.
        if (! config('marketing.recurring_enabled')) {
            $this->warn('marketing:run-recurring skipped — MARKETING_RECURRING_ENABLED is false.');

            return self::SUCCESS;
        }

        $due = MarketingCampaign::query()
            ->dueRecurring()
            ->when($this->option('campaign'), fn ($q) => $q->where('id', (int) $this->option('campaign')))
            ->orderBy('id')
            ->limit(self::DUE_PER_TICK)
            ->get();

        if ($due->isEmpty()) {
            $this->line('No cadence is due.');

            return self::SUCCESS;
        }

        if ($this->option('dry-run')) {
            foreach ($due as $definition) {
                $this->line(sprintf('Dry run: "%s" is due (%s).', $definition->name, $definition->recurrenceLabel()));
            }

            return self::SUCCESS;
        }

        foreach ($due as $definition) {
            $this->runOne($definition, $service);
        }

        return self::SUCCESS;
    }

    private function runOne(MarketingCampaign $definition, MarketingCampaignService $service): void
    {
        $actor = $definition->created_by !== null ? User::find($definition->created_by) : null;

        if ($actor === null) {
            // Pausing rather than failing keeps the pointer intact so an admin
            // who re-assigns the row can resume it; a failed row is a dead end
            // that has to be rebuilt from scratch.
            $this->pause($definition, 'The person who set this cadence no longer exists, so its audience cannot be resolved in a data scope.');

            return;
        }

        try {
            $run = $service->startRecurringRun($definition, $actor);
        } catch (HttpException $e) {
            // A segment that went private or was deleted since the cadence was
            // saved. Stop the cadence, do not retry it every minute forever.
            $this->pause($definition, $e->getMessage() !== '' ? $e->getMessage() : 'The audience could not be resolved.');

            return;
        }

        $definition->scheduleNextRun();

        $this->line(sprintf(
            'Recurring "%s" ran as campaign #%d (%d recipient(s)); next run %s.',
            $definition->name,
            $run->id,
            (int) $run->recipient_count,
            $definition->recurrence_next_at?->toDateTimeString() ?? 'not scheduled'
        ));
    }

    private function pause(MarketingCampaign $definition, string $reason): void
    {
        $definition->forceFill([
            'status' => MarketingCampaign::STATUS_PAUSED,
            'notes' => $reason,
        ])->save();

        $this->error(sprintf('Cadence "%s" (#%d) paused: %s', $definition->name, $definition->id, $reason));
    }
}
