<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class QuickNote extends Model
{
    protected $fillable = [
        'user_id',
        'lead_id',
        'note',
        'remind_at',
        'done_at',
        'reminded_5m_at',
        'reminded_due_at',
    ];

    protected $casts = [
        'remind_at' => 'datetime',
        'done_at' => 'datetime',
        'reminded_5m_at' => 'datetime',
        'reminded_due_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }
}
