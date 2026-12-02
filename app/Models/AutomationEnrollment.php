<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * One lead's progress through one rule.
 *
 * This row is the whole durability story: `due_at` says when the next step may
 * run, `step_index` says how far the lead got, and nothing is ever sent from a
 * process that holds this in memory across an SMTP handshake. A tick that dies
 * halfway leaves a row the next tick picks up.
 */
class AutomationEnrollment extends Model
{
    public const STATUS_PENDING = 'pending';

    /** Held only for the length of one step, never across a tick. */
    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_STOPPED = 'stopped';

    public const STATUS_FAILED = 'failed';

    /** Every way an enrollment can end, with the words the timeline shows. */
    public const STOP_COMPLETED = 'completed';

    public const STOP_SUPERSEDED = 'superseded';

    public const STOP_CREATOR_GONE = 'creator_gone';

    public const STOP_RULE_PAUSED = 'rule_paused';

    public const STOP_CONDITION_MET = 'condition_met';

    public const STOP_CONTACT_CAP = 'contact_cap';

    public const STOP_NO_TEMPLATE = 'template_missing';

    public const STOP_LEAD_GONE = 'lead_gone';

    public const STOP_OPT_OUT = 'opted_out';

    public const STOP_WORDS = [
        self::STOP_COMPLETED => 'Finished every step',
        self::STOP_SUPERSEDED => 'A newer run of this rule took over',
        self::STOP_CREATOR_GONE => 'The person who set this rule no longer exists',
        self::STOP_RULE_PAUSED => 'The rule was paused or archived',
        self::STOP_CONDITION_MET => 'A stop condition matched',
        self::STOP_CONTACT_CAP => 'This contact has had enough automated messages for now',
        self::STOP_NO_TEMPLATE => 'A step points at a template that is gone or inactive',
        self::STOP_LEAD_GONE => 'The lead was deleted',
        self::STOP_OPT_OUT => 'The contact asked to stop receiving these messages',
    ];

    protected $fillable = [
        'automation_id',
        'lead_id',
        'entry_key',
        'step_index',
        'status',
        'due_at',
        'stop_reason',
        'context',
        'attempts',
        'last_error',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'context' => 'array',
        'due_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'step_index' => 'integer',
        'attempts' => 'integer',
    ];

    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class, 'automation_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(AutomationStepLog::class, 'enrollment_id')->orderBy('id');
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PENDING)
            ->where(fn (Builder $w) => $w->whereNull('due_at')->orWhere('due_at', '<=', now()));
    }

    /**
     * Claim due rows for one tick, atomically, and commit before anything sends.
     *
     * Same reason as MarketingCampaignRecipient::claim(): holding a row lock
     * across an SMTP handshake is how a slow mailbox turns into a dead tick.
     * Rows are flipped to `running` so a second tick in the same minute — normal
     * on shared hosting — cannot pick the same lead up twice.
     *
     * @param  list<int>  $automationIds
     * @return list<self>
     */
    public static function claim(int $limit, array $automationIds = []): array
    {
        if ($limit <= 0) {
            return [];
        }

        $ids = DB::transaction(function () use ($limit, $automationIds): array {
            $query = static::query()->due();

            if ($automationIds !== []) {
                $query->whereIn('automation_id', $automationIds);
            }

            $claimed = $query
                ->orderBy('due_at')
                ->orderBy('id')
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
                ->update([
                    'status' => self::STATUS_RUNNING,
                    'updated_at' => now(),
                ]);

            return $claimed;
        });

        return static::query()
            ->whereIn('id', $ids)
            ->where('status', self::STATUS_RUNNING)
            ->with(['automation.creator', 'lead'])
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Hand rows back that a killed PHP process left mid-step. Without this the
     * enrollment is stuck in `running` forever and the lead never hears again.
     */
    public static function reclaimStale(int $minutes): int
    {
        return static::query()
            ->where('status', self::STATUS_RUNNING)
            ->where('updated_at', '<', now()->subMinutes(max(1, $minutes)))
            ->update(['status' => self::STATUS_PENDING, 'updated_at' => now()]);
    }

    /**
     * Move this lead to its next step. Closing the run is not this method's job:
     * the next tick finds `stepAt()` empty and finishes it, which is what lets a
     * trailing `wait` keep the due_at it was given.
     */
    public function advance(?\Illuminate\Support\Carbon $dueAt = null): void
    {
        $this->forceFill([
            'step_index' => $this->step_index + 1,
            'status' => self::STATUS_PENDING,
            'due_at' => $dueAt ?? now(),
            'attempts' => 0,
        ])->save();
    }

    public function defer(\Illuminate\Support\Carbon $dueAt): void
    {
        $this->forceFill([
            'status' => self::STATUS_PENDING,
            'due_at' => $dueAt,
        ])->save();
    }

    public function retry(string $error): void
    {
        $attempts = $this->attempts + 1;
        $max = (int) config('automation.max_attempts', 3);

        if ($attempts >= $max) {
            $this->markFailed($error);

            return;
        }

        $this->forceFill([
            'status' => self::STATUS_PENDING,
            'attempts' => $attempts,
            'last_error' => Str::limit($error, 480),
            'due_at' => now()->addMinutes((int) config('automation.retry_after_minutes', 30) * $attempts),
        ])->save();
    }

    public function markFailed(string $error): void
    {
        $this->forceFill([
            'status' => self::STATUS_FAILED,
            'last_error' => Str::limit($error, 480),
            'finished_at' => now(),
            'due_at' => null,
        ])->save();
    }

    public function markCompleted(): void
    {
        $this->finish(self::STATUS_COMPLETED, self::STOP_COMPLETED);
    }

    public function markStopped(string $reason): void
    {
        $this->finish(self::STATUS_STOPPED, $reason);
    }

    private function finish(string $status, string $reason): void
    {
        $this->forceFill([
            'status' => $status,
            'stop_reason' => $reason,
            'finished_at' => now(),
            'due_at' => null,
        ])->save();
    }

    public static function stopWords(?string $reason): string
    {
        if ($reason === null || $reason === '') {
            return '';
        }

        return self::STOP_WORDS[$reason] ?? ucwords(str_replace('_', ' ', $reason));
    }
}
