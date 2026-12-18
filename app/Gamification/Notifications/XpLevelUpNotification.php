<?php

namespace App\Gamification\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class XpLevelUpNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly string $levelLabel,
        public readonly int $totalXp,
        public readonly string $sourceKey,
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'xp_level_up',
            'title' => "XP Level Up: {$this->levelLabel}",
            'message' => "You reached {$this->levelLabel} ({$this->totalXp} XP).",
            'url' => '/profile/xp',
            'source_key' => $this->sourceKey,
            'level' => $this->levelLabel,
            'total_xp' => $this->totalXp,
        ];
    }
}
