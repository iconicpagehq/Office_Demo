<?php

namespace App\Console\Commands;

use App\Gamification\Rankings\Models\PerformancePeriod;
use App\Gamification\Rankings\Services\PerformancePeriodFinalizer;
use App\Models\User;
use Illuminate\Console\Command;

class FinalizeDuePeriods extends Command
{
    protected $signature = 'gamification:finalize-due-periods';

    protected $description = 'Finalize and publish performance periods after their grace window';

    public function handle(PerformancePeriodFinalizer $finalizer): int
    {
        $actor = User::query()->active()->where('role', 'admin')->first();
        if (! $actor) {
            $this->error('No active admin is available to publish due periods.');

            return self::FAILURE;
        }

        foreach ([PerformancePeriod::TYPE_MONTHLY, PerformancePeriod::TYPE_QUARTERLY, PerformancePeriod::TYPE_YEARLY] as $type) {
            $period = $finalizer->duePeriod($type);
            if (! $period) {
                continue;
            }

            if ($period->status === PerformancePeriod::STATUS_DRAFT) {
                $finalizer->finalizeAndPublish($period, $actor);
            } elseif ($period->status === PerformancePeriod::STATUS_FINALIZED) {
                $finalizer->publish($period, $actor);
            }
            $this->info("Published {$period->period_key}.");
        }

        return self::SUCCESS;
    }
}
