<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClientProfile extends Model
{
    protected $fillable = [
        'user_id',
        'phone',
        'designation',
        'business_type',
        'company_name',
        'website',
        'gst_number',
        'address',
        'city',
        'state',
        'postal_code',
        'country',
        'billing_name',
        'billing_email',
        'billing_phone',
        'preferred_contact',
        'notes',
        'current_step',
        'questionnaire',
        'completed_at',
    ];

    protected $casts = [
        'current_step' => 'integer',
        'questionnaire' => 'array',
        'completed_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isComplete(): bool
    {
        return $this->completed_at !== null;
    }
}
