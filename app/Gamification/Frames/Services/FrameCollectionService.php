<?php

namespace App\Gamification\Frames\Services;

use App\Gamification\Achievements\Models\EmployeeAchievement;
use App\Gamification\Frames\Models\AvatarFrame;
use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Read model behind the frame collection screen.
 *
 * Status is derived, never stored: ownership lives in employee_unlocked_frames,
 * eligibility lives in the criteria, and a frame that is enabled for the first
 * time today should already appear as earned without any back-fill job.
 */
class FrameCollectionService
{
    public const STATUS_EQUIPPED = 'equipped';

    public const STATUS_UNLOCKED = 'unlocked';

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_LOCKED = 'locked';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_EVENT = 'event';

    public function __construct(
        private readonly FrameCriteriaEvaluator $criteria,
        private readonly FrameDisplayResolver $display,
    ) {
    }

    /**
     * @return array{rows: Collection<string, Collection>, stats: array, equipped: ?AvatarFrame}
     */
    public function build(User $user): array
    {
        $display = $this->display->resolve($user, $user);
        $unlocks = $user->frameUnlocks()->with('frame')->get()->groupBy('avatar_frame_id');
        // One evaluation pass for every frame; the evaluator caches its own context.
        $context = $this->criteria->context($user);

        $frames = AvatarFrame::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        $rows = $frames->map(function (AvatarFrame $frame) use ($user, $display, $unlocks, $context) {
            $owned = $unlocks->get($frame->id, collect());
            $active = $owned->first(fn (EmployeeUnlockedFrame $unlock) => $unlock->isActive());
            $isEquipped = $active !== null && (int) $user->equipped_avatar_frame_id === (int) $frame->id;

            $progress = $active || $frame->is_default
                ? null
                : $this->criteria->evaluate($user, (array) ($frame->unlock_conditions ?? []), $context + ['event_window' => $frame->isAvailable()]);

            return [
                'frame' => $frame,
                'unlock' => $active,
                'history' => $owned,
                'status' => $this->status($frame, $active, $owned, $isEquipped, $progress),
                'progress' => $progress,
                'is_equipped' => $isEquipped,
                'unlocked_at' => $active?->unlocked_at,
                'expires_at' => $active?->expires_at,
                'is_temporary' => $active !== null && ! $active->is_permanent,
                'grant_reason' => $active?->grant_reason,
            ];
        })->values();

        $rarityRank = (array) config('gamification.rarity_rank', []);
        $grouped = $rows
            ->groupBy(fn (array $row) => $this->group($row['frame']))
            ->map(fn (Collection $group) => $group
                ->sortBy([
                    fn (array $row) => $row['frame']->sort_order,
                    fn (array $row) => $rarityRank[$row['frame']->rarity] ?? 0,
                ])->values());

        $order = ['progression', 'achievement', 'career', 'recognition', 'event', 'other'];
        $grouped = $grouped->sortBy(fn ($group, $category) => array_search($category, $order, true) ?? count($order));

        $earnable = $rows->reject(fn (array $row) => $row['frame']->is_default);
        $ownedCount = $earnable->filter(fn (array $row) => in_array($row['status'], [self::STATUS_EQUIPPED, self::STATUS_UNLOCKED], true))->count();

        $best = $rows->filter(fn (array $row) => $row['unlock'] && $row['unlock']->is_permanent)
            ->sortByDesc(fn (array $row) => $rarityRank[$row['frame']->rarity] ?? 0)
            ->first();

        return [
            'rows' => $grouped,
            'stats' => [
                'owned' => $ownedCount,
                'total' => $earnable->count(),
                'completion' => $earnable->isEmpty() ? 0 : (int) round(($ownedCount / $earnable->count()) * 100),
                'best_rarity' => $best['frame']->rarityLabel() ?? 'Iron',
                'equipped' => $display['display_frame']?->name ?? 'Iron',
                'preview_frame' => $display['display_frame'] ?? $display['frame'],
                'rarity_label' => $display['rarity_label'] ?? 'Iron',
                'award' => $display['primary_overlay']?->frame?->name,
                'achievement_count' => EmployeeAchievement::query()
                    ->where('user_id', $user->id)
                    ->whereNull('revoked_at')
                    ->count(),
            ],
            'equipped' => $display['frame'],
        ];
    }

    /**
     * The short identity strip used on profile headers and directory cards.
     *
     * @return array<string, mixed>
     */
    public function summary(User $user): array
    {
        $display = $this->display->resolve($user, $user);
        $context = $this->criteria->context($user);
        $latest = $context['rankings']->first();

        $owned = EmployeeUnlockedFrame::query()
            ->where('user_id', $user->id)
            ->where('is_permanent', true)
            ->active()
            ->count();

        $total = AvatarFrame::query()->where('is_active', true)->where('is_default', false)->count();

        return [
            'display' => $display,
            'rarity_label' => $display['rarity_label'] ?? 'Iron',
            'frame_name' => $display['display_frame']?->name ?? 'Iron',
            'award' => $display['primary_overlay']?->frame?->name,
            'award_expires_at' => $display['primary_overlay']?->expires_at,
            'rank' => $latest?->rank,
            'previous_rank' => $latest?->previous_rank,
            'score' => $latest?->score,
            'period_key' => $latest?->period?->period_key,
            'period_type' => $latest?->period?->type,
            'achievement_count' => (int) $context['achievement_count'],
            'owned_count' => $owned,
            'total_count' => $total,
        ];
    }

    protected function status(
        AvatarFrame $frame,
        ?EmployeeUnlockedFrame $active,
        Collection $owned,
        bool $isEquipped,
        ?array $progress,
    ): string {
        if ($isEquipped) {
            return self::STATUS_EQUIPPED;
        }

        if ($active) {
            return self::STATUS_UNLOCKED;
        }

        if ($frame->unlock_type === 'event' || $frame->category === 'event') {
            return self::STATUS_EVENT;
        }

        if ($owned->isNotEmpty()) {
            return self::STATUS_EXPIRED;
        }

        if (($progress['eligible'] ?? false) && $frame->isAvailable()) {
            return self::STATUS_AVAILABLE;
        }

        return self::STATUS_LOCKED;
    }

    protected function group(AvatarFrame $frame): string
    {
        return match ($frame->category) {
            'progression', 'achievement', 'career', 'recognition', 'event' => $frame->category,
            default => $frame->is_default ? 'progression' : 'other',
        };
    }
}
