<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinanceMonthlyEntry extends Model
{
    protected $fillable = [
        'month',
        'mrr',
        'manual_work_booked',
        'notes',
        'updated_by',
    ];

    protected $casts = [
        'mrr' => 'decimal:2',
        'manual_work_booked' => 'decimal:2',
    ];

    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
