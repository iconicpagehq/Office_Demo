<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The single request behind "do this for every lead in front of me".
 *
 * A bulk action is where a typo costs forty relationships instead of one, so
 * the target is validated as a whole rather than field by field: a request that
 * names no leads is rejected here instead of quietly scheduling nothing.
 */
class StoreLeadFollowupBulkRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            // Three ways to say who: a ticked selection, a saved segment, or the
            // overdue sweep. They may be combined — a segment narrowed to the
            // leads ticked on screen is the same question the leads list asks.
            'lead_ids' => ['nullable', 'array', 'max:2000'],
            'lead_ids.*' => ['integer', 'min:1'],
            'segment_id' => ['nullable', 'integer', Rule::exists('lead_segments', 'id')],
            'overdue' => ['nullable', 'boolean'],
            'overdue_days' => ['nullable', 'integer', 'min:0', 'max:3650'],

            'followup_date' => ['required', 'date'],
            'followup_type' => ['required', Rule::in(['call', 'email', 'meeting', 'visit', 'whatsapp', 'other'])],
            'agenda' => ['nullable', 'string', 'max:2000'],
            'description' => ['nullable', 'string', 'max:1000'],
            'meeting_platform' => ['nullable', Rule::in(['jitsi', 'google_meet', 'zoom', 'custom'])],
            'meeting_link' => ['nullable', 'string', 'max:500'],

            'send_email' => ['nullable', 'boolean'],
            'marketing_template_id' => [
                Rule::requiredIf(fn () => $this->boolean('send_email')),
                'nullable',
                'integer',
                Rule::exists('marketing_templates', 'id'),
            ],
            'ignore_cooldown' => ['nullable', 'boolean'],
        ];
    }

    public function after(): array
    {
        return [
            function (Validator $validator): void {
                // An empty target would create nothing and report success, which
                // is the worst possible outcome for a bulk action: it has to be
                // refused before anything is written.
                if ($this->audience() === [] && ! $validator->errors()->hasAny(['lead_ids', 'segment_id', 'overdue'])) {
                    $validator->errors()->add('lead_ids', 'Choose some leads, a segment, or the overdue set first.');
                }
            },
        ];
    }

    /**
     * The request as an audience the resolver understands.
     *
     * Only the shape is decided here — whether those leads are the caller's to
     * act on is the resolver's job, since that is where a segment and a data
     * scope meet.
     *
     * @return array<string, mixed>
     */
    public function audience(): array
    {
        $audience = [];

        $ids = $this->idList('lead_ids');

        if ($ids !== []) {
            $audience['lead_ids'] = $ids;
        }

        if ($this->filled('segment_id')) {
            $audience['segment_ids'] = [(int) $this->input('segment_id')];
        }

        if ($this->boolean('overdue')) {
            $audience['followup_filter'] = [
                'overdue' => true,
                'overdue_days' => (int) $this->input('overdue_days', 0),
            ];
        }

        return $audience;
    }

    /**
     * @return list<int>
     */
    private function idList(string $key): array
    {
        $value = $this->input($key);

        if (! is_array($value)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map('intval', $value))));
    }
}
