<?php

namespace App\Gamification\Achievements\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeAchievement extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'achievement_id',
        'unlock_key',
        'source_type',
        'source_id',
        'unlocked_at',
        'revoked_at',
        'revocation_reason',
        'rules_version',
    ];

    protected function casts(): array
    {
        return [
            'unlocked_at' => 'datetime',
            'revoked_at' => 'datetime',
            'rules_version' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function achievement(): BelongsTo
    {
        return $this->belongsTo(Achievement::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }
}
