<?php

namespace App\Http\Controllers\ClientPortal;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Services\ClientPortalQueryService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class ProjectController extends Controller
{
    public function index(Request $request, ClientPortalQueryService $portal): View
    {
        $validated = $request->validate([
            'customer' => 'nullable',
            'search' => 'nullable|string|max:100',
            'status' => 'nullable|in:active,completed,on_hold',
        ]);

        $user = $request->user();
        $customers = $portal->eligibleCustomers($user);
        $customerId = $portal->resolveCustomerId($user, $validated['customer'] ?? null);
        $search = trim((string) ($validated['search'] ?? ''));
        $status = $validated['status'] ?? null;

        $projects = $portal->projects($user, $customerId)
            ->when($search !== '', function (Builder $query) use ($search) {
                $query->where(function (Builder $searchQuery) use ($search) {
                    $searchQuery
                        ->where('projects.title', 'like', "%{$search}%")
                        ->orWhere('projects.client_update', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn (Builder $customerQuery) => $customerQuery->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($status !== null, fn (Builder $query) => $query->where('projects.status', $status))
            ->orderByDesc('projects.client_updated_at')
            ->orderByDesc('projects.id')
            ->paginate(9)
            ->withQueryString();

        return view('client_portal.projects.index', [
            'customers' => $customers,
            'customerId' => $customerId,
            'projects' => $projects,
            'search' => $search,
            'status' => $status,
        ]);
    }

    public function show(Request $request, int $project, ClientPortalQueryService $portal): View
    {
        $project = $portal->findProject($request->user(), $project);

        return view('client_portal.projects.show', [
            'project' => $project,
            'progress' => $project->completionPercentageFromCounts(
                (int) $project->total_tasks_count,
                (int) $project->completed_tasks_count
            ),
        ]);
    }
}
