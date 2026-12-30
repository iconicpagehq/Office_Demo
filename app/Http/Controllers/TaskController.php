<?php

namespace App\Http\Controllers;

use App\Events\ProjectTaskUpdated;
use App\Http\Controllers\Concerns\RespondsJson;
use App\Models\Customer;
use App\Models\Department;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\TaskComment;
use App\Models\TaskHelpRequest;
use App\Models\TaskSubtask;
use App\Models\User;
use App\Services\TaskService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class TaskController extends Controller
{
    use RespondsJson;
    /**
     * Display Task lists (My Tasks, Created By Me, Team Tasks, Overdue, Daily Done).
     */
    public function index(Request $request, TaskService $taskService)
    {
        $this->authorize('viewAny', Task::class);

        $user = $request->user();
        $isManager = $user->isAdmin() || $user->isManager() || $user->can('tasks.create') || $user->subordinates()->exists();

        // Active tab: 'my' (default), 'created', 'team', 'overdue', 'daily'
        $tab = $request->get('tab', 'my');
        $validTabs = ['my', 'created', 'overdue', 'daily'];
        if ($isManager) {
            $validTabs[] = 'team';
        }
        if (! in_array($tab, $validTabs, true)) {
            $tab = 'my';
        }

        // View mode: 'list' (default), 'cards', or 'kanban'
        $view = $request->get('view', 'list');
        if (! in_array($view, ['list', 'cards', 'kanban'], true)) {
            $view = 'list';
        }

        $query = Task::with([
                'assignee',
                'creator',
                'project',
                'assignments',
                'activityLogs',
                'subtasks' => fn ($q) => $q->with('assignee:id,name,avatar')->orderBy('sort_order')->orderBy('id'),
            ])
            ->withCount([
                'subtasks',
                'subtasks as subtasks_done_count' => fn ($q) => $q->where('is_completed', true),
            ]);

        // Prepare delegation roster and department/team scoping for non-admin managers
        $eligibleEmployees = $taskService->eligibleDelegates($user);
        $teamMemberIds = $eligibleEmployees->pluck('id')->push($user->id)->unique()->all();
        $userDept = strtolower(trim((string) $user->department));

        $applyMyScope = function ($q) use ($user) {
            $q->where(function ($sq) use ($user) {
                $sq->where('assigned_to', $user->id)
                   ->orWhereHas('subtasks', fn ($sub) => $sub->where('assigned_to', $user->id));
            });
        };

        $applyManagerScope = function ($q) use ($teamMemberIds, $user, $userDept) {
            $q->where(function ($sq) use ($teamMemberIds, $user, $userDept) {
                $sq->whereIn('assigned_to', $teamMemberIds)
                   ->orWhere('assigned_by', $user->id)
                   ->orWhereHas('subtasks', fn ($sub) => $sub->whereIn('assigned_to', $teamMemberIds));

                if ($userDept !== '') {
                    $sq->orWhereRaw('LOWER(department) = ?', [$userDept]);
                }
            });
        };

        // Scope by tab
        if ($tab === 'my') {
            $applyMyScope($query);
        } elseif ($tab === 'created') {
            $query->where('assigned_by', $user->id);
        } elseif ($tab === 'daily') {
            $query->where('status', 'completed')
                ->whereDate('completed_at', Carbon::today());
            if (! $user->isAdmin()) {
                if ($isManager) {
                    $applyManagerScope($query);
                } else {
                    $applyMyScope($query);
                }
            }
        } elseif ($tab === 'overdue') {
            $query->overdue();
            if (! $user->isAdmin()) {
                if ($isManager) {
                    $applyManagerScope($query);
                } else {
                    $applyMyScope($query);
                }
            }
        } elseif ($tab === 'team' && $isManager) {
            if (! $user->isAdmin()) {
                $applyManagerScope($query);
            }
        }

        // Employee-level rule: once an employee delegates a task to another user, it is no longer visible to them
        if (! $user->isAdmin() && ! $user->isManager()) {
            $query->where(function ($q) use ($user) {
                $q->where('assigned_to', $user->id)
                    ->orWhereDoesntHave('activityLogs', fn ($log) => $log->where('user_id', $user->id)->where('action', 'delegated'));
            });
        }

        // Filter: Status
        if ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        // Filter: Priority
        if ($request->filled('priority')) {
            $query->where('priority', $request->input('priority'));
        }

        // Filter: Assignee (for team / manager views; matches direct assignee or sub-task assignee)
        if ($request->filled('assigned_to') && in_array($tab, ['team', 'created', 'overdue'], true)) {
            $targetAssigneeId = (int) $request->input('assigned_to');
            $query->where(function ($q) use ($targetAssigneeId) {
                $q->where('assigned_to', $targetAssigneeId)
                  ->orWhereHas('subtasks', fn ($sub) => $sub->where('assigned_to', $targetAssigneeId));
            });
        }

        // Filter: Project
        if ($request->filled('project_id')) {
            $query->where('project_id', $request->input('project_id'));
        }

        // Filter: due date range (either end may be left open; anything that is not a date is ignored)
        foreach (['due_from' => '>=', 'due_to' => '<='] as $key => $operator) {
            $date = (string) $request->input($key);
            if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                $query->whereDate('due_date', $operator, $date);
            }
        }

        // Non-admin visibility guard: own department OR directly assigned / created / sub-task assignee
        $applyNonAdminVisibility = function ($q) use ($userDept, $user) {
            if ($userDept !== '') {
                $q->whereRaw('LOWER(department) = ?', [$userDept])
                  ->orWhere('assigned_to', $user->id)
                  ->orWhere('assigned_by', $user->id)
                  ->orWhereHas('subtasks', fn ($sub) => $sub->where('assigned_to', $user->id))
                  ->orWhere(function ($q2) use ($userDept) {
                      $q2->where(function ($q3) {
                          $q3->whereNull('department')->orWhere('department', '');
                      })->whereHas('assignee', function ($uq) use ($userDept) {
                          $uq->whereRaw('LOWER(department) = ?', [$userDept]);
                      });
                  });
            } else {
                $q->where('assigned_to', $user->id)
                  ->orWhere('assigned_by', $user->id)
                  ->orWhereHas('subtasks', fn ($sub) => $sub->where('assigned_to', $user->id));
            }
        };

        // Filter: Department (Admins can filter any department; non-admins stay scoped to visible tasks and can sub-filter them)
        if ($user->isAdmin()) {
            if ($request->filled('department')) {
                $deptVal = strtolower((string) $request->input('department'));
                $query->where(function ($q) use ($deptVal) {
                    $q->whereRaw('LOWER(department) = ?', [$deptVal])
                      ->orWhereHas('assignee', function ($uq) use ($deptVal) {
                          $uq->whereRaw('LOWER(department) = ?', [$deptVal]);
                      });
                });
            }
        } else {
            $query->where($applyNonAdminVisibility);

            if ($request->filled('department')) {
                $deptVal = strtolower(trim((string) $request->input('department')));
                $query->where(function ($q) use ($deptVal) {
                    $q->whereRaw('LOWER(department) = ?', [$deptVal])
                      ->orWhere(function ($q2) use ($deptVal) {
                          $q2->where(function ($q3) {
                              $q3->whereNull('department')->orWhere('department', '');
                          })->whereHas('assignee', function ($uq) use ($deptVal) {
                              $uq->whereRaw('LOWER(department) = ?', [$deptVal]);
                          });
                      });
                });
            }
        }

        // Search: Task ID, title, project name, description, or outcomes
        if ($request->filled('search')) {
            $rawSearch = trim($request->input('search'));
            $search = '%' . $rawSearch . '%';
            $numericId = preg_replace('/[^0-9]/', '', $rawSearch);

            $query->where(function ($q) use ($search, $numericId, $rawSearch) {
                $q->where('title', 'like', $search)
                  ->orWhere('project_name', 'like', $search)
                  ->orWhere('description', 'like', $search)
                  ->orWhere('expected_outcomes', 'like', $search);

                if (is_numeric($rawSearch)) {
                    $q->orWhere('id', (int) $rawSearch);
                } elseif ($numericId !== '' && is_numeric($numericId)) {
                    $q->orWhere('id', (int) $numericId);
                }
            });
        }

        // Sorting
        $sortBy = $request->input('sort_by', 'created_at');
        $sortDir = strtolower((string) $request->input('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        if (in_array($sortBy, ['created_at', 'due_date', 'priority', 'status', 'progress', 'title'], true)) {
            if ($sortBy === 'priority') {
                $query->orderByRaw("FIELD(priority, 'urgent', 'critical', 'high', 'medium', 'low') {$sortDir}");
            } else {
                $query->orderBy($sortBy, $sortDir);
            }
        } else {
            $query->latest();
        }

        // Per-page pagination
        $perPage = (int) $request->input('per_page', 10);
        // "Show more" asks for a longer first page, in fives, up to 1000.
        if (! in_array($perPage, [10, 15, 25, 50, 100], true) && ! ($perPage > 10 && $perPage <= 1000 && $perPage % 5 === 0)) {
            $perPage = 10;
        }

        $tasks = $query->paginate($perPage)->withQueryString();

        // Calculate summary counters for header badges (Current Month & Active Carryover)
        $startOfMonth = Carbon::now()->startOfMonth();
        $endOfMonth = Carbon::now()->endOfMonth();

        $overdueCountQuery = Task::overdue();
        if (! $user->isAdmin()) {
            if ($isManager) {
                $applyManagerScope($overdueCountQuery);
            } else {
                $applyMyScope($overdueCountQuery);
            }
        }

        $myTotalQuery = Task::query();
        $applyMyScope($myTotalQuery);
        $myInProgressQuery = Task::query()->where('status', 'in_progress');
        $applyMyScope($myInProgressQuery);
        $myInReviewQuery = Task::query()->where('status', 'in_review');
        $applyMyScope($myInReviewQuery);

        $counters = [
            'my_total' => $myTotalQuery
                ->where(function ($q) use ($startOfMonth, $endOfMonth) {
                    $q->whereNotIn('status', ['completed', 'cancelled'])
                      ->orWhereBetween('created_at', [$startOfMonth, $endOfMonth])
                      ->orWhereBetween('due_date', [$startOfMonth->toDateString(), $endOfMonth->toDateString()])
                      ->orWhereBetween('completed_at', [$startOfMonth, $endOfMonth]);
                })
                ->count(),
            'my_in_progress' => $myInProgressQuery->count(),
            'my_in_review' => $myInReviewQuery->count(),
            'my_overdue' => $overdueCountQuery->count(),
            'created_by_me' => Task::where('assigned_by', $user->id)
                ->where(function ($q) use ($startOfMonth, $endOfMonth) {
                    $q->whereNotIn('status', ['completed', 'cancelled'])
                      ->orWhereBetween('created_at', [$startOfMonth, $endOfMonth])
                      ->orWhereBetween('due_date', [$startOfMonth->toDateString(), $endOfMonth->toDateString()])
                      ->orWhereBetween('completed_at', [$startOfMonth, $endOfMonth]);
                })
                ->count(),
            'pending_help' => TaskHelpRequest::where('helper_id', $user->id)->where('status', 'pending')->count(),
        ];

        // For delegation and creation options
        $projects = Project::forUser($user)->orderBy('title')->get(['id', 'title', 'department']);
        $customers = $user->can('client_reporting.manage')
            ? Customer::query()->forUser($user)->orderBy('name')->get(['id', 'name'])
            : collect();

        // Collect active departments and per-department counters
        // Admins see all departments; non-admins see their own department plus any other department present in their visible tasks
        $departmentCounters = [];
        $totalCompanyTasks = 0;
        if ($user->isAdmin()) {
            $departments = Department::where('is_active', true)->orderBy('name')->pluck('name')
                ->merge(Task::whereNotNull('department')->where('department', '!=', '')->distinct()->pluck('department'))
                ->map(fn ($d) => strtolower(trim((string) $d)))
                ->unique()
                ->filter()
                ->values();

            $deptCountsRaw = Task::select('department', DB::raw('count(*) as total'))
                ->whereNotNull('department')
                ->where('department', '!=', '')
                ->where(function ($q) use ($startOfMonth, $endOfMonth) {
                    $q->whereNotIn('status', ['completed', 'cancelled'])
                      ->orWhereBetween('created_at', [$startOfMonth, $endOfMonth])
                      ->orWhereBetween('due_date', [$startOfMonth->toDateString(), $endOfMonth->toDateString()])
                      ->orWhereBetween('completed_at', [$startOfMonth, $endOfMonth]);
                })
                ->groupBy('department')
                ->pluck('total', 'department')
                ->all();

            foreach ($departments as $dept) {
                $lowerD = strtolower($dept);
                $departmentCounters[$lowerD] = 0;
                foreach ($deptCountsRaw as $rawDept => $cnt) {
                    if (strtolower((string) $rawDept) === $lowerD) {
                        $departmentCounters[$lowerD] += (int) $cnt;
                    }
                }
            }

            $totalCompanyTasks = Task::where(function ($q) use ($startOfMonth, $endOfMonth) {
                $q->whereNotIn('status', ['completed', 'cancelled'])
                  ->orWhereBetween('created_at', [$startOfMonth, $endOfMonth])
                  ->orWhereBetween('due_date', [$startOfMonth->toDateString(), $endOfMonth->toDateString()])
                  ->orWhereBetween('completed_at', [$startOfMonth, $endOfMonth]);
            })->count();
        } else {
            $visibleCounterTasks = Task::query()
                ->with('assignee:id,department')
                ->where($applyNonAdminVisibility)
                ->where(function ($q) use ($startOfMonth, $endOfMonth) {
                    $q->whereNotIn('status', ['completed', 'cancelled'])
                      ->orWhereBetween('created_at', [$startOfMonth, $endOfMonth])
                      ->orWhereBetween('due_date', [$startOfMonth->toDateString(), $endOfMonth->toDateString()])
                      ->orWhereBetween('completed_at', [$startOfMonth, $endOfMonth]);
                })
                ->get(['id', 'department', 'assigned_to']);

            foreach ($visibleCounterTasks as $vt) {
                $resolvedDept = strtolower(trim((string) ($vt->department ?: ($vt->assignee?->department ?? ''))));
                if ($resolvedDept === '') {
                    continue;
                }
                $departmentCounters[$resolvedDept] = ($departmentCounters[$resolvedDept] ?? 0) + 1;
            }

            $deptList = collect();
            if ($userDept !== '') {
                $deptList->push($userDept);
                $departmentCounters[$userDept] = $departmentCounters[$userDept] ?? 0;
            }
            foreach (array_keys($departmentCounters) as $d) {
                if (!$deptList->contains($d)) {
                    $deptList->push($d);
                }
            }
            $departments = $deptList->values();
            $totalCompanyTasks = $visibleCounterTasks->count();
        }

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'data' => [
                    'tasks' => $tasks->through(fn (Task $t) => $this->taskSummary($t)),
                    'tab' => $tab,
                    'view' => $view,
                    'counters' => $counters,
                    'is_manager' => $isManager,
                    'assign_others' => \App\Services\TaskRules::canAssignOthers($user),
                    'employees' => $eligibleEmployees->map(fn (User $u) => [
                        'id' => $u->id,
                        'name' => $u->name,
                        'department' => $u->department,
                    ])->values(),
                    'projects' => $projects->map(fn (Project $p) => [
                        'id' => $p->id,
                        'title' => $p->title,
                        'department' => $p->department,
                    ])->values(),
                    'customers' => $customers,
                    'departments' => $departments,
                    'department_counters' => $departmentCounters,
                    'total_company_tasks' => $totalCompanyTasks,
                    'abilities' => [
                        'create' => $user->can('create', Task::class),
                    ],
                ],
            ]);
        }

        // One batch for every assignee on the page; resolving per row would be an N+1 on
        // a list that can hold a hundred tasks.
        $displays = app(\App\Gamification\Frames\Services\FrameDisplayResolver::class)
            ->resolveMany($tasks->getCollection()->pluck('assignee')->filter(), $user);

        return view('tasks.index', compact(
            'tasks',
            'displays',
            'tab',
            'view',
            'counters',
            'isManager',
            'eligibleEmployees',
            'projects',
            'customers',
            'departments',
            'departmentCounters',
            'totalCompanyTasks'
        ));
    }

    /**
     * Store a newly created task.
     * Logged-in user is automatically creator and default assignee.
     */
    public function store(Request $request, TaskService $taskService)
    {
        $this->authorize('create', Task::class);

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'description' => 'nullable|string',
            'expected_outcomes' => 'nullable|string',
            'priority' => ['sometimes', 'required', Rule::in(['low', 'medium', 'high', 'critical', 'urgent'])],
            'start_date' => 'nullable|date',
            'due_date' => 'nullable|date|after_or_equal:start_date',
            'project_id' => 'nullable|exists:projects,id',
            'review_required' => 'nullable|boolean',
            'assigned_to' => 'nullable|exists:users,id',
            'assignment_notes' => 'nullable|string|max:1000',
            'department' => 'nullable|string|max:60',
            'subtasks' => 'nullable|array|max:50',
        ]);

        // Normalize & validate subtask items (accepts either plain strings or {title, assigned_to})
        $rawSubtasks = $request->input('subtasks', []);
        if (is_array($rawSubtasks) && $rawSubtasks !== []) {
            $normalizedSubtasks = [];
            foreach ($rawSubtasks as $idx => $item) {
                if (is_array($item)) {
                    $title = trim((string) ($item['title'] ?? ''));
                    $assignedTo = ! empty($item['assigned_to']) ? (int) $item['assigned_to'] : null;
                    if ($assignedTo !== null && ! User::whereKey($assignedTo)->exists()) {
                        throw \Illuminate\Validation\ValidationException::withMessages([
                            "subtasks.{$idx}.assigned_to" => 'Selected sub-task assignee is invalid.',
                        ]);
                    }
                    if ($title !== '') {
                        $normalizedSubtasks[] = [
                            'title' => mb_substr($title, 0, 255),
                            'assigned_to' => $assignedTo,
                        ];
                    }
                } elseif (is_string($item) && trim($item) !== '') {
                    $normalizedSubtasks[] = [
                        'title' => mb_substr(trim($item), 0, 255),
                        'assigned_to' => null,
                    ];
                }
            }
            $validated['subtasks'] = $normalizedSubtasks;
        }

        $task = $taskService->createTask($request->user(), $validated);
        $this->broadcastProjectTask($task, 'created');
        $task->load(['subtasks' => fn ($q) => $q->with('assignee:id,name,avatar')->orderBy('sort_order')->orderBy('id')])
            ->loadCount([
                'subtasks',
                'subtasks as subtasks_done_count' => fn ($q) => $q->where('is_completed', true),
            ]);

        $redirect = $request->filled('redirect_to') && $request->redirect_to === 'show'
            ? route('tasks.show', $task)
            : route('tasks.index');

        return $this->jsonOrRedirect(
            $request,
            "Task \"{$task->title}\" created successfully.",
            ['task' => $this->taskSummary($task)],
            $redirect
        );
    }

    /**
     * Display detailed task view.
     */
    public function show(Task $task, TaskService $taskService)
    {
        $this->authorize('view', $task);

        $task->load([
            'assignee',
            'creator',
            'project',
            'assignments.assigner',
            'assignments.assignee',
            'activityLogs.user',
            'workLogs.user',
            'collaborators.user',
            'collaborators.addedBy',
            'helpRequests.requester',
            'helpRequests.helper',
            'comments.user',
            'comments.replies.user',
            'attachments.user',
            'reviewActions.reviewer',
            'subtasks' => fn ($q) => $q->with('assignee:id,name,avatar')->orderBy('sort_order')->orderBy('id'),
        ]);

        $eligibleEmployees = $taskService->eligibleDelegates(auth()->user(), $task);
        $projects = Project::forUser(auth()->user())->orderBy('title')->get(['id', 'title', 'department']);

        if (request()->wantsJson() || request()->ajax()) {
            $user = auth()->user();

            return response()->json([
                'success' => true,
                'data' => [
                    'task' => $this->taskFull($task),
                    'employees' => $eligibleEmployees->map(fn (User $u) => [
                        'id' => $u->id,
                        'name' => $u->name,
                        'department' => $u->department,
                    ])->values(),
                    'projects' => $projects->map(fn (Project $p) => [
                        'id' => $p->id,
                        'title' => $p->title,
                        'department' => $p->department,
                    ])->values(),
                    'abilities' => [
                        'update' => $user->can('update', $task),
                        'assign_others' => \App\Services\TaskRules::canAssignOthers($user),
                        'manage' => \App\Services\TaskRules::canManage($user, $task),
                        'delete' => $user->can('delete', $task),
                        'delegate' => $user->can('delegate', $task),
                        'escalate' => $user->can('escalate', $task),
                        'rework' => $user->can('rework', $task),
                        'comment' => $user->can('comment', $task),
                        'request_help' => $user->can('requestHelp', $task),
                        'manage_collaborators' => $user->can('manageCollaborators', $task),
                        'upload_attachment' => $user->can('uploadAttachment', $task),
                        'submit_review' => $user->can('submitReview', $task),
                        'decide_review' => $user->can('decideReview', $task),
                    ],
                ],
            ]);
        }

        $identities = collect([$task->assignee, $task->creator])
            ->merge($task->comments->flatMap(fn ($comment) => array_merge(
                [$comment->user],
                $comment->replies->map(fn ($reply) => $reply->user)->all()
            )))
            ->filter()
            ->unique(fn (User $person) => (int) $person->id)
            ->values();

        $displays = app(\App\Gamification\Frames\Services\FrameDisplayResolver::class)
            ->resolveMany($identities, auth()->user());

        return view('tasks.show', compact('task', 'eligibleEmployees', 'projects', 'displays'));
    }

    /**
     * Update task details.
     */
    public function update(Request $request, Task $task, TaskService $taskService)
    {
        $this->authorize('update', $task);

        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'description' => 'nullable|string',
            'expected_outcomes' => 'nullable|string',
            'priority' => ['sometimes', 'required', Rule::in(['low', 'medium', 'high', 'critical', 'urgent'])],
            'start_date' => 'nullable|date',
            'due_date' => 'nullable|date',
            'progress' => 'nullable|integer|min:0|max:100',
            'project_id' => 'nullable|exists:projects,id',
            'review_required' => 'nullable|boolean',
            'assigned_to' => 'nullable|exists:users,id',
            'department' => 'nullable|string|max:60',
            'status' => ['nullable', 'string', Rule::in([...array_keys(Task::STATUSES), 'pending'])],
        ]);

        $task = $taskService->updateTask($task, $request->user(), $validated);
        $this->broadcastProjectTask($task, 'updated');

        return $this->jsonOrRedirect(
            $request,
            'Task updated successfully.',
            ['task' => $this->taskSummary($task)],
            route('tasks.show', $task)
        );
    }

    /**
     * Delegate task to another eligible employee.
     */
    public function delegate(Request $request, Task $task, TaskService $taskService)
    {
        $this->authorize('delegate', $task);

        $validated = $request->validate([
            'assigned_to' => 'required|exists:users,id',
            'notes' => 'nullable|string|max:1000',
        ]);

        $task = $taskService->delegateTask(
            $task,
            $request->user(),
            (int) $validated['assigned_to'],
            $validated['notes'] ?? null
        );

        return $this->jsonOrRedirect(
            $request,
            "Task successfully delegated to {$task->assignee->name}.",
            ['task' => $this->taskSummary($task)],
            route('tasks.show', $task)
        );
    }

    /**
     * Escalate an active task to Urgent priority by Administrator with a required directive.
     */
    public function escalate(Request $request, Task $task, TaskService $taskService)
    {
        $this->authorize('escalate', $task);

        $validated = $request->validate([
            'reason' => 'required|string|min:3|max:1000',
        ]);

        $task = $taskService->escalateTask(
            $task,
            $request->user(),
            trim($validated['reason'])
        );

        $assigneeName = $task->assignee ? $task->assignee->name : 'the assignee';

        return $this->jsonOrRedirect(
            $request,
            "Task has been escalated to Urgent and direct escalation notice dispatched to {$assigneeName}.",
            ['task' => $this->taskSummary($task)]
        );
    }

    /**
     * Request rework on a task (even after it is completed).
     * Authorized for Task Creator, Department Manager, and Administrators.
     */
    public function rework(Request $request, Task $task, TaskService $taskService)
    {
        $this->authorize('rework', $task);

        $validated = $request->validate([
            'notes' => 'nullable|string|min:3|max:2000',
            'rework_notes' => 'nullable|string|min:3|max:2000',
            'due_date' => 'nullable|date',
        ]);

        $notes = trim((string) ($request->input('rework_notes') ?: $request->input('notes') ?: ''));
        if (mb_strlen($notes) < 3) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'rework_notes' => 'Rework instructions must be at least 3 characters.',
            ]);
        }

        $task = $taskService->requestRework(
            $task,
            $request->user(),
            $notes,
            $validated['due_date'] ?? null
        );

        $assigneeName = $task->assignee ? $task->assignee->name : 'the assignee';

        return $this->jsonOrRedirect(
            $request,
            "Task has been sent back for re-work and notification dispatched to {$assigneeName}.",
            ['task' => $this->taskSummary($task)],
            route('tasks.show', $task)
        );
    }

    /**
     * Request help from an eligible colleague.
     */
    public function requestHelp(Request $request, Task $task, TaskService $taskService)
    {
        $this->authorize('requestHelp', $task);

        $validated = $request->validate([
            'helper_id' => 'required|exists:users,id',
            'message' => 'required|string|max:1000',
        ]);

        $taskService->requestHelp($task, $request->user(), (int) $validated['helper_id'], $validated['message']);

        return $this->jsonOrRedirect($request, 'Help request dispatched successfully.', [], route('tasks.show', $task));
    }

    /**
     * Helper responds (accept / reject) to help request.
     */
    public function respondHelp(Request $request, Task $task, TaskHelpRequest $helpRequest, TaskService $taskService)
    {
        $this->authorize('respondHelp', [$task, $helpRequest]);

        $validated = $request->validate([
            'status' => ['required', Rule::in(['accepted', 'rejected'])],
            'response_notes' => 'nullable|string|max:1000',
        ]);

        $taskService->respondHelp($helpRequest, $request->user(), $validated['status'], $validated['response_notes'] ?? null);

        $action = $validated['status'] === 'accepted' ? 'accepted' : 'declined';
        return $this->jsonOrRedirect($request, "Help request {$action}.", [], route('tasks.show', $task));
    }

    /**
     * Add collaborator to task.
     */
    public function addCollaborator(Request $request, Task $task, TaskService $taskService)
    {
        $this->authorize('manageCollaborators', $task);

        $validated = $request->validate([
            'user_id' => 'required|exists:users,id',
            'role' => 'nullable|string|max:50',
        ]);

        $taskService->addCollaborator($task, $request->user(), (int) $validated['user_id'], $validated['role'] ?? 'collaborator');

        return $this->jsonOrRedirect($request, 'Collaborator added successfully.', [], route('tasks.show', $task));
    }

    /**
     * Remove collaborator from task.
     */
    public function removeCollaborator(Request $request, Task $task, int $collaboratorId, TaskService $taskService)
    {
        $this->authorize('manageCollaborators', $task);

        $taskService->removeCollaborator($task, $request->user(), $collaboratorId);

        return $this->jsonOrRedirect($request, 'Collaborator removed successfully.', [], route('tasks.show', $task));
    }

    /**
     * Post a comment or reply.
     */
    public function addComment(Request $request, Task $task, TaskService $taskService)
    {
        $this->authorize('comment', $task);

        $validated = $request->validate([
            'comment' => 'required|string|max:5000',
            'parent_id' => 'nullable|exists:task_comments,id',
        ]);

        $taskService->addComment($task, $request->user(), $validated['comment'], $validated['parent_id'] ?? null);

        return $this->jsonOrRedirect($request, 'Comment posted.', [], route('tasks.show', $task));
    }

    /**
     * Delete a comment.
     */
    public function deleteComment(Request $request, Task $task, TaskComment $comment)
    {
        $user = $request->user();
        if (! $user->isAdmin() && (int) $comment->user_id !== (int) $user->id) {
            abort(403, 'Unauthorized to delete this comment.');
        }

        $comment->delete();

        return $this->jsonOrRedirect($request, 'Comment deleted.', [], route('tasks.show', $task));
    }

    /**
     * Upload an attachment.
     */
    public function uploadAttachment(Request $request, Task $task, TaskService $taskService)
    {
        $this->authorize('uploadAttachment', $task);

        $request->validate([
            'file' => 'required|file|max:20480|mimes:pdf,doc,docx,xls,xlsx,csv,png,jpg,jpeg,webp,svg,gif,zip,rar,txt,json',
        ]);

        $taskService->uploadAttachment($task, $request->user(), $request->file('file'));

        $redirect = $request->filled('redirect_to')
            ? $request->input('redirect_to')
            : route('tasks.show', $task);

        return $this->jsonOrRedirect($request, 'File attached successfully.', [], $redirect);
    }

    /**
     * Download an attachment.
     */
    public function downloadAttachment(Request $request, Task $task, TaskAttachment $attachment)
    {
        abort_unless((int) $attachment->task_id === (int) $task->id, 404);
        $this->authorize('view', $task);

        if (! Storage::disk('local')->exists($attachment->file_path)) {
            abort(404, 'File not found on storage.');
        }

        return Storage::disk('local')->download($attachment->file_path, $attachment->file_name);
    }

    /**
     * Delete an attachment.
     */
    public function deleteAttachment(Request $request, Task $task, TaskAttachment $attachment, TaskService $taskService)
    {
        abort_unless((int) $attachment->task_id === (int) $task->id, 404);
        $this->authorize('deleteAttachment', [$task, $attachment]);

        $taskService->deleteAttachment($attachment, $request->user());

        return $this->jsonOrRedirect($request, 'Attachment deleted.', [], route('tasks.show', $task));
    }

    /**
     * Submit task for review.
     */
    public function submitForReview(Request $request, Task $task, TaskService $taskService)
    {
        $this->authorize('submitReview', $task);

        $validated = $request->validate([
            'notes' => 'nullable|string|max:1000',
        ]);

        $taskService->submitForReview($task, $request->user(), $validated['notes'] ?? null);

        return $this->jsonOrRedirect(
            $request,
            'Task has been submitted for review.',
            ['task' => $this->taskSummary($task)],
            route('tasks.show', $task)
        );
    }

    /**
     * Reviewer decides (approve / request changes).
     */
    public function decideReview(Request $request, Task $task, TaskService $taskService)
    {
        $this->authorize('decideReview', $task);

        $validated = $request->validate([
            'decision' => ['required', Rule::in(['approved', 'changes_requested'])],
            'notes' => 'nullable|string|max:1000',
        ]);

        $taskService->decideReview($task, $request->user(), $validated['decision'], $validated['notes'] ?? null);

        $label = $validated['decision'] === 'approved' ? 'approved' : 'returned for changes';
        return $this->jsonOrRedirect(
            $request,
            "Task has been {$label}.",
            ['task' => $this->taskSummary($task)],
            route('tasks.show', $task)
        );
    }

    /**
     * Update task status (and optional progress).
     */
    public function updateStatus(Request $request, Task $task, TaskService $taskService)
    {
        $this->authorize('update', $task);

        $validated = $request->validate([
            'status' => ['required', Rule::in(array_keys(Task::STATUSES))],
            'progress' => 'nullable|integer|min:0|max:100',
            'comment' => 'nullable|string|max:1000',
        ]);

        $task = $taskService->updateStatus(
            $task,
            $request->user(),
            $validated['status'],
            isset($validated['progress']) ? (int) $validated['progress'] : null,
            $validated['comment'] ?? null
        );
        $this->broadcastProjectTask($task, 'status_updated');

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'status' => $task->status,
                'status_label' => $task->statusLabel(),
                'status_classes' => $task->statusBadgeClasses(),
                'progress' => $task->progress,
                'is_overdue' => $task->isOverdue(),
                'overdue_badge' => $task->overdueBadgeLabel(),
                'message' => 'Status updated successfully.',
            ]);
        }

        return redirect()->back()->with('success', "Task status updated to {$task->statusLabel()}.");
    }

    /**
     * Quick toggle complete / open.
     */
    public function toggleComplete(Request $request, Task $task)
    {
        $this->authorize('update', $task);

        $user = $request->user();
        $service = app(TaskService::class);
        $completed = ! $task->isCompleted();

        if ($completed) {
            $service->updateStatus($task, $user, 'completed', null, 'Quick toggled to completed');
        } else {
            $previous = $task->activityLogs()
                ->where('action', 'status_changed')
                ->where('new_value', 'completed')
                ->reorder('id', 'desc')
                ->value('old_value');

            $service->updateStatus($task, $user, in_array($previous, ['in_progress', 'pending'], true) ? $previous : 'open', 0, 'Re-opened from checkbox');
            $task->subtasks()->update(['is_completed' => false]);
            $task->refresh()->update(['progress' => 0]);
        }

        $task->refresh();
        $this->broadcastProjectTask($task, 'toggled');
        $label = $completed ? 'completed' : 're-opened';

        if ($request->wantsJson() || $request->ajax()) {
            $payload = [
                'success' => true,
                'task_id' => $task->id,
                'is_completed' => $completed,
                'completed' => $completed,
                'status' => $task->status,
                'message' => "Task marked as {$label}.",
            ];

            if ($task->project_id && $task->project) {
                $proj = $task->project;
                $payload['project_id'] = $proj->id;
                $payload['project_stats'] = [
                    'total' => $proj->tasks()->count(),
                    'completed' => $proj->tasks()->where('status', 'completed')->count(),
                    'percentage' => $proj->completionPercentage(),
                ];
            }

            return response()->json($payload);
        }

        return redirect()->back()->with('success', "Task marked as {$label}.");
    }

    /**
     * Delete a task.
     */
    public function destroy(Request $request, Task $task)
    {
        $this->authorize('delete', $task);

        $title = $task->title;
        $projectId = $task->project_id ? (int) $task->project_id : null;
        $taskId = (int) $task->id;
        $task->delete();
        if ($projectId !== null) {
            try {
                event(new ProjectTaskUpdated($projectId, $taskId, 'deleted'));
            } catch (\Throwable) {
            }
        }

        return $this->jsonOrRedirect(
            $request,
            "Task \"{$title}\" has been deleted.",
            [],
            route('tasks.index')
        );
    }

    /**
     * Fetch the authenticated user's active tasks for the Punch Out modal.
     */
    public function myActiveTasks(Request $request)
    {
        $user = $request->user();
        $today = Carbon::today();

        $tasks = Task::query()
            ->where(function ($q) use ($user) {
                $q->where('assigned_to', $user->id)
                  ->orWhereHas('subtasks', fn ($sub) => $sub->where('assigned_to', $user->id));
            })
            ->where(function ($q) use ($today) {
                $q->whereIn('status', ['open', 'in_progress', 'blocked', 'on_hold', 'in_review'])
                  ->orWhere(function ($sub) use ($today) {
                      $sub->where('status', 'completed')
                          ->where(function ($cQ) use ($today) {
                              $cQ->whereDate('completed_at', $today)
                                 ->orWhere(function ($nullQ) use ($today) {
                                     $nullQ->whereNull('completed_at')
                                           ->whereDate('updated_at', $today);
                                 });
                          });
                  });
            })
            ->select('id', 'title', 'project_name', 'status', 'priority', 'due_date', 'completed_at', 'updated_at')
            ->orderBy('id', 'desc')
            ->get();

        return response()->json([
            'tasks' => $tasks->map(function ($t) use ($today) {
                $isCompleted = $t->status === 'completed';
                $isCompletedToday = $isCompleted && ($t->completed_at ? Carbon::parse($t->completed_at)->isSameDay($today) : true);

                return [
                    'id' => $t->id,
                    'title' => $t->title,
                    'project_name' => $t->project_name ?? '—',
                    'status' => $t->status,
                    'status_label' => $t->statusLabel(),
                    'priority' => $t->priorityLabel(),
                    'priority_classes' => $t->priorityBadgeClasses(),
                    'due_date' => $t->due_date ? Carbon::parse($t->due_date)->format('d M') : null,
                    'is_completed_today' => $isCompletedToday,
                    'is_completed' => $isCompleted,
                ];
            }),
        ]);
    }

    private function userBrief(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => $user->id,
            'name' => $user->name,
            'avatar_url' => $user->avatar_url,
            'initials' => collect(explode(' ', (string) $user->name))
                ->filter()
                ->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))
                ->take(2)
                ->implode(''),
        ];
    }

    private function taskSummary(Task $task): array
    {
        $summary = [
            'id' => $task->id,
            'title' => $task->title,
            'project_id' => $task->project_id,
            'project_name' => $task->project?->title ?? $task->project_name,
            'department' => $task->department,
            'priority' => $task->priority,
            'priority_label' => $task->priorityLabel(),
            'status' => $task->status,
            'status_label' => $task->statusLabel(),
            'progress' => (int) $task->progress,
            'subtasks_total' => $task->subtasks_count ?? ($task->relationLoaded('subtasks') ? $task->subtasks->count() : null),
            'subtasks_done' => $task->subtasks_done_count ?? ($task->relationLoaded('subtasks') ? $task->subtasks->where('is_completed', true)->count() : null),
            'start_date' => optional($task->start_date)->toDateString(),
            'due_date' => optional($task->due_date)->toDateString(),
            'completed_at' => optional($task->completed_at)->toIso8601String(),
            'created_at' => optional($task->created_at)->toIso8601String(),
            'is_overdue' => $task->isOverdue(),
            'overdue_label' => $task->overdueBadgeLabel(),
            'is_escalated' => (bool) $task->is_escalated,
            'escalation_reason' => $task->escalation_reason,
            'review_required' => (bool) $task->review_required,
            'assignee' => $this->userBrief($task->assignee),
            'creator' => $this->userBrief($task->creator),
            'can_update' => auth()->user()?->can('update', $task) ?? false,
            'can_delete' => auth()->user()?->can('delete', $task) ?? false,
            'can_delegate' => auth()->user()?->can('delegate', $task) ?? false,
            'can_escalate' => auth()->user()?->can('escalate', $task) ?? false,
            'can_rework' => auth()->user()?->can('rework', $task) ?? false,
        ];

        if ($task->relationLoaded('subtasks')) {
            $currentUser = auth()->user();
            $canUpdateTask = $currentUser?->can('update', $task) ?? false;
            $summary['subtasks'] = $task->subtasks->map(fn (TaskSubtask $subtask) => [
                'id' => $subtask->id,
                'task_id' => $subtask->task_id,
                'title' => $subtask->title,
                'assigned_to' => $subtask->assigned_to ? (int) $subtask->assigned_to : null,
                'assignee' => $subtask->assignee ? [
                    'id' => $subtask->assignee->id,
                    'name' => $subtask->assignee->name,
                    'avatar_url' => $subtask->assignee->avatar_url,
                ] : null,
                'is_completed' => (bool) $subtask->is_completed,
                'can_toggle' => $currentUser && ($currentUser->can('update', $task) || ($subtask->assigned_to !== null && (int) $subtask->assigned_to === (int) $currentUser->id)),
                'sort_order' => (int) $subtask->sort_order,
            ])->values()->all();
        }

        return $summary;
    }

    private function taskFull(Task $task): array
    {
        $task->loadMissing(['contentPost']);

        return $this->taskSummary($task) + [
            'description' => $task->description,
            'expected_outcomes' => $task->expected_outcomes,
            'rework_notes' => $task->rework_notes,
            'rework_count' => (int) $task->rework_count,
            'is_rework' => $task->status === 'rework',
            'total_seconds_spent' => (int) $task->total_seconds_spent,
            'started_at' => optional($task->started_at)->toIso8601String(),
            'updated_at' => optional($task->updated_at)->toIso8601String(),
            'content_post' => $task->contentPost ? [
                'id' => $task->contentPost->id,
                'title' => $task->contentPost->title,
            ] : null,
            'assignments' => $task->assignments->map(fn ($a) => [
                'id' => $a->id,
                'assigner' => $this->userBrief($a->assigner),
                'assignee' => $this->userBrief($a->assignee),
                'notes' => $a->notes ?? null,
                'created_at' => optional($a->created_at)->toIso8601String(),
            ])->values(),
            'collaborators' => $task->collaborators->map(fn ($c) => [
                'id' => $c->id,
                'user_id' => $c->user_id,
                'role' => $c->role,
                'user' => $this->userBrief($c->user),
                'added_by' => $this->userBrief($c->addedBy),
            ])->values(),
            'help_requests' => $task->helpRequests->map(fn ($h) => [
                'id' => $h->id,
                'status' => $h->status,
                'message' => $h->message,
                'response_notes' => $h->response_notes ?? null,
                'requester' => $this->userBrief($h->requester),
                'helper' => $this->userBrief($h->helper),
                'created_at' => optional($h->created_at)->toIso8601String(),
            ])->values(),
            'comments' => $task->comments->whereNull('parent_id')->map(function ($c) {
                return [
                    'id' => $c->id,
                    'comment' => $c->comment,
                    'parent_id' => $c->parent_id,
                    'user' => $this->userBrief($c->user),
                    'created_at' => optional($c->created_at)->toIso8601String(),
                    'replies' => $c->replies->map(fn ($r) => [
                        'id' => $r->id,
                        'comment' => $r->comment,
                        'user' => $this->userBrief($r->user),
                        'created_at' => optional($r->created_at)->toIso8601String(),
                    ])->values(),
                ];
            })->values(),
            'attachments' => $task->attachments->map(fn ($a) => [
                'id' => $a->id,
                'file_name' => $a->file_name,
                'file_size' => $a->file_size ?? null,
                'user' => $this->userBrief($a->user),
                'created_at' => optional($a->created_at)->toIso8601String(),
            ])->values(),
            'activity_logs' => $task->activityLogs->map(fn ($log) => [
                'id' => $log->id,
                'action' => $log->action,
                'comment' => $log->comment,
                'user' => $this->userBrief($log->user),
                'created_at' => optional($log->created_at)->toIso8601String(),
            ])->values(),
            'review_actions' => $task->reviewActions->map(fn ($r) => [
                'id' => $r->id,
                'decision' => $r->decision ?? null,
                'notes' => $r->notes ?? null,
                'reviewer' => $this->userBrief($r->reviewer),
                'created_at' => optional($r->created_at)->toIso8601String(),
            ])->values(),
        ];
    }

    private function broadcastProjectTask(Task $task, string $action): void
    {
        if (! $task->project_id) {
            return;
        }

        try {
            event(new ProjectTaskUpdated((int) $task->project_id, (int) $task->id, $action));
        } catch (\Throwable) {
        }
    }
}
