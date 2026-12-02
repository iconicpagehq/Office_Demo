<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One contact inside one WhatsApp campaign, and the row that makes the send
 * resumable: pausing leaves the pending rows alone, cancelling marks them, and a
 * crash mid-run can be reconciled from the database instead of a log file.
 */
class WaCampaignRecipient extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_SENDING = 'sending';
    public const STATUS_SENT = 'sent';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SKIPPED = 'skipped';
    public const STATUS_CANCELLED = 'cancelled';

    public const SKIP_INVALID_NUMBER = 'invalid_number';
    public const SKIP_OPTED_OUT = 'opted_out';
    public const SKIP_DUPLICATE = 'duplicate';
    public const SKIP_OUT_OF_SCOPE = 'out_of_scope';
    public const SKIP_DAILY_CAP = 'daily_cap';

    public const SKIP_REASONS = [
        self::SKIP_INVALID_NUMBER => 'No usable WhatsApp number',
        self::SKIP_OPTED_OUT => 'Contact opted out',
        self::SKIP_DUPLICATE => 'Already messaged in this campaign',
        self::SKIP_OUT_OF_SCOPE => 'Lead is outside your data scope',
        self::SKIP_DAILY_CAP => 'Campaign daily limit reached',
    ];

    protected $fillable = [
        'wa_campaign_id',
        'lead_id',
        'phone',
        'name',
        'status',
        'skip_reason',
        'error',
        'attempts',
        'wa_message_id',
        'queued_at',
        'sent_at',
    ];

    protected $casts = [
        'queued_at' => 'datetime',
        'sent_at' => 'datetime',
        'attempts' => 'integer',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(WaCampaign::class, 'wa_campaign_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(WaMessage::class, 'wa_message_id');
    }

    /**
     * Claim a bounded batch of pending rows for one campaign.
     *
     * Short transaction with a row lock, the same shape the email dispatcher
     * uses: two ticks must not pick the same contact, and the lock must not be
     * held across the network hop to WhatsApp.
     *
     * @return list<self>
     */
    public static function claim(int $campaignId, int $limit): array
    {
        if ($limit < 1) {
            return [];
        }

        return self::query()
            ->where('wa_campaign_id', $campaignId)
            ->where('status', self::STATUS_PENDING)
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->all();
    }

    /**
     * The send was accepted for delivery, not delivered.
     *
     * Status stays `sending` until the message row itself reports out: on this
     * box a queue worker is not always running, so a campaign that marked rows
     * `sent` at hand-off would be reporting messages nobody has sent yet.
     */
    public function markQueued(WaMessage $message): void
    {
        $this->forceFill([
            'status' => self::STATUS_SENDING,
            'wa_message_id' => $message->id,
            'queued_at' => now(),
            'sent_at' => $message->sent_at,
            'attempts' => $this->attempts + 1,
            'skip_reason' => null,
            'error' => null,
        ])->save();
    }

    /**
     * Fold the message log back into the campaign report.
     *
     * A derived read of wa_messages rather than a new write path from the job:
     * the message row is already the truth about delivery, and one source of it
     * means the campaign cannot disagree with the thread.
     *
     * @return int how many rows moved
     */
    public static function reconcile(int $campaignId): int
    {
        $moved = 0;

        $rows = self::query()
            ->where('wa_campaign_id', $campaignId)
            ->where('status', self::STATUS_SENDING)
            ->whereNotNull('wa_message_id')
            ->with('message')
            ->get();

        foreach ($rows as $row) {
            $message = $row->message;

            if ($message === null) {
                $row->markFailed('The queued message is no longer on record.');
                $moved++;

                continue;
            }

            if (in_array($message->status, [WaMessage::STATUS_SENT, WaMessage::STATUS_DELIVERED, WaMessage::STATUS_READ], true)) {
                $row->forceFill([
                    'status' => self::STATUS_SENT,
                    'sent_at' => $message->sent_at ?: $message->updated_at,
                ])->save();
                $moved++;

                continue;
            }

            if ($message->status === WaMessage::STATUS_FAILED) {
                $row->markFailed((string) ($message->error ?: 'WhatsApp rejected the message.'));
                $moved++;
            }
        }

        return $moved;
    }

    public function markFailed(string $error): void
    {
        $this->forceFill([
            'status' => self::STATUS_FAILED,
            'error' => \Illuminate\Support\Str::limit($error, 300, ''),
            'attempts' => $this->attempts + 1,
        ])->save();
    }

    public function markSkipped(string $reason): void
    {
        $this->forceFill([
            'status' => self::STATUS_SKIPPED,
            'skip_reason' => $reason,
        ])->save();
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING);
    }
}
