<?php

namespace App\Http\Requests;

use App\Services\MarketingSegmentRuleValidator;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Saving a segment means saving a query definition, so the rule set is checked
 * by the same validator that will later build the SQL from it. Duplicating a
 * whitelist here would only mean two lists that can disagree.
 */
class StoreLeadSegmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('lead_segments.create') ?? false;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $maxGroups = (int) config('marketing.segment_max_groups', 8);
        $maxRules = (int) config('marketing.segment_max_rules', 20);

        return [
            'name' => [
                'required', 'string', 'max:120',
                // Matched to the schema's unique(name, created_by): two people on
                // the team may each have a "Cold list", and the database says so.
                Rule::unique('lead_segments', 'name')
                    ->where('created_by', $this->user()->id)
                    ->ignore($this->route('segment')),
            ],
            'description' => 'nullable|string|max:500',
            'is_shared' => ['nullable', 'boolean', function (string $attribute, mixed $value, Closure $fail): void {
                if (filter_var($value, FILTER_VALIDATE_BOOL) && ! ($this->user()?->can('lead_segments.share') ?? false)) {
                    $fail('Publishing a segment to the whole team needs the share permission.');
                }
            }],
            'rules' => ['required', 'array', function (string $attribute, mixed $value, Closure $fail): void {
                try {
                    app(MarketingSegmentRuleValidator::class)->validate($value);
                } catch (InvalidArgumentException $e) {
                    $fail($e->getMessage());
                }
            }],
            'rules.groups' => "required|array|min:1|max:$maxGroups",
            'rules.groups.*' => "array|min:1|max:$maxRules",
        ];
    }

    /**
     * The normalised definition, stored instead of the raw input so what a
     * segment says it filters is exactly what the resolver will filter.
     *
     * @return array{groups: list<list<array{field: string, operator: string, value: mixed}>>}
     */
    public function segmentRules(): array
    {
        return app(MarketingSegmentRuleValidator::class)->validate($this->input('rules'));
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'rules.required' => 'Add at least one rule before saving this segment.',
            'name.unique' => 'You already have a segment with that name.',
        ];
    }
}
