<?php

namespace App\Exports;

use App\Models\MarketingCampaign;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;

class MarketingCampaignReportExport implements FromQuery, WithHeadings, WithMapping, WithStrictNullComparison
{
    public function __construct(private readonly Builder $query)
    {
    }

    public function query(): Builder
    {
        return $this->query;
    }

    public function headings(): array
    {
        return [
            'Campaign ID', 'Campaign', 'Kind', 'Status', 'Template', 'Owner', 'Parent campaign',
            'Created', 'Started', 'Completed', 'Recipient rows', 'Queued', 'Sent', 'Failed',
            'Skipped recipient rows', 'Skipped before queue', 'Recorded opens', 'Recorded clicks',
            'Currently unsubscribed',
        ];
    }

    /**
     * @param  MarketingCampaign  $campaign
     * @return array<int, mixed>
     */
    public function map(mixed $campaign): array
    {
        return [
            (int) $campaign->id,
            $this->text((string) $campaign->name),
            match ($campaign->kind) {
                MarketingCampaign::KIND_ONE_CLICK => 'One-click',
                MarketingCampaign::KIND_FOLLOWUP => 'Bulk follow-up',
                default => 'Campaign',
            },
            (string) $campaign->status,
            $this->text((string) ($campaign->template?->name ?? $campaign->template_snapshot['name'] ?? '')),
            $this->text((string) ($campaign->creator?->name ?? '')),
            $this->text((string) ($campaign->parent?->name ?? '')),
            $campaign->created_at?->format('Y-m-d H:i:s'),
            $campaign->started_at?->format('Y-m-d H:i:s'),
            $campaign->completed_at?->format('Y-m-d H:i:s'),
            (int) $campaign->recipient_rows_count,
            (int) $campaign->queued_count,
            (int) $campaign->sent_recipient_count,
            (int) $campaign->failed_recipient_count,
            (int) $campaign->skipped_recipient_count,
            (int) $campaign->pre_queue_skipped_count,
            $campaign->open_tracking ? (int) $campaign->opened_recipient_count : null,
            $campaign->click_tracking ? (int) $campaign->clicked_recipient_count : null,
            (int) $campaign->current_unsubscribed_count,
        ];
    }

    private function text(string $value): string
    {
        return preg_match('/^[\s]*[=+\-@]/u', $value) ? "'".$value : $value;
    }
}
