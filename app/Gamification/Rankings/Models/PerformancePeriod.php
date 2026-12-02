<?php

namespace App\Gamification\Rankings\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PerformancePeriod extends Model
{
    use HasFactory;

    public const TYPE_MONTHLY = 'monthly';
    public const TYPE_QUARTERLY = 'quarterly';
    public const TYPE_YEARLY = 'yearly';

    public const STATUS_DRAFT = 'draft';
    public const STATUS_FINALIZED = 'finalized';
    public const STATUS_PUBLISHED = 'published';
    public const STATUS_CORRECTED = 'corrected';

    protected $fillable = [
        'type',
        'period_key',
        'starts_at',
        'ends_at',
        'status',
        'rules_version',
        'minimum_verified_tasks',
        'finalized_at',
        'finalized_by',
        'published_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'rules_version' => 'integer',
            'minimum_verified_tasks' => 'integer',
            'finalized_at' => 'datetime',
            'published_at' => 'datetime',
        ];
    }

    public function rankings(): HasMany
    {
        return $this->hasMany(PerformanceRanking::class, 'period_id');
    }

    public function finalizer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'finalized_by');
    }

    public function isPublished(): bool
    {
        return in_array($this->status, [self::STATUS_FINALIZED, self::STATUS_PUBLISHED], true);
    }
}
