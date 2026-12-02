<?php

namespace App\Gamification\Frames\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmployeeUnlockedFrame extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'avatar_frame_id',
        'unlock_key',
        'permanent_key',
        'unlock_source',
        'source_type',
        'source_id',
        'period_key',
        'is_permanent',
        'unlocked_at',
        'expires_at',
        'revoked_at',
        'revoked_by',
        'revocation_reason',
        'grant_reason',
        'rules_version',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'is_permanent' => 'boolean',
            'unlocked_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'rules_version' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function frame(): BelongsTo
    {
        return $this->belongsTo(AvatarFrame::class, 'avatar_frame_id');
    }

    public function revoker(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revoked_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null
            && ($this->expires_at === null || $this->expires_at->gt(now()));
    }
}
