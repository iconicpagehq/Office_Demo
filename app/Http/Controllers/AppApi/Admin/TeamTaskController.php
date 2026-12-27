<?php

namespace App\Http\Controllers\AppApi\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\Task;
use App\Models\User;
use App\Rbac\Rbac;
use Illuminate\Http\Request;

/**
 * "What is my team working on?" for the admin app.
 *
 * Its own controller because the web Team screen is closed to admins (they are
 * employers, not team members, in Gate::before).
 */
class TeamTaskController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    public function index(Request $request)
    {
        $members = User::query()
            ->where('is_active', true)
            ->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', [Rbac::ADMIN_ROLE, 'client_reporting']))
            ->when($request->filled('department'), fn ($q) => $q->where('department', $request->query('department')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $like = '%'.$request->query('search').'%';
                $q->where(fn ($w) => $w->where('name', 'like', $like)->orWhere('email', 'like', $like));
            })
            ->orderBy('name')
            ->paginate($this->perPage($request, 50));

        $ids = $members->getCollection()->pluck('id');

        $count = fn ($query) => $query->whereIn('assigned_to', $ids)
            ->groupBy('assigned_to')
            ->selectRaw('assigned_to, count(*) as aggregate')
            ->pluck('aggregate', 'assigned_to');

        $byStatus = Task::query()->whereIn('assigned_to', $ids)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->groupBy('assigned_to', 'status')
            ->selectRaw('assigned_to, status, count(*) as aggregate')
            ->get()
            ->groupBy('assigned_to');

        $overdue = $count(Task::query()->overdue());
        $completed = $count(Task::query()->where('status', 'completed')->where('completed_at', '>=', now()->startOfMonth()));

        $items = $members->getCollection()->map(function (User $user) use ($byStatus, $overdue, $completed) {
            $statuses = $byStatus->get($user->id, collect())->pluck('aggregate', 'status');

            return $this->userBrief($user) + [
                'tasks' => [
                    'active' => (int) $statuses->sum(),
                    'open' => (int) ($statuses['open'] ?? 0),
                    'in_progress' => (int) ($statuses['in_progress'] ?? 0),
                    'in_review' => (int) ($statuses['in_review'] ?? 0),
                    'blocked' => (int) ($statuses['blocked'] ?? 0),
                    'overdue' => (int) ($overdue[$user->id] ?? 0),
                    'completed_this_month' => (int) ($completed[$user->id] ?? 0),
                ],
            ];
        })->values()->all();

        return $this->paginated($members, $items, 'Team loaded.');
    }

    public function tasks(Request $request, User $user)
    {
        $tasks = Task::with(['assignee', 'creator', 'project'])
            ->where('assigned_to', $user->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->boolean('overdue'), fn ($q) => $q->overdue())
            ->latest()
            ->paginate($this->perPage($request));

        return $this->sendResponse([
            'member' => $this->userBrief($user),
            'items' => $tasks->getCollection()->map(fn (Task $task) => $this->taskPayload($task))->values()->all(),
            'pagination' => [
                'current_page' => $tasks->currentPage(),
                'per_page' => $tasks->perPage(),
                'total' => $tasks->total(),
                'last_page' => $tasks->lastPage(),
                'has_more' => $tasks->hasMorePages(),
            ],
        ], 'Member tasks loaded.');
    }
}
