<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * A rule: one trigger, one audience, an ordered list of steps.
 *
 * The step vocabulary below is closed on purpose. Every shape is reduced to its
 * whitelisted keys by normaliseSteps(), so a stored rule can only ever hold an
 * action the runner understands — and the runner is the only thing that reads
 * this JSON. A rule that could carry a column name, a class name or a URL would
 * turn the automations table into remote code execution for anyone who can
 * POST to the editor.
 */
class Automation extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_ARCHIVED = 'archived';

    public const TRIGGER_LEAD_CREATED = 'lead.created';

    public const TRIGGER_LEAD_STATUS_CHANGED = 'lead.status_changed';

    public const TRIGGER_FOLLOWUP_COMPLETED = 'followup.completed';

    public const TRIGGERS = [
        self::TRIGGER_LEAD_CREATED,
        self::TRIGGER_LEAD_STATUS_CHANGED,
        self::TRIGGER_FOLLOWUP_COMPLETED,
    ];

    public const ENTRY_ONCE = 'once_per_lead';

    public const ENTRY_EVERY_EVENT = 'every_event';

    public const ENTRY_REJOIN = 'rejoin_after_days';

    public const ENTRY_RULES = [self::ENTRY_ONCE, self::ENTRY_EVERY_EVENT, self::ENTRY_REJOIN];

    public const STEP_SEND_EMAIL = 'send_email';

    public const STEP_SEND_WHATSAPP = 'send_whatsapp';

    public const STEP_WAIT = 'wait';

    public const STEP_STOP_IF = 'stop_if';

    public const STEP_CREATE_FOLLOWUP = 'create_followup';

    public const STEP_TYPES = [
        self::STEP_SEND_EMAIL,
        self::STEP_SEND_WHATSAPP,
        self::STEP_CREATE_FOLLOWUP,
        self::STEP_WAIT,
        self::STEP_STOP_IF,
    ];

    /** The only keys each step type may carry; everything else is dropped. */
    private const STEP_KEYS = [
        self::STEP_SEND_EMAIL => ['template_id'],
        self::STEP_SEND_WHATSAPP => ['wa_template_id'],
        self::STEP_CREATE_FOLLOWUP => ['days', 'followup_type'],
        self::STEP_WAIT => ['hours'],
        self::STEP_STOP_IF => ['field', 'operator', 'value'],
    ];

    public const FOLLOWUP_TYPES = ['call', 'email', 'meeting', 'visit', 'other'];

    protected $fillable = [
        'name',
        'description',
        'status',
        'trigger',
        'trigger_config',
        'steps',
        'audience',
        'entry_rule',
        'rejoin_after_days',
        'created_by',
        'paused_reason',
        'last_run_at',
    ];

    protected $casts = [
        'trigger_config' => 'array',
        'steps' => 'array',
        'audience' => 'array',
        'rejoin_after_days' => 'integer',
        'last_run_at' => 'datetime',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function enrollments(): HasMany
    {
        return $this->hasMany(AutomationEnrollment::class, 'automation_id');
    }

    public function stepLogs(): HasMany
    {
        return $this->hasMany(AutomationStepLog::class, 'automation_id');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        return $user->isAdmin() ? $query : $query->where('created_by', $user->id);
    }

    public function visibleTo(User $user): bool
    {
        return $user->isAdmin() || $this->created_by === $user->id;
    }

    /**
     * Whether this event is the one the rule was written for.
     *
     * The trigger column alone is too coarse: "when a lead becomes won" and "when
     * a lead becomes lost" are both `lead.status_changed`, and a rule that fired
     * for either would mail a lost deal the win-back copy. Blank config means
     * "any value", which is what a rule with no opinions should do.
     *
     * @param  array<string, mixed>  $context
     */
    public function matchesTriggerConfig(array $context): bool
    {
        $config = (array) $this->trigger_config;

        if ($config === []) {
            return true;
        }

        foreach (['from', 'to', 'followup_type', 'source'] as $key) {
            $wanted = Str::lower(trim((string) ($config[$key] ?? '')));

            if ($wanted === '') {
                continue;
            }

            $actual = Str::lower(trim((string) ($context[$key] ?? '')));

            if ($actual !== $wanted) {
                return false;
            }
        }

        return true;
    }

    /**
     * Which trigger_config keys this trigger understands. Anything else is
     * dropped on save so a stale editor field cannot silently narrow a rule.
     *
     * @return list<string>
     */
    public static function configKeysFor(string $trigger): array
    {
        return match ($trigger) {
            self::TRIGGER_LEAD_STATUS_CHANGED => ['from', 'to'],
            self::TRIGGER_FOLLOWUP_COMPLETED => ['followup_type'],
            default => [],
        };
    }

    /**
     * Reduce raw step input to the vocabulary, or throw with the words a form
     * needs. Structural only — whether a named template still exists is a
     * question for the request, because a template can be deleted after saving.
     *
     * @param  array<mixed>  $raw
     * @return list<array<string, mixed>>
     */
    public static function normaliseSteps(array $raw): array
    {
        $max = (int) config('automation.max_steps', 12);

        if ($raw === []) {
            static::fail('steps', 'Add at least one step.');
        }

        if (count($raw) > $max) {
            static::fail('steps', "A rule can hold up to {$max} steps.");
        }

        $steps = [];

        foreach (array_values($raw) as $index => $item) {
            $position = 'step '.($index + 1);

            if (! is_array($item)) {
                static::fail($position, 'Each step needs a type and its values.');
            }

            $type = (string) Arr::get($item, 'type', '');

            if (! in_array($type, self::STEP_TYPES, true)) {
                static::fail($position, 'Unknown step type.');
            }

            $step = ['type' => $type];

            foreach (self::STEP_KEYS[$type] as $key) {
                $value = Arr::get($item, $key);

                if ($value === null || $value === '') {
                    static::fail($position, "The {$type} step needs a ".str_replace('_', ' ', $key).'.');
                }

                $step[$key] = self::cleanValue($key, $value, $step, $position);
            }

            $steps[] = $step;
        }

        return $steps;
    }

    /**
     * @param  array<string, mixed>  $step  keys already cleaned, in step order
     */
    private static function cleanValue(string $key, mixed $value, array $step, string $position): mixed
    {
        if (in_array($key, ['template_id', 'wa_template_id', 'days', 'hours'], true)) {
            $int = (int) $value;

            if ($int <= 0) {
                static::fail($position, "The {$key} must be a positive number.");
            }

            if ($key === 'hours' && $int > (int) config('automation.max_wait_hours', 2160)) {
                $limit = (int) config('automation.max_wait_hours', 2160);
                static::fail($position, "A wait cannot be longer than {$limit} hours.");
            }

            return $int;
        }

        if ($key === 'followup_type') {
            $slug = Str::lower(trim((string) $value));

            if (! in_array($slug, self::FOLLOWUP_TYPES, true)) {
                static::fail($position, 'Unknown follow-up type.');
            }

            return $slug;
        }

        if ($key === 'field') {
            $field = Str::lower(trim((string) $value));

            if ((array) config('automation.condition_fields.'.$field, []) === []) {
                static::fail($position, 'That field cannot be used in a condition.');
            }

            return $field;
        }

        if ($key === 'operator') {
            // Checked against the field beside it, which STEP_KEYS guarantees was
            // cleaned first: `not_in` on a bool field would otherwise be a rule
            // the runner silently reads as "never true".
            $allowed = (array) config('automation.condition_fields.'.$step['field'].'.operators', []);

            if (! in_array((string) $value, $allowed, true)) {
                static::fail($position, 'That condition does not support this comparison.');
            }

            return (string) $value;
        }

        // `value` is compared, never interpolated, so a string is safe here —
        // but a nested array or object is not a condition anyone meant.
        if (! is_scalar($value)) {
            static::fail($position, 'That condition value is not usable.');
        }

        return is_bool($value) ? ($value ? '1' : '0') : trim((string) $value);
    }

    /**
     * @param  list<array<string, mixed>>  $steps
     * @return list<string>
     */
    public static function channelsOf(array $steps): array
    {
        $channels = [];

        foreach ($steps as $step) {
            $channels[] = match ($step['type'] ?? '') {
                self::STEP_SEND_EMAIL => 'email',
                self::STEP_SEND_WHATSAPP => 'whatsapp',
                default => null,
            };
        }

        return array_values(array_unique(array_filter($channels)));
    }

    /** Templates this rule mails, for the referential check on save. */
    public function emailStepTemplateIds(): array
    {
        return array_values(array_filter(
            array_map(
                fn (array $step) => ($step['type'] ?? null) === self::STEP_SEND_EMAIL ? (int) $step['template_id'] : null,
                (array) $this->steps,
            ),
        ));
    }

    /** Snippets this rule messages with, for the referential check on save. */
    public function whatsappStepTemplateIds(): array
    {
        return array_values(array_filter(
            array_map(
                fn (array $step) => ($step['type'] ?? null) === self::STEP_SEND_WHATSAPP ? (int) $step['wa_template_id'] : null,
                (array) $this->steps,
            ),
        ));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function stepAt(int $index): ?array
    {
        $steps = (array) $this->steps;

        return $steps[$index] ?? null;
    }

    public function stepCount(): int
    {
        return count((array) $this->steps);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function markPaused(string $reason): void
    {
        $this->forceFill([
            'status' => self::STATUS_PAUSED,
            'paused_reason' => Str::limit($reason, 190),
        ])->save();
    }

    /**
     * Identity of the event that may open an enrollment.
     *
     * `every_event` needs something finer than the trigger name — two status
     * changes into `interested` a month apart are two different events, while the
     * same change replayed by a double cron tick must not be.
     *
     * @param  array<string, mixed>  $context
     */
    public function entryKeyFor(string $trigger, array $context = []): string
    {
        return match ($trigger) {
            self::TRIGGER_LEAD_STATUS_CHANGED => $trigger.'.'.Str::slug((string) ($context['to'] ?? 'any')),
            self::TRIGGER_FOLLOWUP_COMPLETED => $trigger.'.'.max(1, (int) ($context['followup_id'] ?? 0)),
            default => $trigger,
        };
    }

    private static function fail(string $key, string $message): void
    {
        throw \Illuminate\Validation\ValidationException::withMessages([$key => $message]);
    }
}
