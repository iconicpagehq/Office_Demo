<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Append-only evidence of what the automation engine decided.
 *
 * A skip is written as deliberately as a send, because the honest answer to
 * "why did this lead never get the day-3 message?" is usually "the guard said
 * no" — and a log that only records successes is how a rule ends up looking
 * broken when it is working correctly.
 */
class AutomationStepLog extends Model
{
    public const OUTCOME_QUEUED = 'queued';

    public const OUTCOME_SKIPPED = 'skipped';

    public const OUTCOME_DEFERRED = 'deferred';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_DONE = 'done';

    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_WHATSAPP = 'whatsapp';

    /** Outcomes that put, or will put, a real message in front of the contact. */
    public const TOUCHED = [self::OUTCOME_QUEUED, self::OUTCOME_DONE];

    /** Every outcome, in the order a report lists them. */
    public const OUTCOMES = [
        self::OUTCOME_QUEUED,
        self::OUTCOME_SKIPPED,
        self::OUTCOME_DEFERRED,
        self::OUTCOME_DONE,
        self::OUTCOME_FAILED,
    ];

    protected $fillable = [
        'enrollment_id',
        'automation_id',
        'lead_id',
        'step_index',
        'action',
        'channel',
        'outcome',
        'reason',
        'ref_type',
        'ref_id',
        'created_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'step_index' => 'integer',
    ];

    /** Append-only: the table has a created_at and nothing to update. */
    public $timestamps = false;

    public function enrollment(): BelongsTo
    {
        return $this->belongsTo(AutomationEnrollment::class, 'enrollment_id');
    }

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class, 'automation_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public static function record(
        AutomationEnrollment $enrollment,
        string $action,
        ?string $outcome,
        ?string $channel = null,
        ?string $reason = null,
        ?string $refType = null,
        ?int $refId = null,
    ): self {
        return static::create([
            'enrollment_id' => $enrollment->id,
            'automation_id' => $enrollment->automation_id,
            'lead_id' => $enrollment->lead_id,
            'step_index' => $enrollment->step_index,
            'action' => $action,
            'channel' => $channel,
            'outcome' => $outcome ?? self::OUTCOME_DONE,
            'reason' => $reason,
            'ref_type' => $refType,
            'ref_id' => $refId,
            'created_at' => now(),
        ]);
    }

    /**
     * Automated touches this contact has already been promised inside the
     * window, across both channels.
     *
     * Both engines below throttle themselves per channel — an email cooldown
     * cannot see a WhatsApp message and `WA_DAILY_CAP` cannot see a mail. This
     * is the only number that spans the two, which is what makes it the one that
     * protects a person from being poked four times in a week.
     */
    public static function touchesForLead(Lead|int $lead, ?Carbon $since = null): int
    {
        $leadId = $lead instanceof Lead ? $lead->id : (int) $lead;

        return static::query()
            ->where('lead_id', $leadId)
            ->whereIn('outcome', self::TOUCHED)
            ->whereNotNull('channel')
            ->where('created_at', '>=', $since ?? now()->subDays((int) config('automation.contact_cap_days', 7)))
            ->count();
    }
}
