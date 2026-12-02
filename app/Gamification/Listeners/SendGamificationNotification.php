<?php

namespace App\Gamification\Listeners;

use App\Gamification\Events\AchievementUnlocked;
use App\Gamification\Events\FrameUnlocked;
use App\Gamification\Notifications\AchievementUnlockedNotification;
use App\Gamification\Notifications\FrameUnlockedNotification;
use Illuminate\Support\Facades\Log;

class SendGamificationNotification
{
    public function handleFrameUnlocked(FrameUnlocked $event): void
    {
        try {
            $event->unlock->user->notify(new FrameUnlockedNotification($event->unlock));
        } catch (\Throwable $exception) {
            Log::error('Frame unlock notification failed.', [
                'unlock_id' => $event->unlock->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    public function handleAchievementUnlocked(AchievementUnlocked $event): void
    {
        try {
            $event->user->notify(new AchievementUnlockedNotification($event->achievement));
        } catch (\Throwable $exception) {
            Log::error('Achievement notification failed.', [
                'achievement_id' => $event->achievement->id,
                'user_id' => $event->user->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
