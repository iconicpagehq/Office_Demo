<?php

namespace App\Gamification\Frames\Models;

use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AvatarFrame extends Model
{
    use HasFactory;

    public const RARITIES = [
        'iron' => 'Iron',
        'bronze' => 'Bronze',
        'silver' => 'Silver',
        'gold' => 'Gold',
        'platinum' => 'Platinum',
        'diamond' => 'Diamond',
        'legendary' => 'Legendary',
    ];

    public const CATEGORIES = [
        'progression' => 'Progression',
        'achievement' => 'Achievement',
        'career' => 'Career',
        'event' => 'Event',
        'recognition' => 'Recognition',
    ];

    public const VISIBILITIES = [
        'public' => 'Public',
        'owner_only' => 'Owner only',
        'admin_only' => 'Admin only',
    ];

    protected $fillable = [
        'name',
        'slug',
        'description',
        'rarity',
        'category',
        'asset_path',
        'visual_preset',
        'color_config',
        'effect_config',
        'unlock_type',
        'unlock_conditions',
        'rules_version',
        'is_permanent',
        'is_default',
        'duration_days',
        'starts_at',
        'expires_at',
        'visibility',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'color_config' => 'array',
            'effect_config' => 'array',
            'unlock_conditions' => 'array',
            'rules_version' => 'integer',
            'is_permanent' => 'boolean',
            'is_default' => 'boolean',
            'duration_days' => 'integer',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function unlocks(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(EmployeeUnlockedFrame::class, 'avatar_frame_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeAvailable(Builder $query): Builder
    {
        $now = now();

        return $query->active()
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', $now));
    }

    public function isAvailable(): bool
    {
        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->lte(now()))
            && ($this->expires_at === null || $this->expires_at->gt(now()));
    }

    public function rarityLabel(): string
    {
        return self::RARITIES[$this->rarity] ?? ucfirst((string) $this->rarity);
    }

    public function rarityColor(): string
    {
        return $this->colors()['primary'];
    }

    public function colors(): array
    {
        $palette = (array) config('gamification.rarity_colors', []);
        $fallback = (string) ($palette[$this->rarity] ?? '#8B95A5');
        $config = (array) $this->color_config;

        // These strings are typed by an administrator and end up inside a style
        // attribute, so anything that is not a plain hex colour falls back.
        $clean = fn ($key) => self::isHexColor($config[$key] ?? null) ? (string) $config[$key] : $fallback;

        return [
            'primary' => $clean('primary'),
            'secondary' => $clean('secondary'),
            'glow' => $clean('glow'),
        ];
    }

    public static function isHexColor(mixed $value): bool
    {
        return is_string($value) && preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', trim($value)) === 1;
    }

    public function effects(): array
    {
        $allowed = (array) config('gamification.effects', ['static']);

        return array_values(array_intersect(
            (array) ($this->effect_config ?? []),
            $allowed
        )) ?: ['static'];
    }

    public function isPermanent(): bool
    {
        return $this->is_permanent;
    }
}
