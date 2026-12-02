<?php

namespace App\Console\Commands;

use App\Gamification\Achievements\Services\AchievementUnlockService;
use App\Gamification\Frames\Services\FrameUnlockEngine;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class EvaluateFrames extends Command
{
    protected $signature = 'gamification:evaluate-frames {--user= : Evaluate one user ID} {--dry-run : Preview eligible unlocks without writing}';

    protected $description = 'Evaluate achievement and frame unlock criteria for active users';

    public function handle(FrameUnlockEngine $frames, AchievementUnlockService $achievements): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $frameCount = 0;
        $achievementCount = 0;
        $userCount = 0;
        $query = User::query()->active()->orderBy('id');

        if ($this->option('user')) {
            $query->whereKey((int) $this->option('user'));
        }

        $query->chunkById(200, function ($users) use ($frames, $achievements, $dryRun, &$frameCount, &$achievementCount, &$userCount) {
            foreach ($users as $user) {
                try {
                    $frames->ensureDefaultFrame($user, $dryRun);
                    $achievementCount += $achievements->evaluate($user, 'reconciliation', (string) $user->id, $dryRun)->count();
                    $frameCount += $frames->evaluate($user, 'reconciliation', (string) $user->id, $dryRun)->count();
                    $userCount++;
                } catch (\Throwable $exception) {
                    Log::error('Gamification reconciliation failed.', ['user_id' => $user->id, 'exception' => $exception->getMessage()]);
                    $this->warn("User {$user->id}: {$exception->getMessage()}");
                }
            }
        });

        $this->info(($dryRun ? 'Would unlock ' : 'Unlocked ') . "{$frameCount} frames and {$achievementCount} achievements across {$userCount} users.");

        return self::SUCCESS;
    }
}
