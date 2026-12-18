<?php

namespace App\Gamification\Points\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class XpTransaction extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'xp_rule_id',
        'points',
        'source_type',
        'source_id',
        'source_key',
        'period_key',
        'reason',
        'awarded_by',
        'reverses_transaction_id',
        'metadata',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'points' => 'integer',
            'metadata' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function rule(): BelongsTo
    {
        return $this->belongsTo(XpRule::class, 'xp_rule_id');
    }

    public function awarder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'awarded_by');
    }
}
