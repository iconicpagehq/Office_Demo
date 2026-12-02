<?php

namespace App\Gamification\Achievements\Services;

use App\Gamification\Achievements\Models\Achievement;
use App\Gamification\Achievements\Models\EmployeeAchievement;
use App\Gamification\Events\AchievementUnlocked;
use App\Gamification\Frames\Services\FrameCriteriaEvaluator;
use App\Models\User;
use App\Rbac\AuditLogger;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class AchievementUnlockService
{
    public function __construct(private readonly FrameCriteriaEvaluator $criteria)
    {
    }

    public function evaluate(User $user, string $triggerType, string $triggerReference, bool $dryRun = false): Collection
    {
        $unlocked = collect();

        foreach (Achievement::query()->active()->orderBy('sort_order')->get() as $achievement) {
            $result = $this->criteria->evaluate($user, (array) $achievement->criteria);

            if (! $result['eligible'] || ($achievement->criteria['type'] ?? null) === 'manual_admin') {
                continue;
            }

            $existing = EmployeeAchievement::query()
                ->where('user_id', $user->id)
                ->where('achievement_id', $achievement->id)
                ->first();

            if ($existing) {
                continue;
            }

            if ($dryRun) {
                $unlocked->push($achievement);

                continue;
            }

            $unlock = DB::transaction(function () use ($user, $achievement, $triggerType, $triggerReference) {
                User::query()->whereKey($user->id)->lockForUpdate()->first();

                $existing = EmployeeAchievement::query()
                    ->where('user_id', $user->id)
                    ->where('achievement_id', $achievement->id)
                    ->first();

                if ($existing) {
                    return null;
                }

                return EmployeeAchievement::query()->create([
                    'user_id' => $user->id,
                    'achievement_id' => $achievement->id,
                    'unlock_key' => $this->unlockKey($user, $achievement),
                    'source_type' => $triggerType,
                    'source_id' => $triggerReference,
                    'unlocked_at' => now(),
                    'rules_version' => $achievement->rules_version,
                ]);
            });

            if ($unlock) {
                $unlocked->push($unlock);
                $unlock->setRelation('achievement', $achievement);
                DB::afterCommit(fn () => event(new AchievementUnlocked($user, $achievement, $unlock)));
            }
        }

        return $unlocked;
    }

    public function unlockManually(User $user, Achievement $achievement, User $actor, string $reason): EmployeeAchievement
    {
        $unlock = DB::transaction(function () use ($user, $achievement, $actor, $reason) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $unlock = EmployeeAchievement::query()->firstOrCreate(
                ['user_id' => $user->id, 'achievement_id' => $achievement->id],
                [
                    'unlock_key' => $this->unlockKey($user, $achievement),
                    'source_type' => 'manual_admin',
                    'source_id' => (string) $actor->id,
                    'unlocked_at' => now(),
                    'rules_version' => $achievement->rules_version,
                ]
            );

            if ($unlock->wasRecentlyCreated) {
                $unlock->setRelation('achievement', $achievement);
            }

            return $unlock;
        });

        AuditLogger::record('achievement.awarded', 'gamification.achievements', $unlock->id, null, [
            'user_id' => $user->id,
            'achievement_id' => $achievement->id,
            'reason' => $reason,
        ], $actor->id);

        if ($unlock->wasRecentlyCreated) {
            DB::afterCommit(fn () => event(new AchievementUnlocked($user, $achievement, $unlock)));
        }

        return $unlock;
    }

    public function revoke(EmployeeAchievement $unlock, User $actor, string $reason): EmployeeAchievement
    {
        $unlock->update([
            'revoked_at' => now(),
            'revocation_reason' => $reason,
        ]);

        AuditLogger::record('achievement.revoked', 'gamification.achievements', $unlock->id, [
            'revoked_at' => null,
        ], [
            'revoked_at' => now()->toDateTimeString(),
            'reason' => $reason,
        ], $actor->id);

        return $unlock;
    }

    protected function unlockKey(User $user, Achievement $achievement): string
    {
        return "achievement:{$user->id}:{$achievement->id}:v{$achievement->rules_version}";
    }
}
