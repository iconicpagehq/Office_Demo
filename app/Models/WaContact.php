<?php

namespace App\Models;

use App\Support\WaPhone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * The WhatsApp-side identity of a phone number.
 *
 * Deliberately not merged into Lead: a number can message the office without
 * ever becoming a lead, one lead can be reached on two numbers, and an opt-out
 * has to outlive the record it came from.
 */
class WaContact extends Model
{
    protected $fillable = [
        'phone',
        'jid',
        'push_name',
        'saved_name',
        'company',
        'email',
        'tags_hint',
        'opted_out_at',
        'opt_out_reason',
        'lead_id',
        'customer_id',
        'first_seen_at',
        'last_seen_at',
    ];

    protected $casts = [
        'tags_hint' => 'array',
        'opted_out_at' => 'datetime',
        'first_seen_at' => 'datetime',
        'last_seen_at' => 'datetime',
    ];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(WaConversation::class, 'contact_id');
    }

    /**
     * Find or create by normalised digits. Returns null for a number that is not
     * usable, so a caller cannot build a contact out of garbage off the wire.
     */
    public static function resolve(?string $rawPhone, array $attributes = []): ?self
    {
        $digits = WaPhone::normalize($rawPhone);

        if ($digits === null) {
            return null;
        }

        $contact = static::query()->where('phone', $digits)->first();

        if ($contact === null) {
            $contact = static::query()->create(array_merge([
                'phone' => $digits,
                'first_seen_at' => now(),
            ], array_filter([
                'jid' => $attributes['jid'] ?? null,
                'push_name' => $attributes['push_name'] ?? null,
            ], static fn ($value) => $value !== null)));
        }

        return $contact;
    }

    /**
     * WhatsApp's own announcement of who is writing. Overwritten on purpose — it
     * is the freshest name available and the CRM's own label sits beside it.
     */
    public function recordSeen(?string $pushName, ?string $jid = null): void
    {
        $changes = ['last_seen_at' => now()];

        if ($pushName !== null && $pushName !== '' && $pushName !== $this->push_name) {
            $changes['push_name'] = Str::limit($pushName, 120, '');
        }

        if ($jid !== null && $jid !== '' && $jid !== $this->jid) {
            $changes['jid'] = $jid;
        }

        $this->forceFill($changes)->save();
    }

    public function isOptedOut(): bool
    {
        return $this->opted_out_at !== null;
    }

    public function noteOptOut(string $reason): void
    {
        if ($this->isOptedOut()) {
            return;
        }

        $this->forceFill([
            'opted_out_at' => now(),
            'opt_out_reason' => Str::limit($reason, 180, ''),
        ])->save();
    }

    public function displayName(): string
    {
        return (string) ($this->saved_name ?: $this->push_name ?: $this->lead?->name ?: $this->phone);
    }
}
