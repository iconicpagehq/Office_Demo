<?php

namespace App\Gamification\Achievements\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Achievement extends Model
{
    use HasFactory;

    protected $fillable = [
        'slug',
        'name',
        'description',
        'category',
        'rarity',
        'icon_path',
        'criteria',
        'rules_version',
        'is_active',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'criteria' => 'array',
            'rules_version' => 'integer',
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function unlocks(): HasMany
    {
        return $this->hasMany(EmployeeAchievement::class, 'achievement_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
