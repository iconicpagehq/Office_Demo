<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Department;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Rbac\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ProjectController extends Controller
{
    /**
     * Projects board: every visible project as a card with its task checklist.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Task::class);

        $user = $request->user();
        $projects = Project::query()->forUser($user)->orderBy('title')->get();

        $cards = $projects->map(function (Project $project) use ($user) {
            $taskQuery = $project->tasks()->with(['assignee', 'subtasks']);

            if (! $user->isAdmin()) {
                $taskQuery->where(function ($q) use ($user) {
                    $q->where('assigned_to', $user->id)
                        ->orWhere('assigned_by', $user->id);

                    if ($user->department) {
                        $q->orWhere('department', $user->department);
                    }
                });
            }

            $tasks = $taskQuery
                ->orderByRaw("CASE
                    WHEN status = 'in_progress' THEN 1
                    WHEN status IN ('open', 'pending') THEN 2
                    WHEN status = 'in_review' THEN 3
                    WHEN status = 'completed' THEN 4
                    ELSE 5 END")
                ->orderByRaw('due_date IS NULL, due_date ASC')
                ->get();

            $itemsTotal = 0;
            $itemsDone = 0;

            $taskPayloads = $tasks->map(function (Task $task) use ($user, &$itemsTotal, &$itemsDone) {
                $subtaskCount = $task->subtasks->count();
                $subtaskDone = $task->subtasks->where('is_completed', true)->count();

                if ($subtaskCount > 0) {
                    $itemsTotal += $subtaskCount;
                    $itemsDone += $subtaskDone;
                } else {
                    $itemsTotal += 1;
                    $itemsDone += $task->isCompleted() ? 1 : 0;
                }

                return [
                    'id' => $task->id,
                    'title' => $task->title,
                    'status' => $task->status,
                    'status_label' => $task->statusLabel(),
                    'priority' => $task->priority,
                    'priority_label' => $task->priorityLabel(),
                    'progress' => (int) $task->progress,
                    'due_date' => optional($task->due_date)->toDateString(),
                    'is_overdue' => $task->isOverdue(),
                    'can_update' => $user->can('update', $task),
                    'assignee' => $task->assignee ? [
                        'id' => $task->assignee->id,
                        'name' => $task->assignee->name,
                        'avatar_url' => $task->assignee->avatar_url,
                    ] : null,
                    'subtasks' => $task->subtasks->map(fn ($subtask) => [
                        'id' => $subtask->id,
                        'title' => $subtask->title,
                        'is_completed' => (bool) $subtask->is_completed,
                    ])->values(),
                ];
            })->values();

            return [
                'id' => $project->id,
                'title' => $project->title,
                'description' => $project->description,
                'client_name' => $project->client_name,
                'department' => $project->department,
                'color' => $project->color,
                'status' => $project->status,
                'due_date' => optional($project->due_date)->toDateString(),
                'can_manage' => $project->canBeManagedBy($user),
                'stats' => [
                    'total_tasks' => $tasks->count(),
                    'completed_tasks' => $tasks->filter(fn (Task $task) => $task->isCompleted())->count(),
                    'items_total' => $itemsTotal,
                    'items_done' => $itemsDone,
                    'progress' => $itemsTotal > 0 ? (int) round(($itemsDone / $itemsTotal) * 100) : 0,
                ],
                'tasks' => $taskPayloads,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => [
                'projects' => $cards,
                'departments' => \App\Models\Department::where('is_active', true)->orderBy('name')->pluck('name'),
                'abilities' => [
                    'create' => $user->can('create', Task::class),
                ],
            ],
        ]);
    }

    /**
     * Display a project and its work tasks checklist.
     */
    public function show(Request $request, Project $project)
    {
        $this->authorize('viewAny', Task::class);

        $user = $request->user();

        if (! $project->canBeAccessedBy($user)) {
            abort(403, 'Access denied. You do not have permission to view projects from another department.');
        }

        $isManager = $user->isAdmin() || $user->isManager() || $user->can('tasks.create') || $user->subordinates()->exists();
        $customers = Customer::query()->forUser($user)->orderBy('name')->get(['id', 'name']);

        // Assignable staff for Add/Edit task modals
        $employeeQuery = User::active()->with('roles')
            ->where(function ($q) {
                $q->whereNull('department')
                    ->orWhereRaw('LOWER(department) != ?', ['sales']);
            });

        if (! $user->isAdmin()) {
            $employeeQuery->where(function ($q) use ($user) {
                $q->where('manager_id', $user->id)
                    ->orWhere('id', $user->id);
                if ($user->department) {
                    $q->orWhere('department', $user->department);
                }
            });
        } else {
            $employeeQuery->where(function ($q) use ($user) {
                $q->whereDoesntHave('roles', fn ($r) => $r->where('name', \App\Rbac\Rbac::ADMIN_ROLE))
                    ->orWhere('id', $user->id);
            });
        }

        $employees = $employeeQuery->orderBy('name')->get();

        // Business rule: Regular employees cannot assign tasks to managers or administrators
        if (! $user->isAdmin() && ! $user->isManager()) {
            $employees = $employees->filter(function ($emp) use ($user) {
                if ($emp->id === $user->id) {
                    return true;
                }
                if ($user->manager_id && (int) $emp->id === (int) $user->manager_id) {
                    return false;
                }
                if ($emp->isManager() || $emp->isAdmin()) {
                    return false;
                }
                return true;
            })->values();
        }
        $departments = Department::where('is_active', true)->orderBy('name')->pluck('name');
        if ($departments->isEmpty()) {
            $departments = User::active()->whereNotNull('department')->distinct()->pluck('department');
        }

        // Tasks query for this project
        $taskQuery = $project->tasks()->with([
                'assignee',
                'creator',
                'workLogs',
                'attachments.user',
                'subtasks' => fn ($q) => $q->orderBy('sort_order')->orderBy('id'),
            ])
            ->withCount([
                'subtasks',
                'subtasks as subtasks_done_count' => fn ($q) => $q->where('is_completed', true),
            ]);

        // Non-admins only see tasks belonging to their department/team
        if (! $user->isAdmin()) {
            $teamMemberIds = $employees->pluck('id')->push($user->id)->unique()->all();
            $taskQuery->where(function ($q) use ($teamMemberIds, $user) {
                $q->whereIn('assigned_to', $teamMemberIds)
                  ->orWhere('assigned_by', $user->id);
                if ($user->department) {
                    $q->orWhere('department', $user->department);
                }
            });
        }

        if ($request->filled('status')) {
            $taskQuery->where('status', $request->input('status'));
        }

        if ($request->filled('priority')) {
            $taskQuery->where('priority', $request->input('priority'));
        }

        if ($request->filled('assigned_to')) {
            $taskQuery->where('assigned_to', $request->input('assigned_to'));
        }

        if ($request->filled('search')) {
            $rawSearch = trim($request->input('search'));
            $search = '%' . $rawSearch . '%';
            $numericId = preg_replace('/[^0-9]/', '', $rawSearch);

            $taskQuery->where(function ($q) use ($search, $numericId, $rawSearch) {
                $q->where('title', 'like', $search)
                    ->orWhere('description', 'like', $search);

                if (is_numeric($rawSearch)) {
                    $q->orWhere('id', (int) $rawSearch);
                } elseif ($numericId !== '' && is_numeric($numericId)) {
                    $q->orWhere('id', (int) $numericId);
                }
            });
        }

        // Metrics scoped to this user's visible tasks
        $statsQuery = (clone $taskQuery);
        $totalTasks = (clone $statsQuery)->count();
        $completedTasks = (clone $statsQuery)->where('status', 'completed')->count();
        $pendingTasks = (clone $statsQuery)->where('status', 'pending')->count();
        $inProgressTasks = (clone $statsQuery)->where('status', 'in_progress')->count();
        $completion = $totalTasks > 0 ? (int) round(($completedTasks / $totalTasks) * 100) : 0;

        $perPage = (int) $request->input('per_page', 10);
        if (! in_array($perPage, [10, 15, 25, 50, 100], true)) {
            $perPage = 10;
        }

        $tasks = $taskQuery->orderByRaw("CASE 
                WHEN status = 'in_progress' THEN 1 
                WHEN status = 'pending' THEN 2 
                WHEN status = 'completed' THEN 3 
                ELSE 4 END")
            ->orderByRaw("due_date IS NULL, due_date ASC")
            ->latest('id')
            ->paginate($perPage)
            ->withQueryString();

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'data' => [
                    'project' => [
                        'id' => $project->id,
                        'title' => $project->title,
                        'description' => $project->description,
                        'client_name' => $project->client_name,
                        'department' => $project->department,
                        'color' => $project->color,
                        'status' => $project->status,
                        'due_date' => optional($project->due_date)->toDateString(),
                        'customer_id' => $project->customer_id,
                        'client_visible' => (bool) $project->client_visible,
                        'client_update' => $project->client_update,
                        'created_at' => optional($project->created_at)->toIso8601String(),
                        'can_manage' => $project->canBeManagedBy($user),
                    ],
                    'tasks' => $tasks->through(fn (Task $t) => [
                        'id' => $t->id,
                        'title' => $t->title,
                        'status' => $t->status,
                        'status_label' => $t->statusLabel(),
                        'priority' => $t->priority,
                        'priority_label' => $t->priorityLabel(),
                        'progress' => (int) $t->progress,
                        'subtasks_total' => (int) $t->subtasks_count,
                        'subtasks_done' => (int) $t->subtasks_done_count,
                        'subtasks' => $t->subtasks->map(fn ($subtask) => [
                            'id' => $subtask->id,
                            'task_id' => $subtask->task_id,
                            'title' => $subtask->title,
                            'is_completed' => (bool) $subtask->is_completed,
                            'sort_order' => (int) $subtask->sort_order,
                        ])->values(),
                        'due_date' => optional($t->due_date)->toDateString(),
                        'is_overdue' => $t->isOverdue(),
                        'can_update' => $user->can('update', $t),
                        'assignee' => $t->assignee ? [
                            'id' => $t->assignee->id,
                            'name' => $t->assignee->name,
                            'avatar_url' => $t->assignee->avatar_url,
                        ] : null,
                    ]),
                    'employees' => $employees->map(fn (User $u) => [
                        'id' => $u->id,
                        'name' => $u->name,
                        'department' => $u->department,
                    ])->values(),
                    'departments' => $departments,
                    'customers' => $customers,
                    'is_manager' => $isManager,
                    'abilities' => [
                        'create' => $user->can('create', Task::class),
                    ],
                    'stats' => [
                        'total' => $totalTasks,
                        'completed' => $completedTasks,
                        'pending' => $pendingTasks,
                        'in_progress' => $inProgressTasks,
                        'completion' => $completion,
                    ],
                ],
            ]);
        }

        return view('projects.show', compact(
            'project',
            'tasks',
            'employees',
            'departments',
            'customers',
            'isManager',
            'perPage',
            'totalTasks',
            'completedTasks',
            'pendingTasks',
            'inProgressTasks',
            'completion'
        ));
    }

    /**
     * Store a newly created project.
     */
    public function store(Request $request)
    {
        $this->authorize('create', Task::class);

        $user = $request->user();
        $canManagePortal = $user->can('client_reporting.manage');
        $rules = [
            'title' => 'required|string|max:150',
            'description' => 'nullable|string',
            'client_name' => 'nullable|string|max:150',
            'department' => 'nullable|string|max:60',
            'color' => 'nullable|string|in:indigo,violet,emerald,amber,rose,sky',
            'due_date' => 'nullable|date',
            'status' => 'nullable|in:active,completed,on_hold,archived',
        ];

        if ($canManagePortal) {
            $rules['customer_id'] = 'nullable|integer|exists:customers,id';
            $rules['client_visible'] = 'nullable|boolean';
            $rules['client_update'] = 'nullable|string|max:5000';
        } elseif ($request->hasAny(['customer_id', 'client_visible', 'client_update', 'client_updated_at'])) {
            abort(403, 'Client portal settings require client reporting access.');
        }

        $validated = $request->validate($rules);
        $department = $user->isAdmin() ? ($validated['department'] ?? null) : $user->department;

        $attributes = [
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'client_name' => $validated['client_name'] ?? null,
            'department' => $department,
            'color' => $validated['color'] ?? 'indigo',
            'due_date' => $validated['due_date'] ?? null,
            'status' => $validated['status'] ?? 'active',
            'created_by' => $user->id,
        ];

        if ($canManagePortal) {
            $customerId = $validated['customer_id'] ?? null;
            if ($customerId !== null) {
                $customer = Customer::query()->forUser($user)->find($customerId);
                if ($customer === null) {
                    throw ValidationException::withMessages(['customer_id' => 'Select a customer you are authorized to manage.']);
                }
                $attributes['client_name'] = $attributes['client_name'] ?: $customer->name;
            }

            $clientVisible = (bool) ($validated['client_visible'] ?? false);
            if ($clientVisible && $customerId === null) {
                throw ValidationException::withMessages(['client_visible' => 'Select a customer before sharing this project in the client portal.']);
            }

            $clientUpdate = trim((string) ($validated['client_update'] ?? '')) ?: null;
            $attributes['customer_id'] = $customerId;
            $attributes['client_visible'] = $clientVisible;
            $attributes['client_update'] = $clientUpdate;
            $attributes['client_updated_at'] = $clientUpdate !== null ? now() : null;
        }

        $project = Project::create($attributes);

        if ($canManagePortal) {
            AuditLogger::record('project_client_portal_updated', 'projects', $project->getKey(), null, [
                'customer_id' => $project->customer_id,
                'client_visible' => $project->client_visible,
                'client_update' => $project->client_update,
                'client_updated_at' => $project->client_updated_at?->toDateTimeString(),
            ]);
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'project' => $project,
                'message' => "Project \"{$project->title}\" created successfully.",
            ]);
        }

        return redirect()->route('tasks.index')->with('success', "Project \"{$project->title}\" created successfully.");
    }

    /**
     * Update an existing project.
     */
    public function update(Request $request, Project $project)
    {
        $this->authorize('create', Task::class);

        $user = $request->user();
        if (! $project->canBeManagedBy($user)) {
            abort(403, 'Access denied. You can only edit projects belonging to your department.');
        }

        $canManagePortal = $user->can('client_reporting.manage');
        $rules = [
            'title' => 'required|string|max:150',
            'description' => 'nullable|string',
            'client_name' => 'nullable|string|max:150',
            'department' => 'nullable|string|max:60',
            'color' => 'nullable|string|in:indigo,violet,emerald,amber,rose,sky',
            'due_date' => 'nullable|date',
            'status' => 'required|in:active,completed,on_hold,archived',
        ];

        if ($canManagePortal) {
            $rules['customer_id'] = 'nullable|integer|exists:customers,id';
            $rules['client_visible'] = 'nullable|boolean';
            $rules['client_update'] = 'nullable|string|max:5000';
        } elseif ($request->hasAny(['customer_id', 'client_visible', 'client_update', 'client_updated_at'])) {
            abort(403, 'Client portal settings require client reporting access.');
        }

        $validated = $request->validate($rules);
        unset($validated['customer_id'], $validated['client_visible'], $validated['client_update']);

        if (! $user->isAdmin() && $project->department) {
            unset($validated['department']);
        }

        $oldPortal = [
            'customer_id' => $project->customer_id,
            'client_visible' => (bool) $project->client_visible,
            'client_update' => $project->client_update,
            'client_updated_at' => $project->client_updated_at?->toDateTimeString(),
        ];

        if ($canManagePortal) {
            $customerId = $request->has('customer_id')
                ? ($request->input('customer_id') !== null && $request->input('customer_id') !== '' ? (int) $request->input('customer_id') : null)
                : $project->customer_id;
            if ($customerId !== null && $request->has('customer_id')) {
                $customer = Customer::query()->forUser($user)->find($customerId);
                if ($customer === null) {
                    throw ValidationException::withMessages(['customer_id' => 'Select a customer you are authorized to manage.']);
                }
            }

            $clientVisible = $request->boolean('client_visible');
            if ($clientVisible && $customerId === null) {
                throw ValidationException::withMessages(['client_visible' => 'Select a customer before sharing this project in the client portal.']);
            }

            $clientUpdate = trim((string) $request->input('client_update')) ?: null;
            $clientUpdatedAt = $project->client_updated_at;
            if ($clientUpdate !== $project->client_update) {
                $clientUpdatedAt = $clientUpdate !== null ? now() : null;
            }

            $validated['customer_id'] = $customerId;
            $validated['client_visible'] = $clientVisible;
            $validated['client_update'] = $clientUpdate;
            $validated['client_updated_at'] = $clientUpdatedAt;
        }

        $project->update($validated);

        if ($canManagePortal) {
            $newPortal = [
                'customer_id' => $project->customer_id,
                'client_visible' => (bool) $project->client_visible,
                'client_update' => $project->client_update,
                'client_updated_at' => $project->client_updated_at?->toDateTimeString(),
            ];
            if ($oldPortal !== $newPortal) {
                AuditLogger::record('project_client_portal_updated', 'projects', $project->getKey(), $oldPortal, $newPortal);
            }
        }

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'project' => $project,
                'message' => "Project \"{$project->title}\" updated successfully.",
            ]);
        }

        return back()->with('success', "Project \"{$project->title}\" updated successfully.");
    }

    /**
     * Delete a project.
     */
    public function destroy(Request $request, Project $project)
    {
        $this->authorize('create', Task::class);

        if (! $project->canBeManagedBy($request->user())) {
            abort(403, 'Access denied. You can only delete projects belonging to your department.');
        }

        $title = $project->title;
        $project->delete();

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "Project \"{$title}\" deleted successfully.",
            ]);
        }

        return redirect()->route('tasks.index')->with('success', "Project \"{$title}\" deleted successfully.");
    }
}
