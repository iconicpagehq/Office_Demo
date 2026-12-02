<?php

namespace App\Console\Commands;

use App\Gamification\Rankings\Models\PerformancePeriod;
use App\Gamification\Rankings\Services\PerformancePeriodFinalizer;
use App\Models\User;
use Illuminate\Console\Command;

class FinalizePeriod extends Command
{
    protected $signature = 'gamification:finalize-period {period : Period key, for example 2026-11, 2026-Q4 or 2026} {--dry-run : Preview the snapshot without writing} {--publish : Publish immediately after finalization}';

    protected $description = 'Finalize and optionally publish a performance ranking period';

    public function handle(PerformancePeriodFinalizer $finalizer): int
    {
        $key = (string) $this->argument('period');
        $period = PerformancePeriod::query()->where('period_key', $key)->first();
        $dryRun = (bool) $this->option('dry-run');

        if (! $period) {
            [$type, $date] = $this->parseKey($key);
            $period = $finalizer->periodFor($type, $date, ! $dryRun);
        }

        if (! $dryRun && ! $period->exists) {
            $this->error('The period does not exist and dry-run mode will not create it.');

            return self::FAILURE;
        }

        $result = $finalizer->finalize($period, null, $dryRun);
        $count = is_countable($result) ? count($result) : 0;
        $this->info(($dryRun ? 'Would finalize ' : 'Finalized ') . "{$count} ranking rows for {$key}.");

        if (! $dryRun && $this->option('publish')) {
            $actor = User::query()->active()->where('role', 'admin')->first();
            if (! $actor) {
                $this->error('Period finalized, but no active admin is available to publish it.');

                return self::FAILURE;
            }
            $finalizer->publish($period->fresh(), $actor);
            $this->info("Published {$key} and queued recognition generation.");
        }

        return self::SUCCESS;
    }

    protected function parseKey(string $key): array
    {
        if (preg_match('/^(\d{4})-Q([1-4])$/', $key, $matches)) {
            return [PerformancePeriod::TYPE_QUARTERLY, $matches[1] . '-' . (((int) $matches[2] - 1) * 3 + 1) . '-01'];
        }
        if (preg_match('/^\d{4}-\d{2}$/', $key)) {
            return [PerformancePeriod::TYPE_MONTHLY, $key . '-01'];
        }
        if (preg_match('/^\d{4}$/', $key)) {
            return [PerformancePeriod::TYPE_YEARLY, $key . '-01-01'];
        }

        throw new \InvalidArgumentException('Invalid period key. Use YYYY-MM, YYYY-Qn or YYYY.');
    }
}
