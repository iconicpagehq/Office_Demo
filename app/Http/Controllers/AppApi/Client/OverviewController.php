<?php

namespace App\Http\Controllers\AppApi\Client;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\ContentMonthlyPlan;
use App\Models\ContentPost;
use App\Models\Invoice;
use App\Models\InvoicePayment;
use App\Models\Project;
use App\Services\ClientPortalQueryService;
use Illuminate\Http\Request;

class OverviewController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    public function index(Request $request, ClientPortalQueryService $portal)
    {
        $user = $request->user();
        $customers = $portal->eligibleCustomers($user);
        $customerId = $portal->resolveCustomerId($user, $request->query('customer'));

        $projects = $portal->projects($user, $customerId)->get();
        $socialQuery = $portal->socialPosts($user, $customerId);

        $publishedCount = (clone $socialQuery)->where('content_posts.status', 'published')->count();
        $upcomingCount = (clone $socialQuery)
            ->where('content_posts.status', 'scheduled')
            ->whereNotNull('content_posts.scheduled_at')
            ->where('content_posts.scheduled_at', '>=', now())
            ->count();

        // Only plans still waiting on the client; one already sent back is the team's move.
        $awaitingCount = (clone $socialQuery)
            ->where('content_posts.status', 'pending_review')
            ->whereIn('content_posts.monthly_plan_id', ContentMonthlyPlan::where('status', ContentMonthlyPlan::SENT)->select('id'))
            ->count();
        $weekCount = (clone $socialQuery)
            ->where('content_posts.status', 'scheduled')
            ->whereBetween('content_posts.scheduled_at', [now()->startOfWeek(), now()->endOfWeek()])
            ->count();

        $recentProjects = $projects
            ->sortByDesc(fn (Project $project) => ($project->client_updated_at ?? $project->created_at ?? $project->due_date)?->getTimestamp() ?? 0)
            ->take(5)
            ->values();

        $recentPosts = (clone $socialQuery)->limit(5)->get();
        $recentInvoices = $portal->invoices($user, $customerId)->limit(4)->get();

        $invoiceRows = $portal->invoices($user, $customerId)
            ->reorder()
            ->select(['invoices.id', 'invoices.total_amount', 'invoices.status'])
            ->get();

        $paidByInvoice = InvoicePayment::query()
            ->whereIn('invoice_id', $invoiceRows->pluck('id'))
            ->selectRaw('invoice_id, SUM(amount) as paid_total')
            ->groupBy('invoice_id')
            ->pluck('paid_total', 'invoice_id');

        $invoicedTotal = (float) $invoiceRows->sum('total_amount');
        $paidTotal = (float) $paidByInvoice->sum();
        $outstandingTotal = (float) $invoiceRows
            ->reject(fn ($invoice) => $invoice->status === 'cancelled')
            ->sum(fn ($invoice) => max(0, (float) $invoice->total_amount - (float) ($paidByInvoice[$invoice->id] ?? 0)));

        $averageProgress = $projects->isEmpty()
            ? 0
            : (int) round($projects->avg(fn (Project $project) => $project->completionPercentageFromCounts(
                (int) $project->total_tasks_count,
                (int) $project->completed_tasks_count
            )));

        return $this->sendResponse([
            'customers' => $customers,
            'selected_customer_id' => $customerId,
            'projects' => [
                'count' => $projects->count(),
                'average_progress' => $averageProgress,
                'recent' => $recentProjects->map(fn (Project $project) => $this->projectPayload($project))->values(),
            ],
            'content' => [
                'published' => $publishedCount,
                'upcoming' => $upcomingCount,
                'awaiting_approval' => $awaitingCount,
                'this_week' => $weekCount,
                'recent' => $recentPosts->map(fn (ContentPost $post) => $this->contentPostPayload($post, '/api/v1/client/media'))->values(),
            ],
            'invoices' => [
                'count' => $invoiceRows->count(),
                'invoiced' => round($invoicedTotal, 2),
                'paid' => round($paidTotal, 2),
                'outstanding' => round($outstandingTotal, 2),
                'recent' => $recentInvoices->map(fn (Invoice $invoice) => $this->invoicePayload($invoice))->values(),
            ],
        ], 'Dashboard loaded.');
    }
}