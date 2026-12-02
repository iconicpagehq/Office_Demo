<?php

namespace App\Services;

use InvalidArgumentException;

/**
 * Turns a segment rule set from "some JSON the UI sent" into a structure the
 * resolver may safely build a query from.
 *
 * This is the only place a field name is ever decided. The resolver reads
 * nothing from the request that has not come through here, which is what makes
 * "rules are data, never SQL" true rather than merely intended.
 */
class MarketingSegmentRuleValidator
{
    /** Fields that compare against a date. */
    private const DATE_FIELDS = ['created_at', 'status_changed_to_within', 'last_activity_days',
                                 'days_since_note', 'next_followup_within', 'followup_overdue_days',
                                 'no_followup_in', 'not_emailed_in_days', 'opened_last_within'];

    /**
     * @param  array<mixed>  $rules
     * @return array{groups: list<list<array{field: string, operator: string, value: mixed}>>}
     */
    public function validate(mixed $rules, bool $throw = true): array
    {
        $error = null;

        if (! is_array($rules) || ! isset($rules['groups']) || ! is_array($rules['groups'])) {
            $error = 'A segment needs at least one group of rules.';
        } else {
            $normalised = $this->normalise($rules['groups']);
            $groups = [];
            $ruleCount = 0;

            foreach ($normalised as $group) {
                $clean = [];

                foreach ($group as $rule) {
                    $problem = $this->ruleProblem($rule);

                    if ($problem !== null) {
                        $error = $error ?? $problem;
                        continue 2;
                    }

                    $clean[] = $rule;
                    $ruleCount++;
                }

                if ($clean !== []) {
                    $groups[] = $clean;
                }
            }

            if ($error === null && $groups === []) {
                $error = 'A segment needs at least one rule.';
            }

            if ($error === null && $ruleCount > (int) config('marketing.segment_max_rules', 20)) {
                $error = 'A segment may use at most '.(int) config('marketing.segment_max_rules', 20).' rules.';
            }

            if ($error === null) {
                return ['groups' => $groups];
            }
        }

        if ($throw) {
            throw new InvalidArgumentException($error);
        }

        return ['groups' => []];
    }

    public function isValid(mixed $rules): bool
    {
        try {
            $this->validate($rules);

            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * @return list<string>
     */
    public function fieldNames(): array
    {
        $fields = [];

        foreach ((array) config('marketing.segment_fields', []) as $list) {
            foreach ($list as $field) {
                $fields[] = (string) $field;
            }
        }

        return $fields;
    }

    /**
     * @return list<string>
     */
    public function operators(): array
    {
        return array_map('strval', (array) config('marketing.segment_operators', []));
    }

    /**
     * Operator names as a person reads them.
     *
     * @return array<string, string>
     */
    public function operatorLabels(): array
    {
        return [
            'in' => 'is one of',
            'not_in' => 'is not one of',
            'eq' => 'is',
            'neq' => 'is not',
            'gt' => 'more than',
            'lt' => 'less than',
            'between' => 'between',
            'before' => 'before',
            'after' => 'after',
            'is_null' => 'is empty',
            'not_null' => 'is filled in',
        ];
    }

    /**
     * The saved rule set in one readable line, e.g.
     * "Status is one of New, Contacted and Source is Website, or Assigned To is Ravi".
     *
     * Used to brief the AI about an existing segment; never used to build a
     * query — validate() stays the only path from rules to SQL.
     */
    public function describe(mixed $rules): string
    {
        $labels = collect($this->catalogue())->keyBy('field');
        $operators = $this->operatorLabels();
        $groups = [];

        foreach ((array) ($rules['groups'] ?? []) as $group) {
            $parts = [];

            foreach ((array) ($group['rules'] ?? $group) as $rule) {
                if (! is_array($rule) || trim((string) ($rule['field'] ?? '')) === '') {
                    continue;
                }

                $field = (string) $rule['field'];
                $operator = (string) ($rule['operator'] ?? '');
                $name = $labels->get($field)['label'] ?? ucwords(str_replace(['extra.', '_'], ['', ' '], $field));

                if ($operator === 'is_null' || $operator === 'not_null') {
                    $parts[] = $name.' '.($operators[$operator] ?? $operator);

                    continue;
                }

                $parts[] = $name.' '.($operators[$operator] ?? $operator).' '.$this->readableValue($rule['value'] ?? null);
            }

            if ($parts !== []) {
                $groups[] = implode(' and ', $parts);
            }
        }

        return implode(' or ', $groups);
    }

    private function readableValue(mixed $value): string
    {
        if (is_object($value)) {
            $value = (array) $value;
        }

        if (is_array($value)) {
            // status_days sends {status, days} rather than a plain list.
            if (array_key_exists('status', $value) || array_key_exists('days', $value)) {
                $status = trim((string) ($value['status'] ?? ''));
                $days = trim((string) ($value['days'] ?? ''));

                return trim(($status !== '' ? $status : 'status').' within '.($days !== '' ? $days.' days' : 'some days'));
            }

            return implode(', ', array_map(fn ($item) => $this->readableValue($item), $value));
        }

        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        return (string) $value;
    }

    /**
     * The field list the builder renders: every whitelisted field, in whitelist
     * order, with the control and the operators config says it understands.
     *
     * A field with no meta entry still appears — with a plain text box — because
     * segment_fields is the whitelist and this is only its description.
     *
     * @return list<array{field: string, group: string, label: string, control: string, operators: list<string>, options: array<string, string>}>
     */
    public function catalogue(): array
    {
        $meta = (array) config('marketing.segment_field_meta', []);
        $catalogue = [];

        foreach ((array) config('marketing.segment_fields', []) as $group => $fields) {
            foreach ((array) $fields as $field) {
                $field = (string) $field;
                $row = (array) ($meta[$field] ?? []);

                $catalogue[] = [
                    'field' => $field,
                    'group' => (string) $group,
                    'label' => (string) ($row['label'] ?? ucwords(str_replace('_', ' ', $field))),
                    'control' => (string) ($row['control'] ?? 'text'),
                    'operators' => array_values(array_map('strval', (array) ($row['operators'] ?? ['eq', 'neq', 'in', 'not_in', 'is_null', 'not_null']))),
                    'options' => array_map('strval', (array) ($row['options'] ?? [])),
                ];
            }
        }

        return $catalogue;
    }

    /**
     * The operators this field may be asked about, or null for "anything on the
     * global list" — which is what a field with no meta entry gets.
     *
     * @return list<string>|null
     */
    public function operatorsFor(string $field): ?array
    {
        $meta = (array) config('marketing.segment_field_meta', []);

        // extra.<key> is one family of fields, described once as "extra.*".
        $row = (array) ($meta[$field] ?? (str_starts_with($field, 'extra.') ? ($meta['extra.*'] ?? []) : []));

        if ($row === []) {
            return null;
        }

        $operators = array_values(array_map('strval', (array) ($row['operators'] ?? [])));

        return $operators === [] ? null : $operators;
    }

    /**
     * The control the builder should show for this field.
     */
    public function controlFor(string $field): string
    {
        $meta = (array) config('marketing.segment_field_meta', []);
        $row = (array) ($meta[$field] ?? (str_starts_with($field, 'extra.') ? ($meta['extra.*'] ?? []) : []));

        return (string) ($row['control'] ?? 'text');
    }

    /**
     * Whether a field may filter the leads table directly, or must be reached
     * through a relation (activity / followup / email behaviour).
     */
    public function fieldGroup(string $field): ?string
    {
        foreach ((array) config('marketing.segment_fields', []) as $group => $list) {
            if (in_array($field, $list, true)) {
                return (string) $group;
            }
        }

        // extra.<key> is whitelisted as a family, not as individual keys: the
        // values are arbitrary JSON keys and lead extra fields are free-form.
        if (str_starts_with($field, 'extra.')) {
            return 'lead';
        }

        return null;
    }

    /**
     * A field name is only ever a name. The extra family may hold a column
     * header from an import — spaces and hyphens included — because that key is
     * filtered again before it reaches the JSON path, never concatenated into SQL.
     */
    private function isWhitelistedField(string $field): bool
    {
        if (str_starts_with($field, 'extra.')) {
            return strlen($field) > strlen('extra.');
        }

        return (bool) preg_match('/^[a-z0-9_.]{1,64}$/', $field) && $this->fieldGroup($field) !== null;
    }

    /**
     * @param  array<mixed>  $groups
     * @return list<list<array<string, mixed>>>
     */
    private function normalise(array $groups): array
    {
        $out = [];

        foreach ($groups as $group) {
            if (! is_array($group)) {
                continue;
            }

            // Accept both {rules: [...]} and a bare list, so the builder UI and
            // an API caller describe the same thing.
            $rules = $group['rules'] ?? $group;

            if (! is_array($rules)) {
                continue;
            }

            $clean = [];

            foreach ($rules as $rule) {
                if (! is_array($rule)) {
                    continue;
                }

                $field = trim((string) ($rule['field'] ?? ''));

                // An extra-field key is an import column header, so only its
                // "extra." prefix is a keyword. Lowercasing "Budget range" would
                // address a key nobody ever typed.
                if (! str_starts_with($field, 'extra.')) {
                    $field = strtolower($field);
                }

                $clean[] = [
                    'field' => $field,
                    'operator' => strtolower(trim((string) ($rule['operator'] ?? $rule['op'] ?? ''))),
                    'value' => $rule['value'] ?? null,
                ];
            }

            if ($clean !== []) {
                $out[] = $clean;
            }
        }

        return $out;
    }

    /**
     * @param  array{field: string, operator: string, value: mixed}  $rule
     */
    private function ruleProblem(array $rule): ?string
    {
        $field = $rule['field'];
        $operator = $rule['operator'];

        if ($field === '' || mb_strlen($field) > 80 || ! $this->isWhitelistedField($field)) {
            return 'Unknown segment field.';
        }

        if ($this->fieldGroup($field) === null) {
            return "Field \"{$field}\" cannot be used in a segment.";
        }

        if (! in_array($operator, $this->operators(), true)) {
            return "Operator \"{$operator}\" is not supported.";
        }

        $fieldOperators = $this->operatorsFor($field);

        if ($fieldOperators !== null && ! in_array($operator, $fieldOperators, true)) {
            return "\"{$field}\" cannot be used with \"{$operator}\".";
        }

        if (in_array($operator, ['in', 'not_in', 'between'], true)) {
            $values = is_array($rule['value']) ? $rule['value'] : (is_string($rule['value']) ? array_filter(explode(',', $rule['value'])) : []);

            // A box with nothing typed in it is an empty list however many rows
            // the builder sent, and an empty "is one of" matches nobody.
            $values = array_filter(array_map(
                static fn ($v) => is_scalar($v) ? trim((string) $v) : $v,
                $values,
            ), static fn ($v) => $v !== '' && $v !== null);

            if ($values === []) {
                return "\"{$operator}\" needs a list of values for \"{$field}\".";
            }
        }

        if (in_array($operator, ['gt', 'lt'], true) && in_array($field, self::DATE_FIELDS, true)) {
            if (! is_numeric($rule['value'])) {
                return "\"{$field}\" needs a number of days for \"{$operator}\".";
            }
        }

        if ($operator === 'is_null' || $operator === 'not_null') {
            return null;
        }

        if ($rule['value'] === null || $rule['value'] === '') {
            return "\"{$field}\" needs a value.";
        }

        return null;
    }
}
