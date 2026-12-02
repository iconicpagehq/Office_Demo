<?php

namespace App\Services;

use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class MarketingReportService
{
    private const CAMPAIGN_STATUSES = [
        MarketingCampaign::STATUS_DRAFT,
        MarketingCampaign::STATUS_SCHEDULED,
        MarketingCampaign::STATUS_SENDING,
        MarketingCampaign::STATUS_SENT,
        MarketingCampaign::STATUS_PAUSED,
        MarketingCampaign::STATUS_FAILED,
    ];

    private const RECIPIENT_STATUSES = [
        MarketingCampaignRecipient::STATUS_PENDING,
        MarketingCampaignRecipient::STATUS_SENDING,
        MarketingCampaignRecipient::STATUS_SENT,
        MarketingCampaignRecipient::STATUS_FAILED,
        MarketingCampaignRecipient::STATUS_SKIPPED,
        MarketingCampaignRecipient::STATUS_CANCELLED,
    ];

    public static function campaignStatuses(): array
    {
        return self::CAMPAIGN_STATUSES;
    }

    public static function recipientStatuses(): array
    {
        return self::RECIPIENT_STATUSES;
    }

    /**
     * Historical sends, scoped by ownership and counted from their frozen rows.
     * Recurring definitions are excluded; each child run is its own report row.
     *
     * @param  array<string, mixed>  $filters
     */
    public function campaigns(User $user, array $filters = []): Builder
    {
        $query = MarketingCampaign::query()
            ->visibleTo($user)
            ->whereNull('recurrence')
            ->with(['template:id,name', 'creator:id,name', 'parent:id,name'])
            ->withCount([
                'recipients as recipient_rows_count',
                'recipients as queued_count' => fn (Builder $q) => $q->whereIn('status', [
                    MarketingCampaignRecipient::STATUS_PENDING,
                    MarketingCampaignRecipient::STATUS_SENDING,
                ]),
                'recipients as sent_recipient_count' => fn (Builder $q) => $q->where('status', MarketingCampaignRecipient::STATUS_SENT),
                'recipients as failed_recipient_count' => fn (Builder $q) => $q->where('status', MarketingCampaignRecipient::STATUS_FAILED),
                'recipients as skipped_recipient_count' => fn (Builder $q) => $q->where('status', MarketingCampaignRecipient::STATUS_SKIPPED),
                'recipients as opened_recipient_count' => fn (Builder $q) => $q->whereNotNull('opened_at'),
                'recipients as clicked_recipient_count' => fn (Builder $q) => $q->whereNotNull('clicked_at'),
                'recipients as current_unsubscribed_count' => fn (Builder $q) => $q
                    ->where('status', MarketingCampaignRecipient::STATUS_SENT)
                    ->whereIn('email', MarketingSuppression::query()
                        ->select('email')
                        ->where('channel', MarketingSuppression::CHANNEL_EMAIL)
                        ->where('reason', MarketingSuppression::REASON_UNSUBSCRIBED)),
            ]);

        $kind = (string) ($filters['kind'] ?? '');

        if ($kind === 'campaign') {
            $query->where('kind', MarketingCampaign::KIND_CAMPAIGN);
        } elseif ($kind === 'quick') {
            $query->whereIn('kind', [MarketingCampaign::KIND_ONE_CLICK, MarketingCampaign::KIND_FOLLOWUP]);
        }

        $status = (string) ($filters['status'] ?? '');

        if (in_array($status, self::CAMPAIGN_STATUSES, true)) {
            $query->where('status', $status);
        }

        $term = trim((string) ($filters['q'] ?? ''));

        if ($term !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $query->whereRaw('name LIKE ? ESCAPE ?', ['%'.$escaped.'%', '\\']);
        }

        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', Carbon::parse($filters['from'])->toDateString());
        }

        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', Carbon::parse($filters['to'])->toDateString());
        }

        return $query->orderByDesc('id');
    }

    /**
     * Daily recorded events for the last complete reporting window, including
     * today. Open and click series stay separate from the sent denominator.
     *
     * @return array{days: list<array{date: string, sent: int, opened: int, clicked: int}>, totals: array{sent: int, opened: int, clicked: int}}
     */
    public function trend(User $user, int $days = 90): array
    {
        $days = max(1, min(365, $days));
        $end = now()->endOfDay();
        $start = now()->subDays($days - 1)->startOfDay();

        $rows = [];

        for ($date = $start->copy(); $date->lte($end); $date = $date->addDay()) {
            $rows[$date->toDateString()] = [
                'date' => $date->toDateString(),
                'sent' => 0,
                'opened' => 0,
                'clicked' => 0,
            ];
        }

        $recipients = fn (): Builder => MarketingCampaignRecipient::query()
            ->whereIn('marketing_campaign_id', function ($query) use ($user): void {
                $query->select('id')->from('marketing_campaigns')->whereNull('recurrence');
                if (! $user->isAdmin()) {
                    $query->where('created_by', $user->id);
                }
            });

        $sent = $recipients()
            ->where('status', MarketingCampaignRecipient::STATUS_SENT)
            ->whereBetween('sent_at', [$start, $end])
            ->selectRaw('DATE(sent_at) as day, count(*) as aggregate')
            ->groupBy('day')
            ->pluck('aggregate', 'day');

        $opened = $recipients()
            ->whereNotNull('opened_at')
            ->whereBetween('opened_at', [$start, $end])
            ->selectRaw('DATE(opened_at) as day, count(*) as aggregate')
            ->groupBy('day')
            ->pluck('aggregate', 'day');

        $clicked = $recipients()
            ->whereNotNull('clicked_at')
            ->whereBetween('clicked_at', [$start, $end])
            ->selectRaw('DATE(clicked_at) as day, count(*) as aggregate')
            ->groupBy('day')
            ->pluck('aggregate', 'day');

        foreach ($rows as $date => &$row) {
            $row['sent'] = (int) ($sent[$date] ?? 0);
            $row['opened'] = (int) ($opened[$date] ?? 0);
            $row['clicked'] = (int) ($clicked[$date] ?? 0);
        }
        unset($row);

        return [
            'days' => array_values($rows),
            'totals' => [
                'sent' => (int) $sent->sum(),
                'opened' => (int) $opened->sum(),
                'clicked' => (int) $clicked->sum(),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function recipients(MarketingCampaign $campaign, array $filters = []): Builder
    {
        $query = MarketingCampaignRecipient::query()
            ->where('marketing_campaign_recipients.marketing_campaign_id', $campaign->id)
            ->leftJoin('marketing_suppressions', 'marketing_suppressions.email', '=', 'marketing_campaign_recipients.email')
            ->select('marketing_campaign_recipients.*')
            ->selectRaw('marketing_suppressions.reason as suppression_reason');

        $status = (string) ($filters['status'] ?? '');

        if (in_array($status, self::RECIPIENT_STATUSES, true)) {
            $query->where('marketing_campaign_recipients.status', $status);
        }

        $term = trim((string) ($filters['q'] ?? ''));

        if ($term !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
            $query->where(function (Builder $q) use ($escaped): void {
                $q->whereRaw('marketing_campaign_recipients.email LIKE ? ESCAPE ?', ['%'.$escaped.'%', '\\'])
                    ->orWhereRaw('marketing_campaign_recipients.name LIKE ? ESCAPE ?', ['%'.$escaped.'%', '\\']);
            });
        }

        return $query->orderBy('marketing_campaign_recipients.id');
    }
}
