<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Model;

/**
 * Addresses and numbers that must never be contacted by a campaign again.
 *
 * Keyed by lowercased address (or normalised digits) rather than by lead, so an
 * opt-out survives the lead being deleted and re-imported from a fresh CSV under
 * a different name. One row per channel: saying STOP on WhatsApp does not silence
 * a customer's invoices, and a bounced mailbox does not block their number.
 */
class MarketingSuppression extends Model
{
    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_WHATSAPP = 'whatsapp';

    public const REASON_UNSUBSCRIBED = 'unsubscribed';

    public const REASON_BOUNCED = 'bounced';

    public const REASON_MANUAL = 'manual';

    public const REASON_COMPLAINT = 'complaint';

    public const REASONS = [
        self::REASON_UNSUBSCRIBED,
        self::REASON_BOUNCED,
        self::REASON_MANUAL,
        self::REASON_COMPLAINT,
    ];

    protected $fillable = ['email', 'phone', 'channel', 'reason', 'lead_id', 'created_by', 'notes'];

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /**
     * The one column the screens show: a number for a WhatsApp row, an address
     * for a mail row. Reading `email` on a phone row would print an empty cell,
     * which is exactly how an opt-out gets mistaken for a data-entry mistake.
     */
    public function getContactAttribute(): ?string
    {
        return $this->channel === self::CHANNEL_WHATSAPP ? $this->phone : $this->email;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public static function normalise(string $email): string
    {
        return strtolower(trim($email));
    }

    public static function isSuppressed(?string $email): bool
    {
        $email = $email === null ? '' : self::normalise($email);

        return $email !== '' && static::query()
            ->where('channel', self::CHANNEL_EMAIL)
            ->where('email', $email)
            ->exists();
    }

    /**
     * Digits are keyed through the one normalisation rule the gateway uses, so a
     * lead stored as "+91 98765-43210" is suppressed by the same row as one
     * stored as "919876543210".
     */
    public static function isPhoneSuppressed(?string $phone): bool
    {
        $digits = \App\Support\WaPhone::normalize($phone);

        return $digits !== null && static::query()
            ->where('channel', self::CHANNEL_WHATSAPP)
            ->where('phone', $digits)
            ->exists();
    }

    public static function suppressPhone(
        string $phone,
        string $reason = self::REASON_UNSUBSCRIBED,
        ?int $leadId = null,
        ?int $userId = null,
        ?string $notes = null,
    ): ?self {
        $digits = \App\Support\WaPhone::normalize($phone);

        if ($digits === null) {
            return null;
        }

        $row = static::query()->firstOrNew(['channel' => self::CHANNEL_WHATSAPP, 'phone' => $digits]);
        $row->reason = $row->exists ? $row->reason : $reason;
        $row->lead_id = $row->lead_id ?? $leadId;
        $row->notes = $notes ?? $row->notes;

        if (! $row->exists) {
            $row->created_by = $userId;
        }

        $row->save();

        return $row;
    }

    /**
     * Idempotent by design: an unsubscribe link gets clicked twice, and a retry
     * loop can hand the same bounced address back repeatedly.
     */
    public static function suppress(
        string $email,
        string $reason = self::REASON_UNSUBSCRIBED,
        ?int $leadId = null,
        ?int $userId = null,
        ?string $notes = null,
    ): self {
        $email = self::normalise($email);

        $row = static::query()->firstOrNew(['channel' => self::CHANNEL_EMAIL, 'email' => $email]);
        $row->reason = $row->exists ? $row->reason : $reason;
        $row->lead_id = $row->lead_id ?? $leadId;
        $row->notes = $notes ?? $row->notes;

        // Only a fresh action from a person rewrites the who/when; a duplicate
        // click must not relabel a bounce as an unsubscribe.
        if (! $row->exists) {
            $row->created_by = $userId;
        }

        $row->save();

        return $row;
    }

    public static function release(string $email): void
    {
        static::query()
            ->where('channel', self::CHANNEL_EMAIL)
            ->where('email', self::normalise($email))
            ->delete();
    }

    public function scopeSearch(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        // One box for both kinds of row: a manager searching a number must not
        // have to know which column that number is stored in.
        return $query->where(fn (Builder $w) => $w
            ->where('email', 'like', '%'.$term.'%')
            ->orWhere('phone', 'like', '%'.$term.'%'));
    }
}
