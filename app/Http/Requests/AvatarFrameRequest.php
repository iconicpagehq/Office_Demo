<?php

namespace App\Http\Requests;

use App\Gamification\Frames\Models\AvatarFrame;
use App\Gamification\Frames\Services\FrameCriteriaEvaluator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

/**
 * Frame definition payload.
 *
 * The criteria blob is free-form JSON by design — it is the same structure the
 * seeder ships and the evaluator already reads — so it is validated for shape and
 * supported types here instead of being flattened into fixed columns.
 */
class AvatarFrameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can($this->route('avatarFrame') ? 'avatar_frames.edit' : 'avatar_frames.create') ?? false;
    }

    public function rules(): array
    {
        $frameId = $this->route('avatarFrame')?->id;

        return [
            'name' => ['required', 'string', 'max:120'],
            'slug' => ['required', 'string', 'max:120', 'regex:/^[a-z0-9][a-z0-9-]*$/', 'unique:avatar_frames,slug'.($frameId ? ','.$frameId : '')],
            'description' => ['nullable', 'string', 'max:1000'],
            'rarity' => ['required', 'in:'.implode(',', array_keys(AvatarFrame::RARITIES))],
            'category' => ['required', 'in:'.implode(',', array_keys(AvatarFrame::CATEGORIES))],
            'visual_preset' => ['required', 'in:'.implode(',', array_keys((array) config('gamification.visual_presets', [])))],
            'color_primary' => ['nullable', 'regex:/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/'],
            'color_secondary' => ['nullable', 'regex:/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/'],
            'color_glow' => ['nullable', 'regex:/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/'],
            'effects' => ['array', 'max:9'],
            'effects.*' => ['in:'.implode(',', (array) config('gamification.effects', []))],
            'unlock_type' => ['required', 'in:default,criteria,achievement,career,recognition,event,exclusive,manual'],
            'unlock_conditions' => ['required', 'string', 'max:6000'],
            'rules_version' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'is_permanent' => ['boolean'],
            'is_default' => ['boolean'],
            'visibility' => ['required', 'in:'.implode(',', array_keys(AvatarFrame::VISIBILITIES))],
            'duration_days' => ['nullable', 'integer', 'min:1', 'max:3660'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
            'is_active' => ['boolean'],
            'sort_order' => ['integer', 'min:0', 'max:9999'],
            'artwork' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp,svg', 'max:2048'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $conditions = $this->input('unlock_conditions');

        if (is_array($conditions)) {
            $conditions = json_encode($conditions);
        }

        $this->merge([
            'slug' => Str::slug((string) $this->input('slug')) ?: $this->input('slug'),
            'unlock_conditions' => (string) $conditions,
            'rules_version' => $this->input('rules_version', 1),
            'sort_order' => $this->input('sort_order', 0),
        ]);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $decoded = json_decode((string) $this->input('unlock_conditions'), true);

            if (! is_array($decoded) || $decoded === []) {
                $validator->errors()->add('unlock_conditions', 'Unlock conditions must be a JSON object.');

                return;
            }

            if ($error = $this->inspectCriteria($decoded)) {
                $validator->errors()->add('unlock_conditions', $error);
            }
        });
    }

    /**
     * @param  array<mixed>  $criteria
     */
    private function inspectCriteria(array $criteria, int $depth = 0): ?string
    {
        if ($depth > 3) {
            return 'Unlock conditions may not nest more than three levels deep.';
        }

        foreach (['all', 'any'] as $group) {
            if (! array_key_exists($group, $criteria)) {
                continue;
            }
            if (! is_array($criteria[$group]) || $criteria[$group] === []) {
                return "The [{$group}] group needs at least one condition.";
            }
            foreach ($criteria[$group] as $condition) {
                if (! is_array($condition)) {
                    return "Each entry in [{$group}] must be an object.";
                }
                if ($error = $this->inspectCriteria($condition, $depth + 1)) {
                    return $error;
                }
            }

            return null;
        }

        $type = (string) ($criteria['type'] ?? '');
        if (! in_array($type, FrameCriteriaEvaluator::CRITERIA_TYPES, true)) {
            return $type === ''
                ? 'Every condition needs a "type", or an "all"/"any" group.'
                : "Unsupported condition type [{$type}].";
        }

        if (in_array($type, ['on_time_completion_rate', 'quality_approval_rate', 'performance_score', 'consistent_performance_periods'], true)
            && isset($criteria['min']) && ! is_numeric($criteria['min'])) {
            return 'The "min" value must be a number.';
        }

        if (isset($criteria['count']) && (! is_numeric($criteria['count']) || (int) $criteria['count'] < 1)) {
            return 'The "count" value must be a positive number.';
        }

        return null;
    }

    /**
     * The persisted attribute bag, colours folded back into their JSON column.
     *
     * @return array<string, mixed>
     */
    public function frameAttributes(): array
    {
        $colors = array_filter([
            'primary' => $this->input('color_primary'),
            'secondary' => $this->input('color_secondary'),
            'glow' => $this->input('color_glow'),
        ]);

        return [
            'name' => $this->input('name'),
            'slug' => $this->input('slug'),
            'description' => $this->input('description'),
            'rarity' => $this->input('rarity'),
            'category' => $this->input('category'),
            'visual_preset' => $this->input('visual_preset'),
            'color_config' => $colors ?: null,
            'effect_config' => array_values((array) $this->input('effects', [])),
            'unlock_type' => $this->input('unlock_type'),
            'unlock_conditions' => json_decode((string) $this->input('unlock_conditions'), true),
            'rules_version' => (int) $this->input('rules_version'),
            'is_permanent' => $this->boolean('is_permanent'),
            'is_default' => $this->boolean('is_default'),
            'visibility' => $this->input('visibility'),
            'duration_days' => $this->filled('duration_days') ? (int) $this->input('duration_days') : null,
            'starts_at' => $this->input('starts_at'),
            'expires_at' => $this->input('expires_at'),
            'is_active' => $this->boolean('is_active', true),
            'sort_order' => (int) $this->input('sort_order'),
        ];
    }
}
