<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A consent-based WhatsApp broadcast to a filtered audience.
 *
 * Pacing lives here as intent (interval_ms, max_per_day) and is enforced again by
 * the gateway on the way out. Neither is optional: the number is the asset, and
 * one thousand messages in a minute is how an account gets limited.
 */
class WaCampaign extends Model
{
    public const STATUS_DRAFT = 'draft';
    public const STATUS_SCHEDULED = 'scheduled';
    public const STATUS_RUNNING = 'running';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_DRAFT, self::STATUS_SCHEDULED, self::STATUS_RUNNING,
        self::STATUS_PAUSED, self::STATUS_COMPLETED, self::STATUS_CANCELLED,
    ];

    protected $fillable = [
        'name',
        'description',
        'wa_template_id',
        'body_snapshot',
        'variables_snapshot',
        'media_path',
        'media_name',
        'media_mime',
        'media_size',
        'audience',
        'status',
        'scheduled_at',
        'started_at',
        'completed_at',
        'interval_ms',
        'max_per_day',
        'recipient_count',
        'sent_count',
        'failed_count',
        'skipped_count',
        'created_by',
        'paused_by',
        'paused_at',
        'notes',
    ];

    protected $casts = [
        'audience' => 'array',
        'variables_snapshot' => 'array',
        'scheduled_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'paused_at' => 'datetime',
        'media_size' => 'integer',
        'interval_ms' => 'integer',
        'max_per_day' => 'integer',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(WaTemplate::class, 'wa_template_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function pauser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'paused_by');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(WaCampaignRecipient::class, 'wa_campaign_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(WaCampaignLog::class, 'wa_campaign_id')->latest('id');
    }

    public function hasAttachment(): bool
    {
        return $this->media_path !== null && $this->media_path !== '';
    }

    /** Draft and scheduled are the only states where editing is honest. */
    public function isEditable(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_SCHEDULED], true);
    }

    /**
     * Campaigns the tick may start: scheduled and due, or running with work left.
     * A paused or cancelled row can never be picked up here — that is the whole
     * point of the pause button.
     */
    public function scopeDispatchable(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_SCHEDULED, self::STATUS_RUNNING])
            ->where(function (Builder $inner) {
                $inner->where('status', self::STATUS_RUNNING)
                    ->orWhere(function (Builder $due) {
                        $due->whereNotNull('scheduled_at')->where('scheduled_at', '<=', now());
                    });
            });
    }

    /**
     * Recount from the recipient rows. The campaign never increments a counter
     * by hand, so a crashed worker cannot leave the report disagreeing with the
     * database.
     */
    public function refreshCounters(): void
    {
        $counts = $this->recipients()
            ->selectRaw('status, count(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        $this->forceFill([
            'recipient_count' => (int) $counts->sum(),
            'sent_count' => (int) ($counts[WaCampaignRecipient::STATUS_SENT] ?? 0),
            'failed_count' => (int) ($counts[WaCampaignRecipient::STATUS_FAILED] ?? 0),
            'skipped_count' => (int) ($counts[WaCampaignRecipient::STATUS_SKIPPED] ?? 0)
                + (int) ($counts[WaCampaignRecipient::STATUS_CANCELLED] ?? 0),
        ])->save();
    }
}
