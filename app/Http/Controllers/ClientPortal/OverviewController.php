<?php

namespace App\Http\Controllers\ClientPortal;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\ClientPortalQueryService;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OverviewController extends Controller
{
    public function index(Request $request, ClientPortalQueryService $portal): View
    {
        $user = $request->user();
        $customers = $portal->eligibleCustomers($user);
        $customerId = $portal->resolveCustomerId($user, $request->query('customer'));
        $selectedCustomer = $customerId === null ? null : $customers->firstWhere('id', $customerId);

        $projects = $portal->projects($user, $customerId)->get();
        $socialQuery = $portal->socialPosts($user, $customerId);

        $publishedCount = (clone $socialQuery)->where('content_posts.status', 'published')->count();
        $upcomingCount = (clone $socialQuery)
            ->where('content_posts.status', 'scheduled')
            ->whereNotNull('content_posts.scheduled_at')
            ->where('content_posts.scheduled_at', '>=', now())
            ->count();

        $recentProjects = $projects
            ->sortByDesc(fn (Project $project) => ($project->client_updated_at ?? $project->created_at ?? $project->due_date)?->getTimestamp() ?? 0)
            ->take(5)
            ->values();
        $recentPosts = (clone $socialQuery)->limit(5)->get();
        $recentInvoices = $portal->invoices($user, $customerId)->limit(4)->get();

        return view('client_portal.dashboard', [
            'customers' => $customers,
            'customerId' => $customerId,
            'selectedCustomer' => $selectedCustomer,
            'projects' => $projects,
            'recentProjects' => $recentProjects,
            'recentPosts' => $recentPosts,
            'recentInvoices' => $recentInvoices,
            'projectCount' => $projects->count(),
            'averageProgress' => $projects->isEmpty()
                ? 0
                : (int) round($projects->avg(fn (Project $project) => $project->completionPercentageFromCounts(
                    (int) $project->total_tasks_count,
                    (int) $project->completed_tasks_count
                ))),
            'publishedCount' => $publishedCount,
            'upcomingCount' => $upcomingCount,
        ]);
    }
}
