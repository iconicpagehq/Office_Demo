<?php

namespace App\Gamification\Rankings\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PerformanceRanking extends Model
{
    use HasFactory;

    public const SCOPE_USER = 'user';
    public const SCOPE_DEPARTMENT = 'department';

    protected $fillable = [
        'period_id',
        'scope_type',
        'scope_key',
        'user_id',
        'metrics',
        'score',
        'rank',
        'previous_rank',
        'has_data',
        'ranking_key',
    ];

    protected function casts(): array
    {
        return [
            'metrics' => 'array',
            'score' => 'float',
            'rank' => 'integer',
            'previous_rank' => 'integer',
            'has_data' => 'boolean',
        ];
    }

    public function period(): BelongsTo
    {
        return $this->belongsTo(PerformancePeriod::class, 'period_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
