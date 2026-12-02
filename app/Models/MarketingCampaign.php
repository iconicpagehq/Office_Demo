<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One send: a template plus an audience, sent now, later, or on a cadence.
 *
 * A quick send from the leads screen is a campaign row with kind=one_click,
 * which is what lets the lead list, the wizard and the cron engine share one
 * pipeline and one set of counters.
 */
class MarketingCampaign extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_SENDING = 'sending';

    public const STATUS_SENT = 'sent';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_FAILED = 'failed';

    public const KIND_CAMPAIGN = 'campaign';

    public const KIND_ONE_CLICK = 'one_click';

    public const KIND_FOLLOWUP = 'followup';

    public const RECURRENCE_NONE = null;

    public const RECURRENCE_WEEKLY = 'weekly';

    public const RECURRENCE_BIWEEKLY = 'biweekly';

    public const RECURRENCE_MONTHLY = 'monthly';

    protected $fillable = [
        'name',
        'kind',
        'marketing_template_id',
        'template_snapshot',
        'audience',
        'status',
        'scheduled_at',
        'started_at',
        'completed_at',
        'recurrence',
        'recurrence_time',
        'recurrence_next_at',
        'parent_campaign_id',
        'created_by',
        'notes',
        'open_tracking',
        'click_tracking',
        'pre_queue_skipped_count',
    ];

    protected $casts = [
        'template_snapshot' => 'array',
        'pre_queue_skipped_count' => 'integer',
        'audience' => 'array',
        'scheduled_at' => 'datetime',
        'started_at' => 'datetime',
        'completed_at' => 'datetime',
        'recurrence_next_at' => 'datetime',
        'open_tracking' => 'boolean',
        'click_tracking' => 'boolean',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(MarketingTemplate::class, 'marketing_template_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(MarketingCampaignRecipient::class, 'marketing_campaign_id');
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_campaign_id');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(self::class, 'parent_campaign_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SCHEDULED)
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            // A row with a cadence is a definition, not a send. Its runs are
            // child campaigns (D22), so promoting it here would mail the
            // audience into the parent row and leave nothing to point at.
            ->whereNull('recurrence');
    }

    /**
     * Recurring definitions whose next run is now due.
     *
     * `recurrence_next_at` is the pointer this reads; `scheduled_at` is written
     * alongside it by scheduleNextRun() so the one-off query above and this one
     * cannot disagree about what "due" means. A paused definition is not due:
     * that is what the pause button means for a send nobody is watching.
     */
    public function scopeDueRecurring(Builder $query): Builder
    {
        return $query->whereNotNull('recurrence')
            ->where('status', self::STATUS_SCHEDULED)
            ->whereNotNull('recurrence_next_at')
            ->where('recurrence_next_at', '<=', now());
    }

    /**
     * Ownership, not department: admin sees the mailbox, everyone else sees the
     * sends they started (D25). The same rule the daily cap is counted with.
     */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->isAdmin() ? $query : $query->where('created_by', $user->id);
    }

    public function visibleTo(User $user): bool
    {
        return $user->isAdmin() || $this->created_by === $user->id;
    }

    /**
     * Rows a tick may still have to finish with. Recurring definitions are in
     * here too — they are never concluded, they just wait for the next run.
     */
    public function scopeInFlight(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_DRAFT, self::STATUS_SCHEDULED, self::STATUS_SENDING]);
    }

    public function isRecurring(): bool
    {
        return ! empty($this->recurrence);
    }

    /**
     * Whether this row may still be edited. Once a send has started — or has
     * run, or been paused mid-run — its audience, copy and cadence are history
     * and editing them would rewrite what the delivery log claims.
     */
    public function isEditable(): bool
    {
        return in_array($this->status, [self::STATUS_DRAFT, self::STATUS_SCHEDULED], true);
    }

    public function isOneClick(): bool
    {
        return $this->kind === self::KIND_ONE_CLICK;
    }

    public function openTrackingEnabled(): bool
    {
        return $this->open_tracking && (bool) config('marketing.open_tracking', false);
    }

    public function clickTrackingEnabled(): bool
    {
        return $this->click_tracking && (bool) config('marketing.click_tracking', false);
    }

    /**
     * The next occurrence of this cadence, strictly after `$after`.
     *
     * `recurrence_time` is the wall-clock time the send fires, so a weekly
     * campaign can be set for Monday 10:00 without anyone being at their desk.
     */
    public function nextRunAt(?Carbon $after = null): ?Carbon
    {
        if (! $this->isRecurring()) {
            return null;
        }

        $after ??= now();

        [$hour, $minute] = array_pad(explode(':', (string) $this->recurrence_time), 2, '0');

        $candidate = $after->copy()
            ->setTime(max(0, min(23, (int) $hour)), max(0, min(59, (int) $minute)), 0);

        if ($candidate->lessThanOrEqualTo($after)) {
            $candidate = match ($this->recurrence) {
                self::RECURRENCE_WEEKLY => $candidate->addWeek(),
                self::RECURRENCE_BIWEEKLY => $candidate->addWeeks(2),
                // No overflow: a monthly send set on the 31st must not slide to
                // 3 March and quietly change which day the team mails on.
                self::RECURRENCE_MONTHLY => $candidate->addMonthNoOverflow(),
                default => $candidate,
            };
        }

        return $candidate;
    }

    /**
     * Move a recurring definition to its next run and leave it waiting.
     *
     * Both timestamps are written here because they are read by two different
     * queries (`scopeDue` for anything manual, `scopeDueRecurring` for the
     * cadence) — one writer is what keeps that from becoming two truths.
     */
    public function scheduleNextRun(?Carbon $after = null): void
    {
        $next = $this->nextRunAt($after);

        $this->forceFill([
            'recurrence_next_at' => $next,
            'scheduled_at' => $next,
            'status' => $next === null ? $this->status : self::STATUS_SCHEDULED,
        ])->save();
    }

    /**
     * The cadence in words, for the row a person reads before pressing Save.
     */
    public function recurrenceLabel(): ?string
    {
        if (! $this->isRecurring()) {
            return null;
        }

        $time = $this->recurrence_time ?: '09:00';

        return sprintf(
            '%s at %s',
            match ($this->recurrence) {
                self::RECURRENCE_WEEKLY => 'Every week',
                self::RECURRENCE_BIWEEKLY => 'Every two weeks',
                self::RECURRENCE_MONTHLY => 'Every month',
                default => 'Recurring',
            },
            $time,
        );
    }

    /**
     * Subject and body this send will actually use — the snapshot when there is
     * one, the live template only as a fallback for a draft.
     *
     * @return array{subject: string, html_body: string, name?: string}
     */
    public function contentForSend(): array
    {
        if (! empty($this->template_snapshot['subject']) || ! empty($this->template_snapshot['html_body'])) {
            return $this->template_snapshot;
        }

        return $this->template?->snapshot() ?? ['subject' => '', 'html_body' => ''];
    }

    public function progressPercent(): int
    {
        $total = (int) $this->recipient_count;

        if ($total === 0) {
            return 0;
        }

        $done = (int) $this->sent_count + (int) $this->failed_count + (int) $this->skipped_count;

        return (int) min(100, round($done / $total * 100));
    }

    /**
     * Counters are recomputed from the recipient rows, never trusted from what
     * the loop happened to increment — a killed tick must not lose a send.
     */
    public function refreshCounters(): void
    {
        $counts = $this->recipients()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $this->forceFill([
            'recipient_count' => (int) $this->recipients()->count(),
            'sent_count' => (int) ($counts[MarketingCampaignRecipient::STATUS_SENT] ?? 0),
            'failed_count' => (int) ($counts[MarketingCampaignRecipient::STATUS_FAILED] ?? 0),
            // Pre-queue exclusions have no recipient row, so they must survive
            // the same refresh that derives delivery outcomes from real rows.
            'skipped_count' => (int) $this->pre_queue_skipped_count
                + (int) ($counts[MarketingCampaignRecipient::STATUS_SKIPPED] ?? 0),
            'opened_count' => (int) $this->recipients()->whereNotNull('opened_at')->count(),
            'clicked_count' => (int) $this->recipients()->whereNotNull('clicked_at')->count(),
        ])->saveQuietly();
    }
}
