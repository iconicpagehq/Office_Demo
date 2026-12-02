<?php

namespace App\Exports;

use App\Models\MarketingCampaignRecipient;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;

class MarketingRecipientReportExport implements FromQuery, WithHeadings, WithMapping, WithStrictNullComparison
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
            'Recipient ID', 'Campaign ID', 'Lead ID', 'Follow-up ID', 'Name', 'Email', 'Status',
            'Skip reason', 'Error message', 'Attempts', 'Next attempt', 'Sent', 'Recorded open',
            'Recorded click', 'Failed', 'Created', 'Current suppression reason',
        ];
    }

    /**
     * @param  MarketingCampaignRecipient  $recipient
     * @return array<int, mixed>
     */
    public function map(mixed $recipient): array
    {
        return [
            (int) $recipient->id,
            (int) $recipient->marketing_campaign_id,
            (int) $recipient->lead_id,
            $recipient->lead_followup_id === null ? null : (int) $recipient->lead_followup_id,
            $this->text((string) ($recipient->name ?? '')),
            $this->text((string) $recipient->email),
            (string) $recipient->status,
            $this->text((string) ($recipient->skip_reason ?? '')),
            $this->text((string) ($recipient->error_message ?? '')),
            (int) $recipient->attempts,
            $recipient->next_attempt_at?->format('Y-m-d H:i:s'),
            $recipient->sent_at?->format('Y-m-d H:i:s'),
            $recipient->opened_at?->format('Y-m-d H:i:s'),
            $recipient->clicked_at?->format('Y-m-d H:i:s'),
            $recipient->failed_at?->format('Y-m-d H:i:s'),
            $recipient->created_at?->format('Y-m-d H:i:s'),
            $this->text((string) ($recipient->suppression_reason ?? '')),
        ];
    }

    private function text(string $value): string
    {
        return preg_match('/^[\s]*[=+\-@]/u', $value) ? "'".$value : $value;
    }
}
