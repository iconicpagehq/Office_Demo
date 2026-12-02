<?php

namespace App\Gamification\Recognition\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecognitionAward extends Model
{
    use HasFactory;

    public const TYPE_MONTHLY_CHAMPION = 'monthly_champion';
    public const TYPE_QUARTERLY_CHAMPION = 'quarterly_champion';
    public const TYPE_TOP_3 = 'top_3';
    public const TYPE_RISING_STAR = 'rising_star';
    public const TYPE_TEAM_CHAMPION = 'team_champion';
    public const TYPE_EMPLOYEE_OF_YEAR = 'employee_of_year';
    public const TYPE_EVENT = 'event';

    public const STATUS_RECOMMENDED = 'recommended';
    public const STATUS_APPROVED = 'approved';
    public const STATUS_AWARDED = 'awarded';
    public const STATUS_REJECTED = 'rejected';
    public const STATUS_REVOKED = 'revoked';

    protected $fillable = [
        'award_key',
        'user_id',
        'type',
        'period_id',
        'rank',
        'status',
        'recommended_by',
        'recommended_at',
        'approved_by',
        'approved_at',
        'awarded_by',
        'awarded_at',
        'reason',
        'source_type',
        'source_id',
        'starts_at',
        'expires_at',
        'revoked_at',
        'revocation_reason',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'rank' => 'integer',
            'recommended_at' => 'datetime',
            'approved_at' => 'datetime',
            'awarded_at' => 'datetime',
            'starts_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(\App\Gamification\Rankings\Models\PerformancePeriod::class, 'period_id');
    }

    public function recommender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recommended_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_AWARDED)
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }
}
