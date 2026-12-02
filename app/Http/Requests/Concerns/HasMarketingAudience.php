<?php

namespace App\Http\Requests\Concerns;

/**
 * The three things a lead-mail request may point at: the rows someone ticked,
 * the filter the leads list is showing, or a saved segment.
 *
 * Shared by preview and send on purpose. If the two ever disagree about what a
 * target means, the count a person confirmed is not the count that gets mailed —
 * which is the one promise this tool has to keep.
 */
trait HasMarketingAudience
{
    /**
     * @return array<string, mixed>
     */
    public function audienceRules(): array
    {
        return [
            // Only required when the target is the ticked rows. An audience
            // target of filter/segment carries no ids at all, so there is no
            // min:1 here — a filter send that happens to be posted while rows
            // are ticked would otherwise fail on a field it is not using.
            'lead_ids' => 'required_unless:audience_target,filter,segment|array|max:2000',
            'lead_ids.*' => 'required|integer|exists:leads,id',
            'audience_target' => 'nullable|in:rows,filter,segment',
            'segment_id' => 'nullable|required_if:audience_target,segment|integer|exists:lead_segments,id',
            // The segment the leads list is currently showing, when there is one.
            // It travels separately from the picker's `segment_id` because
            // "this filter" has to mean exactly the rows on screen — filters and
            // applied segment together — and dropping the segment half would
            // silently mail a larger set than the number a person confirmed.
            'applied_segment_id' => 'nullable|integer|exists:lead_segments,id',
            // An empty filter set is a real answer — it means "every lead this
            // person can see" — so this is not required_if. What makes that safe
            // is the server-side count and the confirm step in send(), not a
            // validation rule that would only force the modal to invent a filter.
            'filters' => 'nullable|array',
            'filters.search' => 'nullable|string|max:120',
            'filters.status' => 'nullable|string|max:40',
            'filters.source' => 'nullable|string|max:60',
            'filters.assigned_to' => 'nullable|integer',
            'confirmed' => 'nullable|boolean',
        ];
    }

    /**
     * @return list<int>
     */
    public function leadIds(): array
    {
        // Only the rows target means "these ids". Ticked boxes beside a filter
        // or segment target are ignored rather than intersected, because the
        // audience a person confirmed by number is the audience that gets
        // mailed — silently narrowing it to what was ticked is the one way this
        // screen can lie.
        if ($this->audienceTarget() !== 'rows') {
            return [];
        }

        return array_values(array_unique(array_map('intval', (array) $this->input('lead_ids', []))));
    }

    public function audienceTarget(): string
    {
        return (string) ($this->input('audience_target') ?: 'rows');
    }

    /**
     * Whether this request points at more people than the ones in front of the
     * sender. Filter and segment targets can be far larger than anything a
     * checkbox selection produces, so they are the ones that need the explicit
     * "I know how many this is" step.
     */
    public function targetsWholeAudience(): bool
    {
        return in_array($this->audienceTarget(), ['filter', 'segment'], true);
    }

    /**
     * The audience in the grammar MarketingAudienceResolver speaks. Keys are the
     * resolver's own (`lead_ids`, `filters`, `segment_ids`), never invented here.
     *
     * @return array<string, mixed>
     */
    public function audience(): array
    {
        return match ($this->audienceTarget()) {
            'filter' => $this->filterAudience(),
            'segment' => ['segment_ids' => [(int) $this->input('segment_id')]],
            default => ['lead_ids' => $this->leadIds()],
        };
    }

    /**
     * "This filter" as the leads list resolved it: the ad-hoc fields, narrowed by
     * the segment applied to the page when there is one.
     *
     * @return array<string, mixed>
     */
    private function filterAudience(): array
    {
        $audience = ['filters' => $this->audienceFilters()];

        if ($this->filled('applied_segment_id')) {
            $audience['segment_ids'] = [(int) $this->input('applied_segment_id')];
        }

        return $audience;
    }

    /**
     * Only the four fields the leads-list panel actually collects. Anything else
     * a hand-built request tries to smuggle in is dropped rather than honoured —
     * the resolver would reject it anyway, and dropping it here means the error
     * message a caller sees is about the send, not about the grammar.
     *
     * @return array<string, mixed>
     */
    private function audienceFilters(): array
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

    /**
     * The mailbox ceiling this send is measured against.
     */
    public function confirmThreshold(): int
    {
        return max(1, (int) config('marketing.max_per_hour', 300));
    }
}
