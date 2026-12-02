<?php

namespace App\Gamification\Frames\Services;

use App\Gamification\Frames\Models\AvatarFrame;
use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use App\Models\User;
use Illuminate\Support\Facades\Cache;

class FrameDisplayResolver
{
    public function resolve(User $user, ?User $viewer = null): array
    {
        $cacheKey = "gamification.display.{$user->id}.{$this->viewerKey($user, $viewer)}";
        $seconds = (int) config('gamification.ranking.cache_seconds', 300);

        if (app()->environment('testing') || $seconds <= 0) {
            return $this->resolveFresh($user, $viewer);
        }

        return Cache::remember($cacheKey, $seconds, fn () => $this->resolveFresh($user, $viewer));
    }

    /**
     * Resolution for a list — leaderboards, team rosters, task assignees.
     *
     * Deliberately uncached: three batched queries beat forty file-cache round
     * trips, and a grid that mixes cached and fresh rows shows two people the
     * same frame at different rarities.
     *
     * @param  iterable<User>  $users
     * @return array<int, array> keyed by user id
     */
    public function resolveMany(iterable $users, ?User $viewer = null): array
    {
        $users = collect($users)
            ->filter(fn ($user) => $user instanceof User)
            ->unique(fn (User $user) => (int) $user->id)
            ->values();

        if ($users->isEmpty()) {
            return [];
        }

        $unlocks = EmployeeUnlockedFrame::query()
            ->with('frame')
            ->whereIn('user_id', $users->pluck('id'))
            ->get()
            ->groupBy('user_id');

        $frameIds = $unlocks->flatten()->pluck('avatar_frame_id')
            ->merge($users->pluck('equipped_avatar_frame_id')->filter())
            ->unique()
            ->values();

        $frames = AvatarFrame::query()->whereIn('id', $frameIds)->get()->keyBy('id');
        $default = AvatarFrame::query()->where('is_default', true)->active()->first();

        foreach ($users as $user) {
            $user->setRelation('frameUnlocks', $unlocks->get($user->id, collect()));
            $user->setRelation(
                'equippedFrame',
                $user->equipped_avatar_frame_id ? $frames->get((int) $user->equipped_avatar_frame_id) : null
            );
        }

        return $users
            ->map(fn (User $user) => $this->resolveFresh($user, $viewer, $default))
            ->keyBy(fn (array $display, int $index) => (int) $users[$index]->id)
            ->all();
    }

    public function forget(User $user): void
    {
        foreach (['owner', 'admin', 'public'] as $viewer) {
            Cache::forget("gamification.display.{$user->id}.{$viewer}");
        }
    }

    protected function resolveFresh(User $user, ?User $viewer, ?AvatarFrame $default = null): array
    {
        $user->loadMissing(['equippedFrame', 'frameUnlocks.frame']);
        $unlocks = $user->frameUnlocks;
        $default = $default ?? AvatarFrame::query()->where('is_default', true)->active()->first();
        $equipped = null;

        if ($user->equipped_avatar_frame_id) {
            $candidate = $unlocks->first(function (EmployeeUnlockedFrame $unlock) use ($user, $viewer) {
                return (int) $unlock->avatar_frame_id === (int) $user->equipped_avatar_frame_id
                    && $unlock->is_permanent
                    && $unlock->isActive()
                    && $unlock->frame?->is_active
                    && $unlock->frame?->isAvailable()
                    && $this->isVisible($unlock->frame, $user, $viewer);
            });

            if ($candidate) {
                $equipped = $candidate;
            }
        }

        $frame = $equipped?->frame ?? $default;
        $overlays = $unlocks
            ->filter(fn (EmployeeUnlockedFrame $unlock) => ! $unlock->is_permanent
                && $unlock->isActive()
                && $unlock->frame?->is_active
                && $unlock->frame?->category === 'recognition')
            ->filter(function (EmployeeUnlockedFrame $unlock) use ($user, $viewer) {
                return $unlock->frame && $this->isVisible($unlock->frame, $user, $viewer);
            })
            ->sort(function (EmployeeUnlockedFrame $a, EmployeeUnlockedFrame $b) {
                $priority = (array) config('gamification.recognition_priority', []);

                return ($priority[$this->recognitionType($b)] ?? 0) <=> ($priority[$this->recognitionType($a)] ?? 0)
                    ?: $b->unlocked_at->getTimestamp() <=> $a->unlocked_at->getTimestamp();
            })
            ->values();

        $primary = $overlays->first();
        $displayFrame = $primary?->frame ?? $frame;
        $colors = $displayFrame?->colors() ?? $this->defaultColors();
        $effects = $displayFrame?->effects() ?? ['static'];
        $title = $displayFrame?->name ?? 'Iron';
        $rarity = $displayFrame?->rarity ?? 'iron';
        $rarityLabel = $displayFrame?->rarityLabel() ?? 'Iron';
        $initials = $this->initials($user->name);
        $label = $user->name . ', ' . $rarityLabel . ' frame';
        if ($primary?->frame) {
            $label .= ', ' . $primary->frame->name . ' recognition';
        }

        return [
            'avatar_url' => $user->avatar_url,
            'initials' => $initials,
            'name' => $user->name,
            'frame' => $frame,
            'equipped_unlock' => $equipped,
            'overlays' => $overlays,
            'primary_overlay' => $primary,
            'display_frame' => $displayFrame,
            'display_title' => $title,
            'rarity' => $rarity,
            'rarity_label' => $rarityLabel,
            'colors' => $colors,
            'effects' => $effects,
            'visual_preset' => $displayFrame?->visual_preset ?? 'iron',
            'asset_path' => $displayFrame?->asset_path,
            'is_fallback' => $equipped === null,
            'accessibility_label' => $label,
        ];
    }

    protected function viewerKey(User $user, ?User $viewer): string
    {
        return $viewer === null
            ? 'public'
            : ((int) $viewer->id === (int) $user->id ? 'owner' : ($viewer->isAdmin() ? 'admin' : 'public'));
    }

    protected function isVisible(AvatarFrame $frame, User $owner, ?User $viewer): bool
    {
        // The column stores the key ('public'), not the label — comparing against the
        // label would hide every frame from colleagues, which is the whole point.
        if ($frame->visibility === 'public') {
            return true;
        }

        if ($viewer === null) {
            return false;
        }

        if ((int) $viewer->id === (int) $owner->id || $viewer->isAdmin()) {
            return true;
        }

        return false;
    }

    protected function recognitionType(EmployeeUnlockedFrame $unlock): string
    {
        return (string) ($unlock->metadata['recognition_type']
            ?? $unlock->frame?->unlock_conditions['types'][0]
            ?? '');
    }

    protected function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $initials = '';
        foreach (array_slice($parts, 0, 2) as $part) {
            $initials .= function_exists('mb_substr') ? mb_substr($part, 0, 1) : substr($part, 0, 1);
        }

        return strtoupper($initials ?: 'U');
    }

    protected function defaultColors(): array
    {
        $color = (string) config('gamification.rarity_colors.iron', '#8B95A5');

        return ['primary' => $color, 'secondary' => $color, 'glow' => $color];
    }
}
