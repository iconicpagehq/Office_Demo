<?php

namespace App\Gamification\Frames\Services;

use App\Gamification\Frames\Models\AvatarFrame;
use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use App\Gamification\Frames\Models\FrameEquipmentHistory;
use App\Models\User;
use App\Rbac\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FrameEquipmentService
{
    public function equip(User $user, AvatarFrame $frame): EmployeeUnlockedFrame
    {
        $unlock = DB::transaction(function () use ($user, $frame) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $unlock = EmployeeUnlockedFrame::query()
                ->where('user_id', $user->id)
                ->where('avatar_frame_id', $frame->id)
                ->active()
                ->first();

            if (! $unlock || ! $unlock->is_permanent || ! $frame->is_active || ! $frame->isAvailable()) {
                throw ValidationException::withMessages([
                    'frame' => 'You can equip only an active, unexpired permanent frame that you own.',
                ]);
            }

            User::query()->whereKey($user->id)->update(['equipped_avatar_frame_id' => $frame->id]);
            $user->forceFill(['equipped_avatar_frame_id' => $frame->id])->syncOriginalAttribute('equipped_avatar_frame_id');
            $user->setRelation('equippedFrame', $frame);

            return $unlock;
        });

        AuditLogger::record('frame.equipped', 'gamification.frames', $frame->id, null, [
            'user_id' => $user->id,
            'avatar_frame_id' => $frame->id,
        ], $user->id);
        FrameEquipmentHistory::create([
            'user_id' => $user->id,
            'avatar_frame_id' => $frame->id,
            'action' => 'equip',
            'source' => 'employee',
            'changed_by' => $user->id,
            'created_at' => now(),
        ]);
        app(FrameDisplayResolver::class)->forget($user);

        return $unlock;
    }

    public function setAutoUpgrade(User $user, bool $enabled): void
    {
        User::query()->whereKey($user->id)->update(['frame_auto_upgrade' => $enabled]);
        $user->forceFill(['frame_auto_upgrade' => $enabled])->syncOriginalAttribute('frame_auto_upgrade');
    }

    public function maybeAutoEquip(User $user, AvatarFrame $frame, EmployeeUnlockedFrame $newUnlock): void
    {
        if (! $newUnlock->is_permanent || ! $newUnlock->isActive() || ! $frame->isAvailable()) {
            return;
        }

        $current = $user->equippedFrame;
        $shouldEquip = $current === null;
        $rarityRank = (array) config('gamification.rarity_rank', []);

        if ((bool) config('gamification.auto_equip_first_unlock', false)) {
            $previousPermanentCount = EmployeeUnlockedFrame::query()
                ->where('user_id', $user->id)
                ->where('id', '!=', $newUnlock->id)
                ->where('is_permanent', true)
                ->whereNull('revoked_at')
                ->count();
            $shouldEquip = $shouldEquip || $previousPermanentCount <= 1;
        }

        if ($user->frame_auto_upgrade && $current) {
            $shouldEquip = $shouldEquip
                || ($rarityRank[$frame->rarity] ?? 0) > ($rarityRank[$current->rarity] ?? 0);
        }

        if (! $shouldEquip) {
            return;
        }

        User::query()->whereKey($user->id)->update(['equipped_avatar_frame_id' => $frame->id]);
        $user->forceFill(['equipped_avatar_frame_id' => $frame->id])->syncOriginalAttribute('equipped_avatar_frame_id');
        $user->setRelation('equippedFrame', $frame);
        FrameEquipmentHistory::create([
            'user_id' => $user->id,
            'avatar_frame_id' => $frame->id,
            'action' => 'auto_equip',
            'source' => 'auto_upgrade',
            'changed_by' => null,
            'created_at' => now(),
        ]);
        app(FrameDisplayResolver::class)->forget($user);
    }

    public function clearInvalidEquipment(User $user): bool
    {
        $frame = $user->equippedFrame;
        if (! $frame) {
            if ($user->equipped_avatar_frame_id !== null) {
                User::query()->whereKey($user->id)->update(['equipped_avatar_frame_id' => null]);
                $user->forceFill(['equipped_avatar_frame_id' => null])->syncOriginalAttribute('equipped_avatar_frame_id');
                app(FrameDisplayResolver::class)->forget($user);

                return true;
            }

            return false;
        }

        $owned = EmployeeUnlockedFrame::query()
            ->where('user_id', $user->id)
            ->where('avatar_frame_id', $frame->id)
            ->active()
            ->where('is_permanent', true)
            ->exists();

        if ($owned && $frame->is_active && $frame->isAvailable()) {
            return false;
        }

        User::query()->whereKey($user->id)->update(['equipped_avatar_frame_id' => null]);
        $user->forceFill(['equipped_avatar_frame_id' => null])->syncOriginalAttribute('equipped_avatar_frame_id');
        $user->unsetRelation('equippedFrame');
        app(FrameDisplayResolver::class)->forget($user);

        return true;
    }
}
