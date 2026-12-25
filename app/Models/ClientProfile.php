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
        'cooldown_until',
        'portal_approved_at',
        'portal_approved_by',
    ];

    protected $casts = [
        'current_step' => 'integer',
        'questionnaire' => 'array',
        'completed_at' => 'datetime',
        'cooldown_until' => 'datetime',
        'portal_approved_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isComplete(): bool
    {
        return $this->completed_at !== null;
    }

    public function isInCooldown(): bool
    {
        return $this->completed_at !== null
            && $this->portal_approved_at === null
            && $this->cooldown_until !== null
            && $this->cooldown_until->isFuture();
    }

    public function cooldownEndsAt(): ?\Carbon\Carbon
    {
        return $this->isInCooldown() ? $this->cooldown_until : null;
    }

    public function canAccessPortal(): bool
    {
        return $this->isComplete() && ! $this->isInCooldown();
    }
}
