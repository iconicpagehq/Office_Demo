<?php

namespace App\Gamification\Notifications;

use App\Gamification\Achievements\Models\Achievement;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class AchievementUnlockedNotification extends Notification
{
    use Queueable;

    public function __construct(private readonly Achievement $achievement)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'achievement_unlocked',
            'achievement_id' => $this->achievement->id,
            'achievement_name' => $this->achievement->name,
            'rarity' => $this->achievement->rarity,
            'message' => "Achievement unlocked: {$this->achievement->name}.",
            'url' => route('profile.frames.index'),
            'actions' => [
                [
                    'label' => 'View Collection',
                    'url' => route('profile.frames.index'),
                    'method' => 'GET',
                ],
            ],
        ];
    }
}
