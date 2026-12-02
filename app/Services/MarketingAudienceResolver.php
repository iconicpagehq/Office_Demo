<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\LeadSegment;
use App\Models\MarketingSuppression;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Audience = segments + ad-hoc filters + an explicit selection, resolved into
 * one Lead query.
 *
 * The leads list, the campaign wizard, the bulk follow-up target and the
 * recurring send all ask this class the same question, which is the only reason
 * "the 412 leads I counted" and "the 412 leads I mailed" can be the same set.
 * Data scope is applied last and unconditionally.
 */
class MarketingAudienceResolver
{
    public function __construct(private readonly MarketingSegmentRuleValidator $validator)
    {
    }

    /**
     * @param  array<string, mixed>  $audience
     */
    public function query(array $audience, User $user): Builder
    {
        $query = Lead::query();

        $leadIds = $this->idList($audience['lead_ids'] ?? null);

        if ($leadIds !== []) {
            $query->whereIn('leads.id', $leadIds);
        }

        $this->applyFilters($query, (array) ($audience['filters'] ?? []));
        $this->applySegments($query, (array) ($audience['segment_ids'] ?? []), 'include');
        $this->applySegments($query, (array) ($audience['exclude_segment_ids'] ?? []), 'exclude');
        $this->applyFollowupFilter($query, (array) ($audience['followup_filter'] ?? []));

        return $query->applyDataScope($user, 'leads');
    }

    /**
     * @param  array<string, mixed>  $audience
     * @return list<int>
     */
    public function leadIds(array $audience, User $user): array
    {
        return $this->query($audience, $user)
            ->orderBy('leads.id')
            ->pluck('leads.id')
            ->map(static fn ($id) => (int) $id)
            ->all();
    }

    /**
     * @param  array<string, mixed>  $audience
     */
    public function count(array $audience, User $user): int
    {
        return $this->query($audience, $user)->count();
    }

    /**
     * The first lead in an audience that could actually receive a mail.
     *
     * Exists so a preview of an audience too large to enumerate still renders
     * the copy a real recipient would see, instead of the copy a suppressed or
     * address-less lead would never get.
     *
     * @param  array<string, mixed>  $audience
     */
    public function firstMailableIn(array $audience, User $user): ?Lead
    {
        return $this->constrainMailable($this->query($audience, $user))
            ->orderBy('leads.id')
            ->first();
    }

    /**
     * Apply one saved segment to a query the caller already owns.
     *
     * The leads list does this so that "filter my leads by segment" and "email
     * this segment" cannot mean two different sets of people. Visibility is the
     * caller's job (the controller looks the segment up with visibleTo()); the
     * rules are not.
     */
    public function applySegment(Builder $query, LeadSegment $segment): void
    {
        $this->applySegments($query, [$segment->id], 'include');
    }

    /**
     * The count shown next to the builder while a rule set is still a draft.
     *
     * Scoped, always: the number a person sees is a number they could act on,
     * never a team-wide total they cannot mail.
     *
     * @param  array<mixed>  $rules
     */
    public function countDraft(array $rules, User $user): int
    {
        return $this->draftQuery($rules, $user)->count();
    }

    /**
     * How many of the matched leads a send built from the same rules could
     * actually deliver to.
     *
     * Suppression is global state, so it is safe to subtract here. Duplicate
     * addresses and the daily budget are properties of a selection rather than
     * of a rule set, so they only appear once the send runs — which is why the
     * send remains the number that counts.
     *
     * @param  array<mixed>  $rules
     */
    public function mailableDraftCount(array $rules, User $user): int
    {
        return $this->constrainMailable($this->draftQuery($rules, $user))->count();
    }

    /**
     * @param  array<mixed>  $rules
     */
    private function draftQuery(array $rules, User $user): Builder
    {
        $validated = $this->validator->validate($rules);

        return $this->query([], $user)
            ->where(fn (Builder $outer) => $this->applyRules($outer, $validated));
    }

    private function constrainMailable(Builder $query): Builder
    {
        return $query
            ->whereNotNull('leads.email')
            ->where('leads.email', '<>', '')
            ->whereNotIn('leads.email', $this->suppressedEmails());
    }

    /**
     * The do-not-mail list as a sub-select. Suppressions are keyed on the
     * lowercased address, which the collation on the production database
     * compares case-insensitively.
     *
     * The channel filter is load-bearing, not tidiness: a `NOT IN` list
     * containing one NULL makes the predicate unknown for every row, so the day a
     * WhatsApp opt-out (address NULL) lands in this table, an unfiltered
     * sub-select silently reports zero mailable leads.
     */
    private function suppressedEmails(): \Closure
    {
        return static function (QueryBuilder $sub): void {
            $sub->select('email')
                ->from('marketing_suppressions')
                ->where('channel', MarketingSuppression::CHANNEL_EMAIL)
                ->whereNotNull('email');
        };
    }

    /**
     * A saved segment's live count, cached per person and per rule definition so
     * a segment list of twenty rows is not twenty count queries every reload.
     */
    public function countSegment(LeadSegment $segment, User $user): int
    {
        $rules = is_array($segment->rules) ? $segment->rules : [];

        $key = sprintf(
            'lead-segment-count:%d:%d:%s',
            $user->id,
            $segment->id,
            md5(json_encode($rules) ?: ''),
        );

        return (int) Cache::remember($key, (int) config('marketing.segment_count_ttl', 600), function () use ($segment, $user) {
            return $this->count(['segment_ids' => [$segment->id]], $user);
        });
    }

    /**
     * @param  list<int>  $segmentIds
     */
    public function assertSegmentsUsable(array $segmentIds, User $user): void
    {
        $segmentIds = array_values(array_unique(array_filter(array_map('intval', $segmentIds))));

        if ($segmentIds === []) {
            return;
        }

        $found = LeadSegment::query()->visibleTo($user)->whereIn('id', $segmentIds)->count();

        if ($found !== count($segmentIds)) {
            abort(403, 'That segment is not yours to use.');
        }
    }

    /**
     * Included segments are ORed with each other but ANDed with everything else —
     * one wrapper around the whole include list is what stops "select this
     * segment" from also meaning "ignore the data scope".
     *
     * @param  'include'|'exclude'  $mode
     */
    private function applySegments(Builder $query, array $segmentIds, string $mode): void
    {
        $segmentIds = array_values(array_unique(array_map(static fn ($id) => (int) $id, $segmentIds)));

        if ($segmentIds === []) {
            return;
        }

        $segments = LeadSegment::query()->whereIn('id', $segmentIds)->get();

        if ($mode === 'exclude') {
            foreach ($segments as $segment) {
                $rules = $this->usableRules($segment);

                if ($rules === null) {
                    continue;
                }

                // whereNot hands the closure a query that still knows about
                // relations, which an "id not in (select ...)" sub-select would
                // not: an excluded segment can talk about activity and follow-ups.
                $query->whereNot(fn (Builder $inner) => $this->applyRules($inner, $rules));
            }

            return;
        }

        // An include that resolves to nothing (deleted segment, or rules that no
        // longer validate) must mail nobody rather than everybody.
        $usable = $segments->map(fn (LeadSegment $segment) => $this->usableRules($segment))->filter()->values();

        if ($usable->isEmpty()) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where(function (Builder $outer) use ($usable) {
            foreach ($usable as $rules) {
                $outer->orWhere(function (Builder $inner) use ($rules) {
                    $this->applyRules($inner, $rules);
                });
            }
        });
    }

    /**
     * @return array{groups: list<list<array{field: string, operator: string, value: mixed}>>}|null
     */
    private function usableRules(LeadSegment $segment): ?array
    {
        $rules = is_array($segment->rules) ? $segment->rules : [];

        return $this->validator->isValid($rules) ? $this->validator->validate($rules) : null;
    }

    /**
     * @param  array{groups: list<list<array{field: string, operator: string, value: mixed}>>}  $rules
     */
    private function applyRules(Builder $query, array $rules): void
    {
        foreach (($rules['groups'] ?? []) as $group) {
            $query->orWhere(function (Builder $inner) use ($group) {
                foreach ($group as $rule) {
                    $this->applyRule($inner, $rule['field'], $rule['operator'], $rule['value']);
                }
            });
        }
    }

    private function applyRule(Builder $query, string $field, string $operator, mixed $value): void
    {
        match ($this->validator->fieldGroup($field)) {
            'activity' => $this->applyActivityRule($query, $field, $operator, $value),
            'followup' => $this->applyFollowupRule($query, $field, $operator, $value),
            'email' => $this->applyEmailRule($query, $field, $operator, $value),
            default => $this->applyLeadRule($query, $field, $operator, $value),
        };
    }

    private function applyLeadRule(Builder $query, string $field, string $operator, mixed $value): void
    {
        if (str_starts_with($field, 'extra.')) {
            $key = $this->extraKey(substr($field, strlen('extra.')));

            // The path segment is rebuilt from a filtered key; only the value is
            // ever bound. whereJsonContains is the one JSON predicate that both
            // MySQL 8 and the SQLite build here support.
            match ($operator) {
                'is_null' => $query->where(fn (Builder $w) => $w->whereNull('leads.extra_fields')
                    ->orWhereNot('leads.extra_fields', 'like', '%"'.$key.'"%')),
                'not_null' => $query->where('leads.extra_fields', 'like', '%"'.$key.'"%'),
                'eq', 'in' => $query->whereJsonContains('extra_fields->'.$key, $this->scalar($value)),
                'neq', 'not_in' => $query->where(fn (Builder $w) => $w->whereNotJsonContaining('extra_fields->'.$key, $this->scalar($value))
                    ->orWhereNull('leads.extra_fields')),
                default => $query->whereJsonContains('extra_fields->'.$key, $this->scalar($value)),
            };

            return;
        }

        if (in_array($field, ['has_email', 'has_phone'], true)) {
            $column = $field === 'has_email' ? 'leads.email' : 'leads.phone';
            $truthy = filter_var($value, FILTER_VALIDATE_BOOL);

            if ($truthy) {
                $query->whereNotNull($column)->where($column, '<>', '');
            } else {
                // The empty string is written explicitly: where($column, '=') looks
                // like a two-argument comparison but Laravel binds the literal '='
                // as the value, which matches no row on a NOT NULL column.
                $query->where(fn (Builder $w) => $w->whereNull($column)->orWhere($column, '=', ''));
            }

            return;
        }

        if ($field === 'created_at') {
            $this->applyDateRule($query, 'leads.created_at', $operator, $value);

            return;
        }

        $column = match ($field) {
            'status' => 'leads.status',
            'source' => 'leads.source',
            'assigned_to' => 'leads.assigned_to',
            'created_by' => 'leads.created_by',
            'company' => 'leads.company',
            default => null,
        };

        if ($column === null) {
            return;
        }

        match ($operator) {
            'in' => $query->whereIn($column, $this->list($value)),
            'not_in' => $query->whereNotIn($column, $this->list($value)),
            'eq' => $query->where($column, $this->scalar($value)),
            'neq' => $query->where($column, '<>', $this->scalar($value)),
            'is_null' => $query->whereNull($column),
            'not_null' => $query->whereNotNull($column),
            'gt', 'lt' => $query->where($column, $operator === 'gt' ? '>' : '<', $this->scalar($value)),
            default => null,
        };
    }

    private function applyActivityRule(Builder $query, string $field, string $operator, mixed $value): void
    {
        if ($field === 'status_changed_to_within') {
            $status = is_array($value) ? (string) ($value['status'] ?? '') : (string) $value;
            $within = (int) (is_array($value) ? ($value['days'] ?? 7) : $value);

            $query->whereHas('statusLogs', function (Builder $q) use ($status, $within) {
                $q->where('new_status', $status)->where('created_at', '>=', now()->subDays(max($within, 1)));
            });

            return;
        }

        $relation = $field === 'days_since_note' ? 'notes' : 'activities';
        $days = max((int) $this->scalar($value), 1);

        // "Older than N days" is expressed as "nothing inside the window", which
        // also correctly catches a lead that never had an activity at all.
        $older = in_array($operator, ['gt', 'before'], true);

        if ($older) {
            $query->whereDoesntHave($relation, function (Builder $q) use ($days) {
                $q->where('created_at', '>=', now()->subDays($days));
            });

            return;
        }

        $query->whereHas($relation, function (Builder $q) use ($days) {
            $q->where('created_at', '>=', now()->subDays($days));
        });
    }

    private function applyFollowupRule(Builder $query, string $field, string $operator, mixed $value): void
    {
        $days = (int) $this->scalar($value);

        match ($field) {
            'has_pending_followup' => filter_var($value, FILTER_VALIDATE_BOOL)
                ? $query->whereHas('pendingFollowups')
                : $query->whereDoesntHave('pendingFollowups'),

            'next_followup_within' => $query->whereHas('pendingFollowups', function (Builder $q) use ($days) {
                $q->whereBetween('followup_date', [now(), now()->addDays(max($days, 1))]);
            }),

            'followup_overdue_days' => $query->whereHas('pendingFollowups', function (Builder $q) use ($days) {
                $q->where('followup_date', '<=', now()->subDays($days));
            }),

            'no_followup_in' => $query->whereDoesntHave('followups', function (Builder $q) use ($days) {
                $q->where('followup_date', '>=', now()->subDays($days));
            }),

            'followup_type' => $query->whereHas('followups', function (Builder $q) use ($value) {
                $q->whereIn('followup_type', $this->list($value));
            }),

            'last_followup_status' => $query->whereHas('followups', function (Builder $q) use ($value) {
                $q->whereIn('status', $this->list($value));
            }),

            default => null,
        };
    }

    private function applyEmailRule(Builder $query, string $field, string $operator, mixed $value): void
    {
        $days = (int) $this->scalar($value);

        // "Yes" always means "yes, the condition in the label holds". The two
        // negatively named fields are the condition of *not* having the rows, so
        // they ask for the doesn't-exist side of the same clause.
        $either = static function (bool $want, ?callable $constrain = null) use ($query): void {
            if ($want) {
                $query->whereHas('marketingRecipients', $constrain ?? static fn () => null);

                return;
            }

            $query->whereDoesntHave('marketingRecipients', $constrain ?? static fn () => null);
        };

        $opened = static function (Builder $q): void {
            $q->whereNotNull('opened_at');
        };

        match ($field) {
            'never_emailed' => $either(! filter_var($value, FILTER_VALIDATE_BOOL)),

            'clicked' => $either(
                filter_var($value, FILTER_VALIDATE_BOOL),
                static fn (Builder $q) => $q->whereNotNull('clicked_at'),
            ),

            'never_opened' => $either(! filter_var($value, FILTER_VALIDATE_BOOL), $opened),

            'unsubscribed' => filter_var($value, FILTER_VALIDATE_BOOL)
                ? $query->whereIn('leads.email', $this->suppressedEmails())
                : $query->whereNotIn('leads.email', $this->suppressedEmails()),

            'not_emailed_in_days' => $query->whereDoesntHave('marketingRecipients', function (Builder $q) use ($days) {
                $q->where('sent_at', '>=', now()->subDays($days));
            }),

            'emailed_with_template' => $query->whereHas('marketingRecipients', function (Builder $q) use ($value) {
                $q->whereIn('marketing_template_id', $this->list($value))->where('status', 'sent');
            }),

            'opened_last_within' => $query->whereHas('marketingRecipients', function (Builder $q) use ($days) {
                $q->whereNotNull('opened_at')->where('opened_at', '>=', now()->subDays($days));
            }),

            default => null,
        };
    }

    /**
     * The leads-list filters that already exist, so a segment and an ad-hoc
     * filter narrow the same query instead of competing with each other.
     *
     * @param  array<string, mixed>  $filters
     */
    private function applyFilters(Builder $query, array $filters): void
    {
        if (! empty($filters['status'])) {
            $query->whereIn('leads.status', $this->list($filters['status']));
        }

        if (! empty($filters['source'])) {
            $query->whereIn('leads.source', $this->list($filters['source']));
        }

        if (! empty($filters['assigned_to'])) {
            $query->whereIn('leads.assigned_to', $this->list($filters['assigned_to']));
        }

        if (! empty($filters['company'])) {
            $query->where('leads.company', 'like', '%'.trim((string) $filters['company']).'%');
        }

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';

            $query->where(function (Builder $w) use ($like) {
                $w->where('leads.name', 'like', $like)
                    ->orWhere('leads.email', 'like', $like)
                    ->orWhere('leads.phone', 'like', $like)
                    ->orWhere('leads.company', 'like', $like);
            });
        }

        if (! empty($filters['created_from']) && ! empty($filters['created_to'])) {
            $this->applyDateRule($query, 'leads.created_at', 'between', [$filters['created_from'], $filters['created_to']]);
        }
    }

    /**
     * The overdue-follow-up target used by bulk follow-up email (§3.2).
     *
     * @param  array<string, mixed>  $filter
     */
    private function applyFollowupFilter(Builder $query, array $filter): void
    {
        if ($filter === []) {
            return;
        }

        if (! empty($filter['overdue'])) {
            $query->whereHas('pendingFollowups', function (Builder $q) use ($filter) {
                $q->where('followup_date', '<=', now()->subDays((int) ($filter['overdue_days'] ?? 0)));
            });
        }

        if (! empty($filter['scheduled_between'])) {
            [$from, $to] = $this->pair($filter['scheduled_between']);

            $query->whereHas('followups', function (Builder $q) use ($from, $to) {
                $q->whereBetween('followup_date', [$from, $to]);
            });
        }

        if (! empty($filter['type'])) {
            $query->whereHas('followups', function (Builder $q) use ($filter) {
                $q->whereIn('followup_type', $this->list($filter['type']));
            });
        }
    }

    private function applyDateRule(Builder $query, string $column, string $operator, mixed $value): void
    {
        if ($operator === 'between') {
            [$from, $to] = $this->pair($value);
            $query->whereBetween($column, [$from, $to]);

            return;
        }

        if (in_array($operator, ['gt', 'lt', 'before', 'after'], true)) {
            // A number means "N days", anything else is a date — the builder and
            // the API can then both express "last 30 days".
            $date = is_numeric($value)
                ? Carbon::parse(now()->subDays((int) $value))
                : Carbon::parse($this->scalar($value));

            $goesForward = in_array($operator, ['after', 'gt'], true);

            $query->where($column, $goesForward ? '>=' : '<=', $date);

            return;
        }

        if ($operator === 'is_null') {
            $query->whereNull($column);
        } elseif ($operator === 'not_null') {
            $query->whereNotNull($column);
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function pair(mixed $value): array
    {
        $list = is_array($value) ? array_values($value) : explode(',', (string) $value);

        $from = Carbon::parse(trim((string) ($list[0] ?? 'now')))->startOfDay();
        $to = Carbon::parse(trim((string) ($list[1] ?? $list[0] ?? 'now')))->endOfDay();

        return [$from->toDateTimeString(), $to->toDateTimeString()];
    }

    /**
     * @return list<int|string>
     */
    private function list(mixed $value): array
    {
        if (is_array($value)) {
            return array_values(array_filter(array_map([$this, 'scalar'], $value), static fn ($v) => $v !== ''));
        }

        $parts = explode(',', (string) $value);

        return array_values(array_filter(array_map(static fn ($p) => trim((string) $p), $parts), static fn ($v) => $v !== ''));
    }

    /**
     * @return list<int>
     */
    private function idList(mixed $value): array
    {
        return array_values(array_unique(array_filter(array_map('intval', $this->list($value)))));
    }

    private function scalar(mixed $value): mixed
    {
        if (is_array($value)) {
            return $value[0] ?? null;
        }

        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        return is_string($value) ? trim($value) : $value;
    }

    /**
     * Extra-field keys come from lead import column headers, so they are free
     * text. Anything that is not a plain word is dropped before it can become
     * part of a JSON path.
     */
    private function extraKey(string $key): string
    {
        return preg_replace('/[^a-zA-Z0-9_\- ]/', '', $key) ?? '';
    }
}
