<?php

namespace App\Gamification\Notifications;

use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class FrameUnlockedNotification extends Notification
{
    use Queueable;

    public function __construct(private readonly EmployeeUnlockedFrame $unlock)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $frame = $this->unlock->frame;
        $recognitionType = $this->unlock->metadata['recognition_type'] ?? null;
        $isRecognition = $recognitionType !== null || ! $this->unlock->is_permanent;
        $message = $isRecognition
            ? "You've been recognized with the {$frame->name} frame."
            : "New frame unlocked: {$frame->name} ({$frame->rarityLabel()}).";

        $actions = [
            [
                'label' => 'Preview Frame',
                'url' => route('profile.frames.index', ['preview' => $frame->id]),
                'method' => 'GET',
            ],
            [
                'label' => 'View Collection',
                'url' => route('profile.frames.index'),
                'method' => 'GET',
            ],
        ];

        if ($this->unlock->is_permanent && $this->unlock->isActive() && $frame->isAvailable()) {
            array_unshift($actions, [
                'label' => 'Equip Now',
                'url' => route('profile.frames.equip', $frame),
                'method' => 'POST',
            ]);
        }

        return [
            'type' => 'frame_unlocked',
            'frame_id' => $frame->id,
            'frame_name' => $frame->name,
            'rarity' => $frame->rarity,
            'source' => $this->unlock->unlock_source,
            'recognition_type' => $recognitionType,
            'message' => $message,
            'url' => route('profile.frames.index', ['preview' => $frame->id]),
            'actions' => $actions,
        ];
    }
}
