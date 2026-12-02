<?php

namespace Tests\Unit;

use App\Services\MarketingSegmentRuleValidator;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * The whitelist is the whole security story for segments: a rule names a field,
 * it never names SQL. Everything here is about what the validator refuses, so
 * the resolver never has to defend itself.
 */
class MarketingSegmentRuleValidatorTest extends TestCase
{
    private function validator(): MarketingSegmentRuleValidator
    {
        return app(MarketingSegmentRuleValidator::class);
    }

    /**
     * @param  array<mixed>  $rules
     */
    private function error(mixed $rules): ?string
    {
        try {
            $this->validator()->validate($rules);

            return null;
        } catch (InvalidArgumentException $e) {
            return $e->getMessage();
        }
    }

    private function rule(string $field, string $operator, mixed $value = null): array
    {
        return ['groups' => [[['field' => $field, 'operator' => $operator, 'value' => $value]]]];
    }

    public function test_a_plain_lead_rule_passes_and_comes_back_normalised(): void
    {
        $validated = $this->validator()->validate($this->rule('status', 'in', ['new', 'interested']));

        $this->assertSame(
            [['field' => 'status', 'operator' => 'in', 'value' => ['new', 'interested']]],
            $validated['groups'][0],
        );
    }

    public function test_a_field_outside_the_whitelist_is_rejected_by_name(): void
    {
        $this->assertSame('Unknown segment field.', $this->error($this->rule('password', 'eq', 'x')));
        $this->assertSame('Unknown segment field.', $this->error($this->rule('email', 'eq', 'a@b.com')));
        $this->assertSame('Unknown segment field.', $this->error($this->rule('leads', 'eq', 'x')));
    }

    public function test_an_operator_outside_the_whitelist_is_rejected(): void
    {
        $this->assertSame('Operator "raw" is not supported.', $this->error($this->rule('status', 'raw', 'new')));
        $this->assertSame('Operator "like" is not supported.', $this->error($this->rule('company', 'like', '%a%')));
    }

    public function test_the_field_and_operator_combination_is_checked_too(): void
    {
        // "is one of" is a list operator and the status list is ['in','not_in','eq','neq'].
        $this->assertSame('"never_emailed" cannot be used with "in".', $this->error($this->rule('never_emailed', 'in', ['1'])));
        $this->assertSame('"status" cannot be used with "gt".', $this->error($this->rule('status', 'gt', 'new')));
        $this->assertSame('"company" cannot be used with "between".', $this->error($this->rule('company', 'between', ['a', 'b'])));
    }

    public function test_list_operators_need_something_to_match_against(): void
    {
        $this->assertSame('"in" needs a list of values for "status".', $this->error($this->rule('status', 'in', [])));
        $this->assertSame('"in" needs a list of values for "status".', $this->error($this->rule('status', 'in', '')));
        $this->assertSame('"in" needs a list of values for "status".', $this->error($this->rule('status', 'in', [''])));
    }

    public function test_existence_operators_need_no_value_at_all(): void
    {
        $this->assertNull($this->error($this->rule('company', 'not_null')));
        $this->assertNull($this->error($this->rule('company', 'is_null')));
    }

    public function test_a_rule_with_no_value_is_rejected(): void
    {
        $this->assertSame('"status" needs a value.', $this->error($this->rule('status', 'eq', null)));
        $this->assertSame('"company" needs a value.', $this->error($this->rule('company', 'eq', '')));
    }

    public function test_day_fields_are_typed_as_numbers(): void
    {
        $this->assertSame('"last_activity_days" needs a number of days for "gt".', $this->error($this->rule('last_activity_days', 'gt', 'a week')));
        $this->assertNull($this->error($this->rule('last_activity_days', 'gt', 14)));
        $this->assertNull($this->error($this->rule('last_activity_days', 'gt', '14')));
    }

    public function test_an_empty_rule_set_is_rejected_rather_than_matching_everything(): void
    {
        $this->assertSame('A segment needs at least one group of rules.', $this->error([]));
        $this->assertSame('A segment needs at least one rule.', $this->error(['groups' => []]));
        $this->assertSame('A segment needs at least one rule.', $this->error(['groups' => [[]]]));
    }

    public function test_the_rule_cap_is_enforced(): void
    {
        Config::set('marketing.segment_max_rules', 3);

        $rules = ['groups' => [[
            ['field' => 'status', 'operator' => 'eq', 'value' => 'new'],
            ['field' => 'source', 'operator' => 'eq', 'value' => 'website'],
            ['field' => 'company', 'operator' => 'eq', 'value' => 'Rao Textiles'],
            ['field' => 'company', 'operator' => 'neq', 'value' => 'Acme'],
        ]]];

        $this->assertSame('A segment may use at most 3 rules.', $this->error($rules));
    }

    public function test_extra_field_keys_are_whitelisted_as_a_family(): void
    {
        $this->assertNull($this->error($this->rule('extra.Budget range', 'eq', '5-10L')));
        $this->assertSame('lead', $this->validator()->fieldGroup('extra.Budget range'));

        // "extra." with nothing after it would address no key at all.
        $this->assertSame('Unknown segment field.', $this->error($this->rule('extra.', 'eq', 'x')));
    }

    public function test_is_valid_reports_without_throwing(): void
    {
        $this->assertTrue($this->validator()->isValid($this->rule('status', 'in', ['new'])));
        $this->assertFalse($this->validator()->isValid($this->rule('password', 'eq', 'x')));

        // The non-throwing form still hands back a shape the resolver can loop.
        $this->assertSame(['groups' => []], $this->validator()->validate($this->rule('password', 'eq', 'x'), false));
    }

    public function test_the_bare_rule_list_group_form_is_accepted_alongside_the_rules_key(): void
    {
        $bare = ['groups' => [[['field' => 'status', 'operator' => 'eq', 'value' => 'new']]]];
        $wrapped = ['groups' => [['rules' => [['field' => 'status', 'operator' => 'eq', 'value' => 'new']]]]];

        $this->assertSame($this->validator()->validate($wrapped), $this->validator()->validate($bare));
    }

    public function test_names_and_operators_are_lowercased_before_the_check(): void
    {
        $validated = $this->validator()->validate([
            'groups' => [[['field' => ' Status ', 'operator' => ' IN', 'value' => ['new']]]],
        ]);

        $this->assertSame('status', $validated['groups'][0][0]['field']);
        $this->assertSame('in', $validated['groups'][0][0]['operator']);
    }

    public function test_the_catalogue_describes_every_whitelisted_field(): void
    {
        $catalogue = collect($this->validator()->catalogue())->keyBy('field');

        foreach ($this->validator()->fieldNames() as $field) {
            $this->assertArrayHasKey($field, $catalogue->all(), "{$field} is whitelisted but the builder would not show it");
        }

        $this->assertSame('Lead status', $catalogue['status']['label']);
        $this->assertSame(['in', 'not_in', 'eq', 'neq'], $catalogue['status']['operators']);
        $this->assertSame('bool', $catalogue['never_emailed']['control']);
        $this->assertSame('Never been emailed', $catalogue['never_emailed']['label']);
        $this->assertSame('email', $catalogue['clicked']['group']);
        $this->assertSame('extra', $catalogue['extra.*']['control']);
    }

    public function test_a_field_with_no_meta_entry_is_still_offered_as_text(): void
    {
        Config::set('marketing.segment_fields.lead', ['status', 'budget_tier']);

        $catalogue = collect($this->validator()->catalogue())->keyBy('field');

        $this->assertSame('text', $catalogue['budget_tier']['control']);
        $this->assertSame('Budget Tier', $catalogue['budget_tier']['label']);
        $this->assertNull($this->error($this->rule('budget_tier', 'eq', 'A')));
    }

    public function test_the_operators_a_field_understands_come_from_config(): void
    {
        $this->assertSame(['eq'], $this->validator()->operatorsFor('has_email'));
        $this->assertSame(['in'], $this->validator()->operatorsFor('emailed_with_template'));
        $this->assertSame(['eq', 'neq', 'is_null', 'not_null'], $this->validator()->operatorsFor('extra.Anything Here'));
        $this->assertNull($this->validator()->operatorsFor('budget_tier'));
    }
}
