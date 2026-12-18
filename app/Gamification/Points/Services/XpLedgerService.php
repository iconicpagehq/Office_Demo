<?php

namespace App\Gamification\Points\Services;

use App\Gamification\Notifications\XpLevelUpNotification;
use App\Gamification\Points\Models\XpLevel;
use App\Gamification\Points\Models\XpRule;
use App\Gamification\Points\Models\XpTransaction;
use App\Models\User;
use App\Rbac\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class XpLedgerService
{
    public function summary(User $user): array
    {
        return Cache::remember($this->cacheKey($user->id), 300, function () use ($user) {
            $total = (int) XpTransaction::where('user_id', $user->id)->sum('points');
            $earned = (int) XpTransaction::where('user_id', $user->id)->where('points', '>', 0)->sum('points');
            $reversed = (int) abs((int) XpTransaction::where('user_id', $user->id)->where('points', '<', 0)->sum('points'));
            $periodKey = now()->format('Y-m');
            $periodXp = (int) XpTransaction::where('user_id', $user->id)
                ->where('created_at', '>=', now()->startOfMonth())
                ->sum('points');

            $levels = XpLevel::where('is_active', true)->orderBy('min_points')->get();
            $current = $levels->where('min_points', '<=', max(0, $total))->last() ?? $levels->first();
            $next = $levels->firstWhere('min_points', '>', max(0, $total));

            $progressPct = 100;
            if ($current && $next && $next->min_points > $current->min_points) {
                $span = $next->min_points - $current->min_points;
                $progressPct = (int) min(100, max(0, round((($total - $current->min_points) / $span) * 100)));
            }

            return [
                'total_xp' => $total,
                'earned_total' => $earned,
                'reversed_total' => $reversed,
                'period_key' => $periodKey,
                'period_xp' => $periodXp,
                'level' => $current ? [
                    'id' => $current->id,
                    'slug' => $current->slug,
                    'label' => $current->label,
                    'min_points' => $current->min_points,
                    'badge_color' => $current->badge_color,
                ] : null,
                'next_level' => $next ? [
                    'id' => $next->id,
                    'slug' => $next->slug,
                    'label' => $next->label,
                    'min_points' => $next->min_points,
                    'points_needed' => max(0, $next->min_points - $total),
                ] : null,
                'progress_percent' => $progressPct,
            ];
        });
    }

    /**
     * Record XP for all active rules matching an event type, idempotently by source_key.
     *
     * @return list<XpTransaction>
     */
    public function recordFromRule(
        User $user,
        string $eventType,
        string $sourceType,
        string $sourceId,
        ?string $periodKey = null,
        array $metadata = []
    ): array {
        $rules = XpRule::where('event_type', $eventType)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get()
            ->filter(fn (XpRule $r) => $r->isCurrentlyActive());

        if ($rules->isEmpty()) {
            return [];
        }

        $beforeLevel = $this->summary($user)['level']['slug'] ?? null;
        $created = [];

        foreach ($rules as $rule) {
            $sourceKey = "{$rule->slug}:{$sourceType}:{$sourceId}:user:{$user->id}";

            if ($rule->daily_cap !== null) {
                $todayPoints = (int) XpTransaction::where('user_id', $user->id)
                    ->where('xp_rule_id', $rule->id)
                    ->where('points', '>', 0)
                    ->whereDate('created_at', today())
                    ->sum('points');
                if ($todayPoints + $rule->points > $rule->daily_cap) {
                    continue;
                }
            }

            try {
                $tx = DB::transaction(fn () => XpTransaction::create([
                    'user_id' => $user->id,
                    'xp_rule_id' => $rule->id,
                    'points' => (int) $rule->points,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'source_key' => $sourceKey,
                    'period_key' => $periodKey ?? now()->format('Y-m'),
                    'reason' => $rule->name,
                    'awarded_by' => null,
                    'metadata' => $metadata,
                    'created_at' => now(),
                ]));
                $created[] = $tx;
            } catch (QueryException $e) {
                // Duplicate source_key means already credited — idempotent no-op.
                if (str_contains($e->getMessage(), 'Duplicate') || str_contains($e->getMessage(), 'UNIQUE')) {
                    continue;
                }
                throw $e;
            }
        }

        if ($created !== []) {
            $this->forgetCache($user->id);
            $after = $this->summary($user);
            $afterLevel = $after['level']['slug'] ?? null;

            if ($afterLevel && $afterLevel !== $beforeLevel && ($user->xp_notifications_enabled ?? true)) {
                $user->notify(new XpLevelUpNotification(
                    $after['level']['label'],
                    (int) $after['total_xp'],
                    "xp_level:{$afterLevel}:user:{$user->id}"
                ));
            }
        }

        return $created;
    }

    public function adjust(User $user, int $points, string $reason, User $admin, ?int $reversesTransactionId = null): XpTransaction
    {
        $sourceKey = $reversesTransactionId
            ? "reversal:{$reversesTransactionId}:user:{$user->id}"
            : 'manual:' . Str::uuid()->toString();

        $tx = DB::transaction(fn () => XpTransaction::create([
            'user_id' => $user->id,
            'xp_rule_id' => null,
            'points' => $points,
            'source_type' => $reversesTransactionId ? 'reversal' : 'manual_adjustment',
            'source_id' => (string) ($reversesTransactionId ?? $admin->id),
            'source_key' => $sourceKey,
            'period_key' => now()->format('Y-m'),
            'reason' => trim($reason),
            'awarded_by' => $admin->id,
            'reverses_transaction_id' => $reversesTransactionId,
            'created_at' => now(),
        ]));

        $this->forgetCache($user->id);

        AuditLogger::record('xp_adjusted', 'gamification.xp', $tx->id, null, [
            'target_user_id' => $user->id,
            'points' => $points,
            'reason' => trim($reason),
            'reverses_transaction_id' => $reversesTransactionId,
        ]);

        return $tx;
    }

    public function forgetCache(int $userId): void
    {
        Cache::forget($this->cacheKey($userId));
    }

    private function cacheKey(int $userId): string
    {
        return "gamification.xp_summary.{$userId}";
    }
}
