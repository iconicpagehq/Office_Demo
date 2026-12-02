<?php

namespace App\Console\Commands;

use App\Gamification\Frames\Services\FrameDisplayResolver;
use App\Gamification\Frames\Services\FrameEquipmentService;
use App\Models\User;
use Illuminate\Console\Command;

class ExpireEffects extends Command
{
    protected $signature = 'gamification:expire-effects';

    protected $description = 'Clear expired frame equipment and invalidate cached identities';

    public function handle(FrameEquipmentService $equipment, FrameDisplayResolver $display): int
    {
        $cleared = 0;
        User::query()->whereNotNull('equipped_avatar_frame_id')->with('equippedFrame')->chunkById(200, function ($users) use ($equipment, $display, &$cleared) {
            foreach ($users as $user) {
                if ($equipment->clearInvalidEquipment($user)) {
                    $cleared++;
                }
                $display->forget($user);
            }
        });
        $this->info("Cleared {$cleared} invalid equipped frames. Expired overlays are hidden automatically.");

        return self::SUCCESS;
    }
}
