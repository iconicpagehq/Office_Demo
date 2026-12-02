<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One recipient of one send — the work queue and the delivery log in one row.
 *
 * Everything the send engine needs to be restartable lives here: the status,
 * the attempt count, and when it may be tried again. That is what replaces a
 * long-running queue worker on Hostinger shared hosting.
 */
class MarketingCampaignRecipient extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_CANCELLED = 'cancelled';

    /** Address failed validation before the row could be mailed. */
    public const SKIP_INVALID_EMAIL = 'invalid_email';

    /** The address is on the suppression list. */
    public const SKIP_SUPPRESSED = 'suppressed';

    /** Same address appeared twice in one selection. */
    public const SKIP_DUPLICATE = 'duplicate';

    /** Already mailed with this template inside the cooldown window. */
    public const SKIP_COOLDOWN = 'cooldown';

    /** The lead is outside the caller's data scope. */
    public const SKIP_OUT_OF_SCOPE = 'out_of_scope';

    /** The sender's daily cap was reached. */
    public const SKIP_DAILY_CAP = 'daily_cap';

    /** A per-lead ceiling across all templates was reached. */
    public const SKIP_LEAD_CAP = 'lead_cap';

    /** The transport rejected the address permanently. */
    public const SKIP_BOUNCED = 'bounced';

    protected $fillable = [
        'marketing_campaign_id',
        'marketing_template_id',
        'lead_id',
        'lead_followup_id',
        'email',
        'name',
        'merge_payload',
        'status',
        'skip_reason',
        'attempts',
        'next_attempt_at',
        'error_message',
        'unsubscribe_token',
        'click_token',
        'tracking_links',
        'sent_at',
        'opened_at',
        'clicked_at',
        'failed_at',
    ];

    protected $casts = [
        'merge_payload' => 'array',
        'tracking_links' => 'array',
        'attempts' => 'integer',
        'next_attempt_at' => 'datetime',
        'sent_at' => 'datetime',
        'opened_at' => 'datetime',
        'clicked_at' => 'datetime',
        'failed_at' => 'datetime',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(MarketingCampaign::class, 'marketing_campaign_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(MarketingTemplate::class, 'marketing_template_id');
    }

    public function followup(): BelongsTo
    {
        return $this->belongsTo(LeadFollowup::class, 'lead_followup_id');
    }

    /**
     * Every address comparison goes through this. MySQL's default collation is
     * case-insensitive, but the dedupe, the suppression check and the segment
     * rules also run in PHP, where 'A@x.com' and 'a@x.com' are different strings.
     */
    public static function lower(?string $email): string
    {
        return strtolower(trim((string) $email));
    }

    /**
     * A skipped row is a correct decision, not a failure, so each reason needs
     * the words that make it look that way. One map for every screen that shows
     * a tally, because two lists of the same reasons drift apart and then the
     * dashboard and the campaign disagree about what happened.
     *
     * @var array<string, string>
     */
    public const SKIP_REASON_WORDS = [
        self::SKIP_COOLDOWN => 'Already mailed with this template recently',
        self::SKIP_SUPPRESSED => 'On the do-not-mail list',
        self::SKIP_DUPLICATE => 'Listed twice in one selection',
        self::SKIP_OUT_OF_SCOPE => 'Not your lead',
        self::SKIP_DAILY_CAP => 'Your daily sending allowance ran out',
        self::SKIP_LEAD_CAP => 'That lead hit its own ceiling',
        self::SKIP_INVALID_EMAIL => 'Address failed validation',
        self::SKIP_BOUNCED => 'Mailbox rejected the address',
    ];

    public static function skipReasonWords(?string $reason): string
    {
        if ($reason === null || $reason === '') {
            return '';
        }

        return self::SKIP_REASON_WORDS[$reason] ?? ucwords(str_replace('_', ' ', $reason));
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING)
            ->where(fn (Builder $w) => $w->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()));
    }

    public function scopeSent(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SENT);
    }

    /**
     * Rows belonging to a campaign cron is actually allowed to mail.
     *
     * Without this, `paused` is a colour on a list: the status would be written
     * and then ignored, because a pending row of a paused campaign is still a
     * due row. Every claim goes through here so pause, draft and scheduled all
     * mean the same thing to the tick as they do to the screen.
     */
    public function scopeOfRunningCampaigns(Builder $query): Builder
    {
        // Untyped on purpose: whereIn() hands the closure the base query
        // builder, not the Eloquent one (same reason as the dashboard's bound
        // subquery).
        return $query->whereIn('marketing_campaign_id', function ($sub): void {
            $sub->select('id')->from('marketing_campaigns')
                ->where('status', MarketingCampaign::STATUS_SENDING);
        });
    }

    /**
     * Rows a crashed or killed tick left in `sending`.
     */
    public function scopeStaleSending(Builder $query, int $minutes = 15): Builder
    {
        return $query->where('status', self::STATUS_SENDING)
            ->where('updated_at', '<', now()->subMinutes($minutes));
    }

    /**
     * Claim up to $limit due rows for one send tick, atomically.
     *
     * The claim happens inside its own short transaction with a row lock and is
     * committed before anything is mailed: holding a lock across an SMTP
     * handshake is how a slow mailbox turns into a dead cron tick.
     *
     * @param  list<int>  $campaignIds
     * @return list<self>
     */
    public static function claim(int $limit, array $campaignIds = []): array
    {
        if ($limit <= 0) {
            return [];
        }

        $ids = DB::transaction(function () use ($limit, $campaignIds) {
            $query = static::query()->due()->ofRunningCampaigns();

            if ($campaignIds !== []) {
                $query->whereIn('marketing_campaign_id', $campaignIds);
            }

            $claimed = $query->orderBy('id')
                ->limit($limit)
                ->lockForUpdate()
                ->pluck('id')
                ->all();

            if ($claimed === []) {
                return [];
            }

            static::query()
                ->whereIn('id', $claimed)
                ->where('status', self::STATUS_PENDING)
                ->update(['status' => self::STATUS_SENDING, 'updated_at' => now()]);

            return $claimed;
        });

        return static::query()
            ->whereIn('id', $ids)
            ->where('status', self::STATUS_SENDING)
            ->with(['lead', 'campaign', 'template'])
            ->orderBy('id')
            ->get()
            ->all();
    }

    public function markSkipped(string $reason, ?string $message = null): self
    {
        $this->forceFill([
            'status' => self::STATUS_SKIPPED,
            'skip_reason' => $reason,
            'error_message' => $message,
        ])->save();

        return $this;
    }

    public function markSent(): self
    {
        $this->forceFill([
            'status' => self::STATUS_SENT,
            'sent_at' => now(),
            'skip_reason' => null,
            'error_message' => null,
            'unsubscribe_token' => $this->unsubscribe_token ?? Str::random(48),
        ])->save();

        return $this;
    }

    /**
     * Terminal failure. A permanent SMTP rejection also suppresses the address,
     * so the next campaign does not spend the mailbox's reputation on it again.
     */
    public function markFailed(string $message, bool $permanent = false): self
    {
        $this->forceFill([
            'status' => self::STATUS_FAILED,
            'failed_at' => now(),
            'error_message' => $message,
        ])->save();

        return $this;
    }

    /**
     * Transient failure: stay in the queue, back off, and let the next tick retry.
     */
    public function markRetry(string $message, int $maxAttempts): self
    {
        $attempts = (int) $this->attempts + 1;

        if ($attempts >= $maxAttempts) {
            return $this->markFailed($message);
        }

        // 2, 8, 32 minutes — steep enough that a full mailbox recovers between tries.
        $backoff = 60 * (2 ** (2 * $attempts - 1));

        $this->forceFill([
            'status' => self::STATUS_PENDING,
            'attempts' => $attempts,
            'next_attempt_at' => now()->addSeconds($backoff),
            'error_message' => $message,
        ])->save();

        return $this;
    }

    public function markOpened(): self
    {
        return $this->markFirstEvent('opened_at');
    }

    public function markClicked(): self
    {
        return $this->markFirstEvent('clicked_at');
    }

    private function markFirstEvent(string $column): self
    {
        // The predicate belongs in SQL: two image or redirect requests can race,
        // and only the first one may become the recipient's recorded event.
        $at = now();
        $updated = static::query()
            ->whereKey($this->getKey())
            ->whereNull($column)
            ->update([$column => $at, 'updated_at' => $at]);

        if ($updated > 0) {
            $this->forceFill([$column => $at]);
            $this->syncOriginalAttribute($column);
        }

        return $this;
    }

    public function token(): string
    {
        if (empty($this->unsubscribe_token)) {
            $this->forceFill(['unsubscribe_token' => Str::random(48)])->saveQuietly();
        }

        return $this->unsubscribe_token;
    }
}
