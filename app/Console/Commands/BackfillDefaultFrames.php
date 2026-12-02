<?php

namespace App\Console\Commands;

use App\Gamification\Frames\Models\AvatarFrame;
use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use App\Gamification\Frames\Services\FrameUnlockEngine;
use App\Models\User;
use Illuminate\Console\Command;

class BackfillDefaultFrames extends Command
{
    protected $signature = 'gamification:backfill-default-frames {--dry-run : Show missing defaults without writing}';

    protected $description = 'Provision the default Iron frame for active users';

    public function handle(FrameUnlockEngine $frames): int
    {
        $default = AvatarFrame::query()->where('is_default', true)->active()->first();
        if (! $default) {
            $this->error('No active default frame is configured. Run the gamification seeder first.');

            return self::FAILURE;
        }

        $ownedUserIds = EmployeeUnlockedFrame::query()
            ->where('avatar_frame_id', $default->id)
            ->active()
            ->pluck('user_id')
            ->all();
        $missing = User::query()->active()->whereNotIn('id', $ownedUserIds)->count();
        $this->info("Active users missing the default frame: {$missing}");

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $processed = 0;
        User::query()->active()->orderBy('id')->chunkById(200, function ($users) use ($frames, &$processed) {
            foreach ($users as $user) {
                $frames->ensureDefaultFrame($user);
                $processed++;
            }
        });
        $this->info("Provisioned defaults for {$processed} active users.");

        return self::SUCCESS;
    }
}
