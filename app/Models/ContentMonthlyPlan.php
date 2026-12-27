<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ContentMonthlyPlan extends Model
{
    public const SENT = 'sent';
    public const CHANGES_REQUESTED = 'changes_requested';
    public const APPROVED = 'approved';

    protected $fillable = [
        'brand_id', 'client_id', 'month', 'status', 'sent_at', 'sent_by',
        'decided_at', 'decided_by', 'client_note',
    ];

    protected $casts = [
        'month'      => 'date',
        'sent_at'    => 'datetime',
        'decided_at' => 'datetime',
    ];

    public function brand(): BelongsTo
    {
        return $this->belongsTo(Brand::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'client_id');
    }

    public function posts(): HasMany
    {
        return $this->hasMany(ContentPost::class, 'monthly_plan_id');
    }
}
