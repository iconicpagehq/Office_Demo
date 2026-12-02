<?php

namespace App\Http\Controllers;

use App\Exports\MarketingCampaignReportExport;
use App\Exports\MarketingRecipientReportExport;
use App\Models\MarketingCampaign;
use App\Services\MarketingReportService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Excel as ExcelWriter;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MarketingReportController extends Controller
{
    private const STATUS_LABELS = [
        MarketingCampaign::STATUS_DRAFT => 'Draft',
        MarketingCampaign::STATUS_SCHEDULED => 'Scheduled',
        MarketingCampaign::STATUS_SENDING => 'Sending',
        MarketingCampaign::STATUS_SENT => 'Sent',
        MarketingCampaign::STATUS_PAUSED => 'Paused',
        MarketingCampaign::STATUS_FAILED => 'Failed',
    ];

    public function index(Request $request, MarketingReportService $reports): View|JsonResponse
    {
        $filters = $this->filters($request);
        $trend = $reports->trend($request->user());
        $campaigns = $reports->campaigns($request->user(), $filters)
            ->paginate(25)
            ->withQueryString();

        if ($request->wantsJson() || $request->ajax()) {
            $kindLabels = [
                MarketingCampaign::KIND_CAMPAIGN => 'Campaign',
                MarketingCampaign::KIND_ONE_CLICK => 'One-click',
                MarketingCampaign::KIND_FOLLOWUP => 'Bulk follow-up',
            ];

            $campaigns->through(fn (MarketingCampaign $campaign) => [
                'id' => $campaign->id,
                'name' => $campaign->name,
                'kind' => $campaign->kind,
                'kind_label' => $kindLabels[$campaign->kind] ?? $campaign->kind,
                'status' => $campaign->status,
                'status_label' => self::STATUS_LABELS[$campaign->status] ?? ucfirst((string) $campaign->status),
                'template_name' => $campaign->template?->name ?? ($campaign->template_snapshot['name'] ?? null),
                'creator_name' => $campaign->creator?->name,
                'created_at' => $campaign->created_at?->toIso8601String(),
                'created_date' => $campaign->created_at?->format('d M Y'),
                'recipient_rows_count' => (int) $campaign->recipient_rows_count,
                'queued_count' => (int) $campaign->queued_count,
                'sent_recipient_count' => (int) $campaign->sent_recipient_count,
                'failed_recipient_count' => (int) $campaign->failed_recipient_count,
                'pre_queue_skipped_count' => (int) $campaign->pre_queue_skipped_count,
                'open_tracking' => (bool) $campaign->open_tracking,
                'click_tracking' => (bool) $campaign->click_tracking,
                'opened_recipient_count' => (int) $campaign->opened_recipient_count,
                'clicked_recipient_count' => (int) $campaign->clicked_recipient_count,
                'current_unsubscribed_count' => (int) $campaign->current_unsubscribed_count,
            ]);

            return response()->json([
                'success' => true,
                'data' => $campaigns,
                'filters' => $filters,
                'statuses' => self::STATUS_LABELS,
                'trend' => $trend,
            ]);
        }

        return view('marketing.reports', [
            'campaigns' => $campaigns,
            'filters' => $filters,
            'statuses' => self::STATUS_LABELS,
            'trend' => $trend,
        ]);
    }

    public function export(Request $request, MarketingReportService $reports): BinaryFileResponse
    {
        $filters = $this->filters($request);
        $format = $this->format($request);

        return Excel::download(
            new MarketingCampaignReportExport($reports->campaigns($request->user(), $filters)),
            'marketing-sends-'.now()->format('Y-m-d-His').'.'.$format,
            $format === 'csv' ? ExcelWriter::CSV : ExcelWriter::XLSX,
        );
    }

    public function recipientsExport(Request $request, MarketingCampaign $campaign, MarketingReportService $reports): BinaryFileResponse
    {
        abort_unless($campaign->visibleTo($request->user()), 403, 'That campaign is not yours to export.');

        $filters = $this->filters($request, recipients: true);
        $format = $this->format($request);

        return Excel::download(
            new MarketingRecipientReportExport($reports->recipients($campaign, $filters)),
            sprintf('marketing-campaign-%d-recipients-%s.%s', $campaign->id, now()->format('Y-m-d-His'), $format),
            $format === 'csv' ? ExcelWriter::CSV : ExcelWriter::XLSX,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function filters(Request $request, bool $recipients = false): array
    {
        return $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'kind' => ['nullable', Rule::in(['campaign', 'quick'])],
            'status' => ['nullable', Rule::in($recipients
                ? MarketingReportService::recipientStatuses()
                : MarketingReportService::campaignStatuses())],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
    }

    private function format(Request $request): string
    {
        $format = (string) $request->validate([
            'format' => ['nullable', Rule::in(['csv', 'xlsx'])],
        ])['format'] ?: 'csv';

        return $format;
    }
}
