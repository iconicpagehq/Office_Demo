<?php

namespace App\Console\Commands;

use App\Models\Automation;
use App\Models\AutomationEnrollment;
use App\Models\AutomationStepLog;
use App\Services\AutomationStepRunner;
use App\Support\AutomationWindow;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * The clock behind every automation.
 *
 * One step per due enrollment per tick (D31): the state machine lives in
 * `automation_enrollments.due_at`, so a killed PHP process costs one retry rather
 * than a lost send, and two ticks overlapping on shared hosting claim a row once
 * because the claim is a locked transaction.
 *
 * Nothing here talks to a mailer or to the WhatsApp gateway. The runner routes
 * every step through the campaign service or the message queue, which is where
 * cooldown, suppression and the mailbox budget live — so switching this command
 * off is the only extra kill switch a rule needs on top of its own status.
 */
class RunAutomations extends Command
{
    protected $signature = 'automation:run
                            {--limit= : Enrollments this tick may advance}
                            {--automation= : Only advance this automation id}
                            {--dry-run : Show what would run, change nothing}';

    protected $description = 'Advance the automation enrollments that are due';

    public function handle(AutomationStepRunner $runner): int
    {
        if (! (bool) config('automation.enabled', false)) {
            $this->warn('automation:run skipped — AUTOMATION_ENABLED is false.');

            return self::SUCCESS;
        }

        // The heartbeat automation:status reads. Written here rather than in a
        // listener because this command running at all *is* the proof cron works.
        Cache::put('automation:last_tick', time(), now()->addDay());

        $stale = AutomationEnrollment::reclaimStale((int) config('automation.stale_minutes', 15));

        if ($stale > 0) {
            $this->line("Reclaimed {$stale} enrollment(s) left running by a process that died.");
        }

        $limit = (int) ($this->option('limit') ?: config('automation.batch_per_run', 20));
        $ids = $this->option('automation') ? [(int) $this->option('automation')] : [];

        if ($this->option('dry-run')) {
            return $this->report($ids, $limit);
        }

        $rows = AutomationEnrollment::claim($limit, $ids);

        if ($rows === []) {
            $this->line('Nothing is due.');

            return self::SUCCESS;
        }

        $tally = [];

        foreach ($rows as $enrollment) {
            $outcome = $runner->advance($enrollment);
            $tally[$outcome] = ($tally[$outcome] ?? 0) + 1;
        }

        ksort($tally);

        $this->line(sprintf(
            'Advanced %d enrollment(s): %s.',
            count($rows),
            implode(', ', array_map(fn (string $k, int $v) => "{$k}={$v}", array_keys($tally), $tally))
        ));

        return self::SUCCESS;
    }

    /**
     * Read-only pass. Claims nothing, so an operator can see the next 20 moves of
     * every live rule — including which ones a guard is about to refuse — before
     * switching the engine on.
     *
     * @param  list<int>  $ids
     */
    private function report(array $ids, int $limit): int
    {
        $rows = AutomationEnrollment::query()
            ->due()
            ->with(['automation', 'lead'])
            ->when($ids !== [], fn ($q) => $q->whereIn('automation_id', $ids))
            ->orderBy('due_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($rows->isEmpty()) {
            $this->line('Nothing is due.');

            return self::SUCCESS;
        }

        foreach ($rows as $row) {
            $step = $row->automation?->stepAt($row->step_index);
            $channel = match ($step['type'] ?? null) {
                Automation::STEP_SEND_EMAIL => 'email',
                Automation::STEP_SEND_WHATSAPP => 'whatsapp',
                default => null,
            };

            $notes = [];

            if ($channel !== null && ! AutomationWindow::isOpen($channel)) {
                $notes[] = 'quiet hours until '.AutomationWindow::nextOpening($channel)->format('d M H:i');
            }

            $cap = (int) config('automation.contact_cap', 0);

            if ($channel !== null && $cap > 0 && AutomationStepLog::touchesForLead($row->lead_id) >= $cap) {
                $notes[] = 'contact cap reached';
            }

            $this->line(sprintf(
                'Dry run: #%d "%s" step %d (%s) for lead %d %s.',
                $row->automation_id,
                (string) $row->automation?->name,
                $row->step_index + 1,
                (string) ($step['type'] ?? 'finish'),
                $row->lead_id,
                $notes === [] ? '' : '— would defer: '.implode(', ', $notes)
            ));
        }

        return self::SUCCESS;
    }
}
