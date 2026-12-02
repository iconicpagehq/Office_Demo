<?php

namespace App\Gamification\Listeners;

use App\Gamification\Achievements\Services\AchievementUnlockService;
use App\Gamification\Events\AchievementUnlocked;
use App\Gamification\Events\FrameUnlocked;
use App\Gamification\Events\PerformancePeriodPublished;
use App\Gamification\Events\RecognitionAwarded;
use App\Gamification\Events\TaskVerified;
use App\Gamification\Frames\Services\FrameUnlockEngine;
use App\Gamification\Notifications\AchievementUnlockedNotification;
use App\Gamification\Notifications\FrameUnlockedNotification;
use App\Gamification\Rankings\Services\PerformanceMetricsService;
use App\Gamification\Recognition\Services\RecognitionAwardService;
use Illuminate\Support\Facades\Log;

class EvaluateGamification
{
    public function __construct(
        private readonly FrameUnlockEngine $frames,
        private readonly AchievementUnlockService $achievements,
        private readonly PerformanceMetricsService $metrics,
        private readonly RecognitionAwardService $recognition,
    ) {
    }

    public function handleTaskVerified(TaskVerified $event): void
    {
        $task = $event->task->fresh(['assignee', 'latestReviewAction']);
        if (! $task || ! $task->assignee || ! $this->metrics->isVerifiedTask($task)) {
            return;
        }

        try {
            $user = $task->assignee;
            $this->frames->ensureDefaultFrame($user);
            $this->achievements->evaluate($user, 'task', (string) $task->id);
            $this->frames->evaluate($user, 'task', (string) $task->id);
        } catch (\Throwable $exception) {
            Log::error('Gamification task evaluation failed.', [
                'task_id' => $task->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    public function handleAchievementUnlocked(AchievementUnlocked $event): void
    {
        try {
            $this->frames->ensureDefaultFrame($event->user);
            $this->frames->evaluate($event->user, 'achievement', $event->achievement->slug);
        } catch (\Throwable $exception) {
            Log::error('Gamification achievement evaluation failed.', [
                'achievement_id' => $event->achievement->id,
                'user_id' => $event->user->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    public function handleRecognitionAwarded(RecognitionAwarded $event): void
    {
        try {
            $this->frames->evaluate($event->award->user, 'recognition', (string) $event->award->id);
        } catch (\Throwable $exception) {
            Log::error('Gamification recognition evaluation failed.', [
                'award_id' => $event->award->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    public function handlePeriodPublished(PerformancePeriodPublished $event): void
    {
        try {
            $this->recognition->generateForPeriod($event->period);
        } catch (\Throwable $exception) {
            Log::error('Gamification period recognition failed.', [
                'period_id' => $event->period->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
