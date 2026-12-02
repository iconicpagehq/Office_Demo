<?php

namespace App\Console\Commands;

use App\Gamification\Frames\Models\FrameUnlockEvent;
use App\Gamification\Frames\Services\FrameUnlockEngine;
use App\Models\User;
use Illuminate\Console\Command;

class ReconcileUnlocks extends Command
{
    protected $signature = 'gamification:reconcile-unlocks {--dry-run : List failed evaluations without retrying}';

    protected $description = 'Retry failed frame evaluations without duplicating rewards';

    public function handle(FrameUnlockEngine $frames): int
    {
        $failed = FrameUnlockEvent::query()
            ->where('status', FrameUnlockEvent::STATUS_FAILED)
            ->orderBy('id')
            ->get();
        $this->info("Failed evaluations found: {$failed->count()}");

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $retried = 0;
        foreach ($failed as $event) {
            $user = User::query()->find($event->user_id);
            if (! $user) {
                continue;
            }
            $frames->evaluate($user, $event->trigger_type, $event->trigger_reference);
            $retried++;
        }
        $this->info("Retried {$retried} failed evaluations.");

        return self::SUCCESS;
    }
}
