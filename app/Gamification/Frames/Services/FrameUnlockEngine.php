<?php

namespace App\Gamification\Frames\Services;

use App\Gamification\Events\FrameUnlocked;
use App\Gamification\Frames\Models\AvatarFrame;
use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use App\Gamification\Frames\Models\FrameUnlockEvent;
use App\Models\User;
use App\Rbac\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FrameUnlockEngine
{
    public function __construct(
        private readonly FrameCriteriaEvaluator $criteria,
        private readonly FrameEquipmentService $equipment,
        private readonly FrameDisplayResolver $display,
    ) {
    }

    public function ensureDefaultFrame(User $user, bool $dryRun = false): ?EmployeeUnlockedFrame
    {
        $frame = AvatarFrame::query()->where('is_default', true)->active()->first();
        if (! $frame) {
            return null;
        }

        $existing = EmployeeUnlockedFrame::query()
            ->where('user_id', $user->id)
            ->where('avatar_frame_id', $frame->id)
            ->first();

        if ($existing?->isActive()) {
            if ($user->equipped_avatar_frame_id === null) {
                if (! $dryRun) {
                    User::query()->whereKey($user->id)->update(['equipped_avatar_frame_id' => $frame->id]);
                    $user->forceFill(['equipped_avatar_frame_id' => $frame->id])->syncOriginalAttribute('equipped_avatar_frame_id');
                    $user->setRelation('equippedFrame', $frame);
                    $this->display->forget($user);
                }

                return $existing;
            }

            return $existing;
        }

        if ($existing || $dryRun) {
            return $existing;
        }

        $unlock = DB::transaction(function () use ($user, $frame) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $unlock = EmployeeUnlockedFrame::query()->firstOrCreate(
                [
                    'user_id' => $user->id,
                    'avatar_frame_id' => $frame->id,
                ],
                [
                    'unlock_key' => "permanent:{$user->id}:{$frame->id}",
                    'permanent_key' => "permanent:{$user->id}:{$frame->id}",
                    'unlock_source' => 'default',
                    'is_permanent' => true,
                    'unlocked_at' => now(),
                    'grant_reason' => 'Default Iron frame',
                    'rules_version' => $frame->rules_version,
                ]
            );

            User::query()->whereKey($user->id)->update(['equipped_avatar_frame_id' => $frame->id]);
            $user->forceFill(['equipped_avatar_frame_id' => $frame->id])->syncOriginalAttribute('equipped_avatar_frame_id');
            $user->setRelation('equippedFrame', $frame);

            return $unlock;
        });

        $this->display->forget($user);

        return $unlock;
    }

    public function evaluate(User $user, string $triggerType, string $triggerReference, bool $dryRun = false): Collection
    {
        $unlocked = collect();
        $frames = AvatarFrame::query()
            ->available()
            ->where('is_default', false)
            ->whereNotIn('unlock_type', ['manual', 'event', 'recognition'])
            ->orderBy('sort_order')
            ->get();

        foreach ($frames as $frame) {
            $progress = $this->criteria->evaluate($user, (array) $frame->unlock_conditions, [
                'event_window' => $frame->isAvailable(),
            ]);

            if ($dryRun) {
                if ($progress['eligible'] && ! $this->hasActiveOwnership($user, $frame)) {
                    $unlocked->push($frame);
                }

                continue;
            }

            $unlock = $this->evaluateFrame($user, $frame, $progress, $triggerType, $triggerReference);
            if ($unlock) {
                $unlocked->push($unlock);
            }
        }

        return $unlocked;
    }

    public function grant(
        User $user,
        AvatarFrame $frame,
        array $options = [],
    ): ?EmployeeUnlockedFrame {
        if (! $frame->is_active) {
            throw ValidationException::withMessages(['frame' => 'Inactive frames cannot be awarded.']);
        }

        $sourceType = (string) ($options['source_type'] ?? 'manual_admin');
        $sourceId = (string) ($options['source_id'] ?? ($options['actor']?->id ?? 'system'));
        $triggerType = (string) ($options['trigger_type'] ?? $sourceType);
        $triggerReference = (string) ($options['trigger_reference'] ?? $sourceId);
        $isPermanent = (bool) ($options['is_permanent'] ?? $frame->is_permanent);
        $permanentKey = $isPermanent ? "permanent:{$user->id}:{$frame->id}" : null;
        $unlockKey = (string) ($options['unlock_key'] ?? ($permanentKey ?? "{$sourceType}:{$sourceId}:{$user->id}:{$frame->id}"));
        $expiresAt = $this->resolveExpiry($frame, $options['expires_at'] ?? null);
        $evaluationKey = $this->evaluationKey($user, $frame, $triggerType, $triggerReference);
        $unlock = null;
        $shouldNotify = false;

        DB::transaction(function () use (
            $user,
            $frame,
            $options,
            $sourceType,
            $sourceId,
            $triggerType,
            $triggerReference,
            $isPermanent,
            $permanentKey,
            $unlockKey,
            $expiresAt,
            $evaluationKey,
            &$unlock,
            &$shouldNotify,
        ) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $user->loadMissing('equippedFrame');

            $existing = EmployeeUnlockedFrame::query()
                ->where('user_id', $user->id)
                ->where('avatar_frame_id', $frame->id)
                ->where('unlock_key', $unlockKey)
                ->first();

            if ($existing?->isActive()) {
                $this->recordEvent($user, $frame, $triggerType, $triggerReference, $evaluationKey, FrameUnlockEvent::STATUS_ALREADY_UNLOCKED, [
                    'label' => 'Frame already owned',
                ]);
                $unlock = $existing;

                return;
            }

            if ($existing && $existing->revoked_at !== null && ! ($options['allow_restore'] ?? false)) {
                $this->recordEvent($user, $frame, $triggerType, $triggerReference, $evaluationKey, FrameUnlockEvent::STATUS_NOT_ELIGIBLE, [
                    'label' => 'Frame ownership was revoked',
                ]);
                $unlock = $existing;

                return;
            }

            if ($existing) {
                $existing->update([
                    'revoked_at' => null,
                    'revoked_by' => null,
                    'revocation_reason' => null,
                    'expires_at' => $expiresAt,
                    'grant_reason' => $options['reason'] ?? $existing->grant_reason,
                    'metadata' => $options['metadata'] ?? $existing->metadata,
                    'rules_version' => $frame->rules_version,
                ]);
                $unlock = $existing;
            } else {
                $unlock = EmployeeUnlockedFrame::query()->create([
                    'user_id' => $user->id,
                    'avatar_frame_id' => $frame->id,
                    'unlock_key' => $unlockKey,
                    'permanent_key' => $permanentKey,
                    'unlock_source' => $sourceType,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'period_key' => $options['period_key'] ?? null,
                    'is_permanent' => $isPermanent,
                    'unlocked_at' => now(),
                    'expires_at' => $expiresAt,
                    'grant_reason' => $options['reason'] ?? null,
                    'rules_version' => $frame->rules_version,
                    'metadata' => $options['metadata'] ?? null,
                ]);
            }

            $unlock->setRelation('frame', $frame);
            $shouldNotify = true;
            $this->recordEvent($user, $frame, $triggerType, $triggerReference, $evaluationKey, FrameUnlockEvent::STATUS_UNLOCKED, [
                'label' => $options['reason'] ?? 'Frame awarded',
            ]);
            $this->equipment->maybeAutoEquip($user, $frame, $unlock);
        });

        if ($shouldNotify) {
            $this->display->forget($user);
            DB::afterCommit(fn () => event(new FrameUnlocked($unlock)));
        }

        return $unlock;
    }

    public function revoke(EmployeeUnlockedFrame $unlock, User $actor, string $reason): EmployeeUnlockedFrame
    {
        $unlock = DB::transaction(function () use ($unlock, $actor, $reason) {
            $locked = EmployeeUnlockedFrame::query()->whereKey($unlock->id)->lockForUpdate()->firstOrFail();
            $locked->update([
                'revoked_at' => now(),
                'revoked_by' => $actor->id,
                'revocation_reason' => $reason,
            ]);

            $user = User::query()->findOrFail($locked->user_id);
            if ((int) $user->equipped_avatar_frame_id === (int) $locked->avatar_frame_id) {
                $this->equipment->clearInvalidEquipment($user);
            }

            return $locked;
        });

        AuditLogger::record('frame.revoked', 'gamification.frames', $unlock->id, [
            'revoked_at' => null,
        ], [
            'revoked_at' => $unlock->revoked_at->toDateTimeString(),
            'reason' => $reason,
        ], $actor->id);
        $this->display->forget(User::findOrFail($unlock->user_id));

        return $unlock;
    }

    protected function evaluateFrame(
        User $user,
        AvatarFrame $frame,
        array $progress,
        string $triggerType,
        string $triggerReference,
    ): ?EmployeeUnlockedFrame {
        $unlock = null;
        $notify = false;
        $evaluationKey = $this->evaluationKey($user, $frame, $triggerType, $triggerReference);

        DB::transaction(function () use ($user, $frame, $progress, $triggerType, $triggerReference, $evaluationKey, &$unlock, &$notify) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $user->loadMissing('equippedFrame');

            $event = FrameUnlockEvent::query()->where('evaluation_key', $evaluationKey)->first();
            if ($event && $event->status !== FrameUnlockEvent::STATUS_FAILED) {
                return;
            }

            $existing = EmployeeUnlockedFrame::query()
                ->where('user_id', $user->id)
                ->where('avatar_frame_id', $frame->id)
                ->first();

            if ($existing?->isActive()) {
                $this->recordEvent($user, $frame, $triggerType, $triggerReference, $evaluationKey, FrameUnlockEvent::STATUS_ALREADY_UNLOCKED, $progress, $event);

                return;
            }

            if ($existing?->revoked_at !== null || ! $progress['eligible'] || $progress['error']) {
                $this->recordEvent($user, $frame, $triggerType, $triggerReference, $evaluationKey, FrameUnlockEvent::STATUS_NOT_ELIGIBLE, $progress, $event);

                return;
            }

            $isPermanent = $frame->is_permanent;
            $permanentKey = $isPermanent ? "permanent:{$user->id}:{$frame->id}" : null;
            $sourceId = $triggerReference;
            $unlockKey = $permanentKey ?? "{$triggerType}:{$sourceId}:{$user->id}:{$frame->id}";
            $unlock = EmployeeUnlockedFrame::query()->create([
                'user_id' => $user->id,
                'avatar_frame_id' => $frame->id,
                'unlock_key' => $unlockKey,
                'permanent_key' => $permanentKey,
                'unlock_source' => $triggerType,
                'source_type' => $triggerType,
                'source_id' => $sourceId,
                'period_key' => $progress['period_key'] ?? null,
                'is_permanent' => $isPermanent,
                'unlocked_at' => now(),
                'expires_at' => $this->resolveExpiry($frame),
                'grant_reason' => $progress['label'],
                'rules_version' => $frame->rules_version,
                'metadata' => ['progress' => $progress],
            ]);
            $unlock->setRelation('frame', $frame);
            $this->recordEvent($user, $frame, $triggerType, $triggerReference, $evaluationKey, FrameUnlockEvent::STATUS_UNLOCKED, $progress, $event);
            $this->equipment->maybeAutoEquip($user, $frame, $unlock);
            $notify = true;
        });

        if ($notify) {
            $this->display->forget($user);
            DB::afterCommit(fn () => event(new FrameUnlocked($unlock)));
        }

        return $unlock;
    }

    protected function hasActiveOwnership(User $user, AvatarFrame $frame): bool
    {
        return EmployeeUnlockedFrame::query()
            ->where('user_id', $user->id)
            ->where('avatar_frame_id', $frame->id)
            ->active()
            ->exists();
    }

    protected function recordEvent(
        User $user,
        AvatarFrame $frame,
        string $triggerType,
        string $triggerReference,
        string $evaluationKey,
        string $status,
        array $progress,
        ?FrameUnlockEvent $event = null,
    ): void {
        $attributes = [
            'rules_version' => $frame->rules_version,
            'status' => $status,
            'progress_snapshot' => $progress,
            'error_message' => $progress['error'] ?? null,
            'processed_at' => now(),
        ];

        if ($event) {
            $event->update($attributes);

            return;
        }

        FrameUnlockEvent::query()->create(array_merge($attributes, [
            'user_id' => $user->id,
            'avatar_frame_id' => $frame->id,
            'trigger_type' => $triggerType,
            'trigger_reference' => substr($triggerReference, 0, 191),
            'evaluation_key' => $evaluationKey,
        ]));
    }

    protected function resolveExpiry(AvatarFrame $frame, mixed $requestedExpiry = null): mixed
    {
        if ($frame->is_permanent) {
            return null;
        }

        $expiry = $requestedExpiry ? \Carbon\Carbon::parse($requestedExpiry) : null;
        if (! $expiry && $frame->duration_days) {
            $expiry = ($frame->starts_at ?? now())->copy()->addDays($frame->duration_days);
        }

        if ($expiry && $frame->expires_at && $expiry->gt($frame->expires_at)) {
            $expiry = $frame->expires_at->copy();
        }

        return $expiry;
    }

    protected function evaluationKey(User $user, AvatarFrame $frame, string $triggerType, string $triggerReference): string
    {
        $key = "frame:{$user->id}:{$frame->id}:{$triggerType}:{$triggerReference}:v{$frame->rules_version}";

        return strlen($key) > 240 ? substr($key, 0, 200) . ':' . sha1($key) : $key;
    }
}
