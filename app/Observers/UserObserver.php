<?php

namespace App\Observers;

use App\Gamification\Frames\Services\FrameUnlockEngine;
use App\Models\User;
use Illuminate\Support\Facades\Log;

class UserObserver
{
    public function created(User $user): void
    {
        try {
            app(FrameUnlockEngine::class)->ensureDefaultFrame($user);
        } catch (\Throwable $exception) {
            Log::error('Default frame provisioning failed.', [
                'user_id' => $user->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }

    public function updated(User $user): void
    {
        if (! $user->wasChanged('designation')) {
            return;
        }

        try {
            app(FrameUnlockEngine::class)->ensureDefaultFrame($user);
            app(FrameUnlockEngine::class)->evaluate($user, 'career', (string) $user->id);
        } catch (\Throwable $exception) {
            Log::error('Career frame evaluation failed.', [
                'user_id' => $user->id,
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
