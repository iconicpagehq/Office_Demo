<?php

namespace App\Http\Requests\Concerns;

use App\Models\LeadSegment;
use Illuminate\Validation\Validator;

/**
 * The campaign audience: saved filters to include, saved filters to exclude,
 * and the ad-hoc leads-list conditions on top.
 *
 * A campaign names an audience, never a set of ticked rows — that is what makes
 * a cadence meaningful a week later. The keys below are the resolver's own
 * (`segment_ids`, `exclude_segment_ids`, `filters`), so the wizard's audience
 * array is the same array a segment send and the leads list resolve.
 */
trait HasCampaignAudience
{
    /**
     * @return array<string, mixed>
     */
    public function campaignAudienceRules(): array
    {
        return [
            'segment_ids' => 'nullable|array|max:10',
            'segment_ids.*' => 'nullable|integer',
            'exclude_segment_ids' => 'nullable|array|max:10',
            'exclude_segment_ids.*' => 'nullable|integer',
            'filters' => 'nullable|array',
            'filters.search' => 'nullable|string|max:120',
            'filters.status' => 'nullable|string|max:40',
            'filters.source' => 'nullable|string|max:60',
            'filters.assigned_to' => 'nullable|integer',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function campaignAudience(): array
    {
        $audience = [];

        if (($include = $this->segmentIdList('segment_ids')) !== []) {
            $audience['segment_ids'] = $include;
        }

        if (($exclude = $this->segmentIdList('exclude_segment_ids')) !== []) {
            $audience['exclude_segment_ids'] = $exclude;
        }

        $filters = $this->campaignFilters();

        if ($filters !== []) {
            $audience['filters'] = $filters;
        }

        return $audience;
    }

    /**
     * Whether the request names an audience at all.
     *
     * An empty audience means "every lead this person can see", which is a fine
     * answer for a modal someone is watching and a bad one for a send that runs
     * by itself next Monday. The wizard therefore has to be told who it is for.
     */
    public function hasCampaignAudience(): bool
    {
        return $this->campaignAudience() !== [];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if (! $this->hasCampaignAudience()) {
                $v->errors()->add('segment_ids', 'Name the audience — a saved filter or at least one condition.');
            }

            foreach (['segment_ids', 'exclude_segment_ids'] as $field) {
                foreach ($this->segmentIdList($field) as $id) {
                    // Visible, not merely existing: a hand-built request naming a
                    // teammate's private filter is refused as an invalid field
                    // rather than as a 403 that gives no way to fix the form.
                    if (! LeadSegment::query()->visibleTo($this->user())->whereKey($id)->exists()) {
                        $v->errors()->add($field, 'A saved filter in that audience is not yours to use.');

                        break;
                    }
                }
            }
        });
    }

    /**
     * @return list<int>
     */
    private function segmentIdList(string $field): array
    {
        return array_values(array_unique(array_filter(array_map(
            'intval',
            (array) $this->input($field, [])
        ))));
    }

    /**
     * Only the four conditions the leads-list panel collects. Anything else a
     * hand-built request tries to smuggle in is dropped, so the resolver never
     * sees a key it would have to reject.
     *
     * @return array<string, mixed>
     */
    private function campaignFilters(): array
    {
        $raw = (array) $this->input('filters', []);

        $clean = array_filter([
            'search' => trim((string) ($raw['search'] ?? '')),
            'status' => (string) ($raw['status'] ?? ''),
            'source' => (string) ($raw['source'] ?? ''),
            'assigned_to' => $raw['assigned_to'] ?? null,
        ], static fn ($value) => $value !== null && $value !== '');

        if (isset($clean['assigned_to'])) {
            $clean['assigned_to'] = (int) $clean['assigned_to'];
        }

        return $clean;
    }

    public function ignoreCooldown(): bool
    {
        return $this->boolean('ignore_cooldown');
    }
}
