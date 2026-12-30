<?php

namespace App\Http\Controllers;

use App\Models\Customer;
use App\Models\Department;
use App\Models\Invoice;
use App\Models\Project;
use App\Models\ProjectDeliverable;
use App\Models\ProjectMilestone;
use App\Models\ProjectPayment;
use App\Models\ProjectUpdate;
use App\Models\Task;
use App\Models\User;
use App\Rbac\AuditLogger;
use App\Services\ProjectInvoiceService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ProjectController extends Controller
{
    /**
     * Projects overview: KPI strip, client grouping, delivery/payment tracking, and task checklists.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $this->authorizeProjectView($user);
        $canViewFinance = $this->canViewFinance($user);
        $period = $request->string('period', 'all')->trim()->value() ?: 'all';

        $projects = Project::query()
            ->forUser($user)
            ->with([
                'customer:id,name,company',
                'members:id,name,email,avatar,department,designation',
                'payments',
            ])
            ->orderBy('title')
            ->get();

        $periodStart = match ($period) {
            'today' => Carbon::today(),
            'month' => Carbon::now()->startOfMonth(),
            'quarter' => Carbon::now()->startOfQuarter(),
            'year' => Carbon::now()->startOfYear(),
            default => null,
        };

        $overviewCounts = [
            'in_progress' => 0,
            'delivered_due' => 0,
            'completed' => 0,
            'archived' => 0,
            'all' => 0,
            'work_booked' => 0.0,
            'payment_booked' => 0.0,
            'pending' => 0.0,
        ];

        $memberRosterMap = [];

        $cards = $projects->map(function (Project $project) use ($user, $canViewFinance, $periodStart, &$overviewCounts, &$memberRosterMap) {
            $taskQuery = $project->tasks()->with([
                'assignee:id,name,email,avatar,department,designation',
                'subtasks' => fn ($q) => $q->with('assignee:id,name,email,avatar,department,designation')->orderBy('sort_order')->orderBy('id'),
            ]);

            $canSeeAllClientProjectTasks = $user->isAdmin() || ($user->isSales() && $project->customer_id !== null);
            if (! $canSeeAllClientProjectTasks) {
                $taskQuery->where(function ($q) use ($user) {
                    $q->where('assigned_to', $user->id)
                        ->orWhere('assigned_by', $user->id)
                        ->orWhereHas('subtasks', fn ($sub) => $sub->where('assigned_to', $user->id));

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
            $openTasks = 0;

            $taskPayloads = $tasks->map(function (Task $task) use ($user, &$itemsTotal, &$itemsDone, &$openTasks) {
                $subtaskCount = $task->subtasks->count();
                $subtaskDone = $task->subtasks->where('is_completed', true)->count();

                if ($subtaskCount > 0) {
                    $itemsTotal += $subtaskCount;
                    $itemsDone += $subtaskDone;
                } else {
                    $itemsTotal += 1;
                    $itemsDone += $task->isCompleted() ? 1 : 0;
                }

                if (! in_array($task->status, ['completed', 'cancelled'], true)) {
                    $openTasks++;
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

            // Merge explicit project_members with task assignees
            $team = $this->resolveProjectTeam($project, $tasks);
            foreach ($team as $member) {
                $memberRosterMap[$member['id']] = [
                    'id' => $member['id'],
                    'name' => $member['name'],
                    'department' => $member['department'],
                ];
            }

            $lifecycleState = $project->lifecycleState();
            $dealValue = round((float) ($project->deal_value ?? 0), 2);
            $paymentBooked = $project->paymentBooked();
            $paymentPending = $project->paymentPending();
            $paymentPercent = $project->paymentPercent();

            // Update overview counters
            if ($lifecycleState === 'archived') {
                $overviewCounts['archived']++;
            } else {
                $overviewCounts['all']++;
                if ($lifecycleState === 'completed') {
                    $overviewCounts['completed']++;
                } elseif ($lifecycleState === 'delivered_due') {
                    $overviewCounts['delivered_due']++;
                } else {
                    $overviewCounts['in_progress']++;
                }

                if ($canViewFinance) {
                    $inPeriodForWork = $periodStart === null
                        || ($project->created_at && $project->created_at->gte($periodStart))
                        || ($project->start_date && $project->start_date->gte($periodStart));

                    if ($inPeriodForWork) {
                        $overviewCounts['work_booked'] += $dealValue;
                        $overviewCounts['pending'] += $paymentPending;
                    }

                    $periodPaid = $periodStart === null
                        ? $paymentBooked
                        : round((float) $project->payments
                            ->filter(fn (ProjectPayment $p) => $p->payment_date && $p->payment_date->gte($periodStart))
                            ->sum('amount'), 2);
                    $overviewCounts['payment_booked'] += $periodPaid;
                }
            }

            $clientLabel = $project->customer?->company
                ?: $project->customer?->name
                ?: $project->client_name
                ?: 'Internal / Unassigned';

            $payload = [
                'id' => $project->id,
                'title' => $project->title,
                'description' => $project->description,
                'client_name' => $project->client_name,
                'customer_id' => $project->customer_id,
                'customer_name' => $project->customer?->name,
                'client_label' => $clientLabel,
                'department' => $project->department,
                'color' => $project->color,
                'status' => $project->status,
                'lifecycle_state' => $lifecycleState,
                'lifecycle_label' => $project->lifecycleLabel(),
                'start_date' => optional($project->start_date)->toDateString(),
                'due_date' => optional($project->due_date)->toDateString(),
                'delivered_at' => optional($project->delivered_at)->toIso8601String(),
                'can_manage' => $project->canBeManagedBy($user),
                'team' => $team,
                'stats' => [
                    'total_tasks' => $tasks->count(),
                    'open_tasks' => $openTasks,
                    'completed_tasks' => $tasks->filter(fn (Task $task) => $task->isCompleted())->count(),
                    'items_total' => $itemsTotal,
                    'items_done' => $itemsDone,
                    'progress' => $itemsTotal > 0 ? (int) round(($itemsDone / $itemsTotal) * 100) : 0,
                ],
                'tasks' => $taskPayloads,
            ];

            if ($canViewFinance) {
                $payload['deal_value'] = $dealValue;
                $payload['payment_booked'] = $paymentBooked;
                $payload['payment_pending'] = $paymentPending;
                $payload['payment_percent'] = $paymentPercent;
                $payload['is_fully_paid'] = $project->isFullyPaid();
            }

            return $payload;
        })->values();

        $overviewCounts['work_booked'] = round($overviewCounts['work_booked'], 2);
        $overviewCounts['payment_booked'] = round($overviewCounts['payment_booked'], 2);
        $overviewCounts['pending'] = round($overviewCounts['pending'], 2);

        // Admins and department heads link client projects, so they get every client's name.
        $choosesType = $this->choosesProjectType($user);
        $customers = $choosesType || $user->can('client_reporting.manage') || $canViewFinance
            ? Customer::query()
                ->when(! $choosesType, fn ($query) => $query->forUser($user))
                ->orderBy('name')->get(['id', 'name', 'company'])
            : collect();

        $assignableEmployees = User::active()
            ->where(function ($q) {
                $q->whereNull('department')
                    ->orWhereRaw('LOWER(department) != ?', ['sales']);
            })
            ->orderBy('name')
            ->get(['id', 'name', 'avatar', 'department', 'designation']);

        return response()->json([
            'success' => true,
            'data' => [
                'projects' => $cards,
                'overview' => $overviewCounts,
                'period' => $period,
                'departments' => Department::where('is_active', true)->orderBy('name')->pluck('name'),
                'customers' => $customers,
                'employees' => $assignableEmployees,
                'team_filter_members' => collect($memberRosterMap)->sortBy('name')->values(),
                'abilities' => [
                    'create' => $this->canCreateProject($user),
                    'finance' => $canViewFinance,
                    'manage_portal' => $user->can('client_reporting.manage'),
                    'choose_type' => $choosesType,
                ],
            ],
        ]);
    }

    /**
     * Display a project with financial tracking, payments, team, milestones, deliverables, board & calendar data.
     */
    public function show(Request $request, Project $project)
    {
        $user = $request->user();
        $this->authorizeProjectView($user);

        if (! $project->canBeAccessedBy($user)) {
            abort(403, 'Access denied. You do not have permission to view this project.');
        }

        $canViewFinance = $this->canViewFinance($user);
        $isManager = $user->isAdmin() || $user->isManager() || $user->can('tasks.create') || $user->subordinates()->exists();
        $customers = Customer::query()->forUser($user)->orderBy('name')->get(['id', 'name', 'company']);

        $project->load([
            'customer:id,name,company',
            'members:id,name,email,avatar,department,designation',
            'payments.recorder:id,name',
            'milestones.creator:id,name',
            'deliverables.approver:id,name',
            'deliverables.creator:id,name',
            'invoices' => fn ($q) => $q->with('payments')->orderByDesc('invoice_date'),
        ]);

        // Assignable staff for Add/Edit task & Team modals:
        //   - Admin & Manager: anyone across all departments in the company (excluding client_reporting, and admin for non-admins)
        //   - Employee: strictly peers within their own department only
        $employeeQuery = User::active()->with('roles')
            ->whereDoesntHave('roles', fn ($r) => $r->where('name', \App\Rbac\Rbac::CLIENT_REPORTING_ROLE));

        if (! $user->isAdmin() && ! $user->isManager()) {
            $userDept = strtolower(trim((string) $user->department));
            $employeeQuery->where(function ($q) use ($user, $userDept) {
                if ($userDept !== '') {
                    $q->whereRaw('LOWER(TRIM(department)) = ?', [$userDept]);
                } else {
                    $q->where('id', $user->id);
                }
            });
        } elseif (! $user->isAdmin()) {
            $employeeQuery->whereDoesntHave('roles', fn ($r) => $r->where('name', \App\Rbac\Rbac::ADMIN_ROLE));
        } else {
            $employeeQuery->where(function ($q) use ($user) {
                $q->whereDoesntHave('roles', fn ($r) => $r->where('name', \App\Rbac\Rbac::ADMIN_ROLE))
                    ->orWhere('id', $user->id);
            });
        }

        $employees = $employeeQuery->orderBy('name')->get();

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

        // Base tasks query for this project
        $baseTaskQuery = $project->tasks()->with([
                'assignee',
                'creator',
                'workLogs',
                'attachments.user',
                'subtasks' => fn ($q) => $q->with('assignee:id,name,email,avatar,department,designation')->orderBy('sort_order')->orderBy('id'),
            ])
            ->withCount([
                'subtasks',
                'subtasks as subtasks_done_count' => fn ($q) => $q->where('is_completed', true),
            ]);

        $canSeeAllClientProjectTasks = $user->isAdmin() || ($user->isSales() && $project->customer_id !== null);
        if (! $canSeeAllClientProjectTasks) {
            $teamMemberIds = $employees->pluck('id')->push($user->id)->unique()->all();
            $baseTaskQuery->where(function ($q) use ($teamMemberIds, $user) {
                $q->whereIn('assigned_to', $teamMemberIds)
                  ->orWhere('assigned_by', $user->id)
                  ->orWhereHas('subtasks', fn ($sq) => $sq->where('assigned_to', $user->id));
                if ($user->department) {
                    $q->orWhere('department', $user->department);
                }
            });
        }

        // Unfiltered tasks for Board / Calendar / Overall project completion
        $allTasksCollection = (clone $baseTaskQuery)
            ->orderByRaw('due_date IS NULL, due_date ASC')
            ->latest('id')
            ->get();

        // Filtered query for Tasks list tab
        $taskQuery = clone $baseTaskQuery;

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

        $totalTasks = $allTasksCollection->count();
        $completedTasks = $allTasksCollection->where('status', 'completed')->count();
        $pendingTasks = $allTasksCollection->whereIn('status', ['open', 'pending'])->count();
        $inProgressTasks = $allTasksCollection->where('status', 'in_progress')->count();
        $inReviewTasks = $allTasksCollection->where('status', 'in_review')->count();
        $completion = $totalTasks > 0 ? (int) round(($completedTasks / $totalTasks) * 100) : 0;

        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [10, 15, 25, 50, 100], true)) {
            $perPage = 15;
        }

        $tasks = $taskQuery->orderByRaw("CASE 
                WHEN status = 'in_progress' THEN 1 
                WHEN status IN ('open', 'pending') THEN 2 
                WHEN status = 'in_review' THEN 3
                WHEN status = 'completed' THEN 4 
                ELSE 5 END")
            ->orderByRaw('due_date IS NULL, due_date ASC')
            ->latest('id')
            ->paginate($perPage)
            ->withQueryString();

        $serializeTask = fn (Task $t) => [
            'id' => $t->id,
            'title' => $t->title,
            'description' => $t->description,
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
                'assigned_to' => $subtask->assigned_to ? (int) $subtask->assigned_to : null,
                'assignee' => $subtask->assignee ? [
                    'id' => $subtask->assignee->id,
                    'name' => $subtask->assignee->name,
                    'avatar_url' => $subtask->assignee->avatar_url,
                ] : null,
                'is_completed' => (bool) $subtask->is_completed,
                'can_toggle' => $user->can('update', $t) || ($subtask->assigned_to !== null && (int) $subtask->assigned_to === (int) $user->id),
                'sort_order' => (int) $subtask->sort_order,
            ])->values(),
            'start_date' => optional($t->start_date)->toDateString(),
            'due_date' => optional($t->due_date)->toDateString(),
            'is_overdue' => $t->isOverdue(),
            'can_update' => $user->can('update', $t),
            'assignee' => $t->assignee ? [
                'id' => $t->assignee->id,
                'name' => $t->assignee->name,
                'avatar_url' => $t->assignee->avatar_url,
            ] : null,
        ];

        $team = $this->resolveProjectTeam($project, $allTasksCollection);

        $clientLabel = $project->customer?->company
            ?: $project->customer?->name
            ?: $project->client_name
            ?: null;

        $projectPayload = [
            'id' => $project->id,
            'title' => $project->title,
            'description' => $project->description,
            'client_name' => $project->client_name,
            'client_label' => $clientLabel,
            'department' => $project->department,
            'color' => $project->color,
            'status' => $project->status,
            'lifecycle_state' => $project->lifecycleState(),
            'lifecycle_label' => $project->lifecycleLabel(),
            'start_date' => optional($project->start_date)->toDateString(),
            'due_date' => optional($project->due_date)->toDateString(),
            'delivered_at' => optional($project->delivered_at)->toIso8601String(),
            'customer_id' => $project->customer_id,
            'customer_name' => $project->customer?->name,
            'client_visible' => (bool) $project->client_visible,
            'client_update' => $project->client_update,
            'created_at' => optional($project->created_at)->toIso8601String(),
            'can_manage' => $project->canBeManagedBy($user),
            'can_toggle_portal' => $this->canTogglePortal($user, $project),
        ];

        $paymentsPayload = [];
        $invoicesPayload = [];
        if ($canViewFinance) {
            $projectPayload['deal_value'] = round((float) ($project->deal_value ?? 0), 2);
            $projectPayload['payment_booked'] = $project->paymentBooked();
            $projectPayload['payment_pending'] = $project->paymentPending();
            $projectPayload['payment_percent'] = $project->paymentPercent();
            $projectPayload['is_fully_paid'] = $project->isFullyPaid();

            $paymentsPayload = $project->payments->map(fn (ProjectPayment $p) => [
                'id' => $p->id,
                'amount' => round((float) $p->amount, 2),
                'payment_date' => optional($p->payment_date)->toDateString(),
                'payment_type' => $p->payment_type,
                'label' => $p->label,
                'payment_method' => $p->payment_method,
                'notes' => $p->notes,
                'recorded_by' => $p->recorder?->name,
            ])->values()->all();

            // Linked project invoices OR customer invoices if customer is linked
            $invoicesPayload = $project->invoices->map(fn (Invoice $inv) => [
                'id' => $inv->id,
                'invoice_number' => $inv->invoice_number,
                'invoice_date' => optional($inv->invoice_date)->toDateString(),
                'due_date' => optional($inv->due_date)->toDateString(),
                'total_amount' => round((float) $inv->total_amount, 2),
                'paid_amount' => round((float) $inv->getPaidAmount(), 2),
                'status' => $inv->status,
            ])->values()->all();
        }

        $project->load(['updates.author:id,name,avatar']);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'data' => [
                    'project' => $projectPayload,
                    'tasks' => $tasks->through($serializeTask),
                    'all_tasks' => $allTasksCollection->map($serializeTask)->values(),
                    'payments' => $paymentsPayload,
                    'invoices' => $invoicesPayload,
                    'milestones' => $project->milestones->map(fn (ProjectMilestone $m) => [
                        'id' => $m->id,
                        'title' => $m->title,
                        'due_date' => optional($m->due_date)->toDateString(),
                        'amount' => $m->amount !== null ? round((float) $m->amount, 2) : null,
                        'status' => $m->status,
                        'completed_at' => optional($m->completed_at)->toIso8601String(),
                        'notes' => $m->notes,
                    ])->values(),
                    'deliverables' => $project->deliverables->map(fn (ProjectDeliverable $d) => [
                        'id' => $d->id,
                        'title' => $d->title,
                        'description' => $d->description,
                        'status' => $d->status,
                        'proof_url' => $d->proof_url,
                        'due_date' => optional($d->due_date)->toDateString(),
                        'approved_at' => optional($d->approved_at)->toIso8601String(),
                        'approved_by' => $d->approver?->name,
                    ])->values(),
                    'team' => $team,
                    'updates' => $project->updates->map(fn (ProjectUpdate $u) => [
                        'id' => $u->id,
                        'body' => $u->body,
                        'client_visible' => (bool) $u->client_visible,
                        'created_at' => optional($u->created_at)->toIso8601String(),
                        'created_human' => optional($u->created_at)->diffForHumans(),
                        'can_delete' => (int) $u->user_id === (int) $user->id || $project->canBeManagedBy($user),
                        'author' => $u->author ? [
                            'id' => $u->author->id,
                            'name' => $u->author->name,
                            'avatar_url' => $u->author->avatar_url,
                        ] : null,
                    ])->values(),
                    'employees' => $employees->map(fn (User $u) => [
                        'id' => $u->id,
                        'name' => $u->name,
                        'avatar_url' => $u->avatar_url,
                        'department' => $u->department,
                        'designation' => $u->designation,
                    ])->values(),
                    'departments' => $departments,
                    'customers' => $customers,
                    'is_manager' => $isManager,
                    'abilities' => [
                        'create' => $user->can('create', Task::class) || $project->canBeManagedBy($user),
                        'manage' => $project->canBeManagedBy($user),
                        'assign_others' => \App\Services\TaskRules::canAssignOthers($user),
                        'finance' => $canViewFinance,
                        'book_payment' => $this->canBookPayment($user),
                    ],
                    'stats' => [
                        'total' => $totalTasks,
                        'completed' => $completedTasks,
                        'pending' => $pendingTasks,
                        'in_progress' => $inProgressTasks,
                        'in_review' => $inReviewTasks,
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
     * How many projects already use this name, so the form can warn. Never blocks saving.
     */
    public function nameCheck(Request $request)
    {
        abort_unless($this->canCreateProject($request->user()), 403, 'You do not have permission to create projects.');

        $validated = $request->validate(['title' => 'required|string|max:150']);

        return response()->json(['success' => true, 'data' => [
            'matches' => Project::whereRaw('LOWER(TRIM(title)) = ?', [mb_strtolower(trim($validated['title']))])->count(),
        ]]);
    }

    /**
     * Store a newly created project.
     */
    public function store(Request $request)
    {
        $user = $request->user();
        abort_unless($this->canCreateProject($user), 403, 'You do not have permission to create projects.');

        $canManagePortal = $user->can('client_reporting.manage');
        $canViewFinance = $this->canViewFinance($user);
        $choosesType = $this->choosesProjectType($user);
        $projectType = $choosesType ? $request->input('project_type') : null;

        // An in-house project belongs to no client, whatever else was filled in.
        if ($projectType === 'inhouse') {
            $request->merge(['customer_id' => null, 'client_name' => null]);
            $request->request->remove('client_visible');
        }

        $rules = [
            'project_type' => 'nullable|in:inhouse,client',
            'title' => ['required', 'string', 'max:150', 'regex:/\p{L}/u'],
            'description' => 'nullable|string',
            'client_name' => 'nullable|string|max:150',
            'department' => 'nullable|string|max:60',
            'color' => 'nullable|string|in:indigo,violet,emerald,amber,rose,sky',
            'start_date' => 'nullable|date',
            'due_date' => 'nullable|date',
            'status' => 'nullable|in:active,completed,on_hold,archived',
            'team_member_ids' => 'nullable|array',
            'team_member_ids.*' => 'integer|exists:users,id',
            'lead_user_id' => 'nullable|integer|exists:users,id',
        ];

        if ($canViewFinance) {
            $rules['deal_value'] = 'nullable|numeric|min:0|max:999999999';
            $rules['customer_id'] = 'nullable|integer|exists:customers,id';
        }

        if ($canManagePortal) {
            $rules['customer_id'] = 'nullable|integer|exists:customers,id';
            $rules['client_visible'] = 'nullable|boolean';
            $rules['client_update'] = 'nullable|string|max:5000';
        } elseif (! $canViewFinance && $request->hasAny($choosesType
            ? ['client_visible', 'client_update', 'client_updated_at']
            : ['customer_id', 'client_visible', 'client_update', 'client_updated_at'])) {
            abort(403, 'Client portal settings require client reporting access.');
        }

        if ($choosesType) {
            $rules['customer_id'] = ($projectType === 'client' ? 'required' : 'nullable').'|integer|exists:customers,id';
        }

        $validated = $request->validate($rules, [
            'title.regex' => 'Project title must contain at least one letter and cannot be only numbers or special characters.',
            'customer_id.required' => 'Select a client for a client project.',
        ]);
        $department = $user->isAdmin() ? ($validated['department'] ?? null) : $user->department;
        if (! $user->isAdmin() && $user->isSales() && ! empty($validated['lead_user_id'])) {
            $leadDept = User::where('id', (int) $validated['lead_user_id'])->value('department');
            if ($leadDept) {
                $department = $leadDept;
            }
        }

        $attributes = [
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'client_name' => $validated['client_name'] ?? null,
            'department' => $department,
            'color' => $validated['color'] ?? 'indigo',
            'start_date' => $validated['start_date'] ?? null,
            'due_date' => $validated['due_date'] ?? null,
            'deal_value' => $canViewFinance ? (float) ($validated['deal_value'] ?? 0) : 0,
            'status' => $validated['status'] ?? 'active',
            'created_by' => $user->id,
        ];

        if ($canManagePortal || $canViewFinance || $choosesType) {
            $customerId = $validated['customer_id'] ?? null;
            if ($customerId !== null) {
                $customer = $user->isAdmin() || $choosesType
                    ? Customer::find($customerId)
                    : Customer::query()->forUser($user)->find($customerId);
                if ($customer === null) {
                    throw ValidationException::withMessages(['customer_id' => 'Select a customer you are authorized to manage.']);
                }
                $attributes['customer_id'] = $customer->id;
                $attributes['client_name'] = $attributes['client_name'] ?: ($customer->company ?: $customer->name);
            }
        }

        if ($canManagePortal) {
            $customerId = $attributes['customer_id'] ?? null;
            $clientVisible = array_key_exists('client_visible', $validated)
                ? (bool) $validated['client_visible']
                : ($customerId !== null);
            if ($clientVisible && $customerId === null) {
                throw ValidationException::withMessages(['client_visible' => 'Select a customer before sharing this project in the client portal.']);
            }

            $clientUpdate = trim((string) ($validated['client_update'] ?? '')) ?: null;
            $attributes['client_visible'] = $clientVisible;
            $attributes['client_update'] = $clientUpdate;
            $attributes['client_updated_at'] = $clientUpdate !== null ? now() : null;
        } elseif (($attributes['customer_id'] ?? null) !== null) {
            $attributes['client_visible'] = true;
        }

        if (Project::nameTaken($attributes['title'], $attributes['customer_id'] ?? null, $attributes['client_name'], $attributes['department'])) {
            throw ValidationException::withMessages(['title' => Project::DUPLICATE_MESSAGE]);
        }

        $project = Project::create($attributes);

        // Attach initial team members & lead if provided
        $memberSync = [];
        foreach ((array) ($validated['team_member_ids'] ?? []) as $uid) {
            $memberSync[(int) $uid] = ['role' => 'member'];
        }
        if (! empty($validated['lead_user_id'])) {
            $memberSync[(int) $validated['lead_user_id']] = ['role' => 'lead'];
        }
        if ($memberSync !== []) {
            $project->members()->sync($memberSync);
        }

        $invoice = ProjectInvoiceService::ensureForProject($project, $user->id);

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
                'invoice_id' => $invoice?->id,
                'invoice_number' => $invoice?->invoice_number,
                'message' => $invoice
                    ? "Project \"{$project->title}\" and invoice {$invoice->invoice_number} created successfully."
                    : "Project \"{$project->title}\" created successfully.",
            ]);
        }

        return redirect()->route('tasks.index')->with('success', "Project \"{$project->title}\" created successfully.");
    }

    /**
     * Update an existing project.
     */
    public function update(Request $request, Project $project)
    {
        $user = $request->user();
        abort_unless($this->canCreateProject($user), 403, 'You do not have permission to edit projects.');
        if (! $project->canBeManagedBy($user)) {
            abort(403, 'Access denied. You can only edit projects belonging to your department.');
        }

        $canManagePortal = $user->can('client_reporting.manage');
        $canViewFinance = $this->canViewFinance($user);

        $rules = [
            'title' => ['required', 'string', 'max:150', 'regex:/\p{L}/u'],
            'description' => 'nullable|string',
            'client_name' => 'nullable|string|max:150',
            'department' => 'nullable|string|max:60',
            'color' => 'nullable|string|in:indigo,violet,emerald,amber,rose,sky',
            'start_date' => 'nullable|date',
            'due_date' => 'nullable|date',
            'status' => 'required|in:active,completed,on_hold,archived',
        ];

        if ($canViewFinance) {
            $rules['deal_value'] = 'nullable|numeric|min:0|max:999999999';
            $rules['customer_id'] = 'nullable|integer|exists:customers,id';
        }

        if ($canManagePortal) {
            $rules['customer_id'] = 'nullable|integer|exists:customers,id';
            $rules['client_visible'] = 'nullable|boolean';
            $rules['client_update'] = 'nullable|string|max:5000';
        } elseif (! $canViewFinance && $request->hasAny(['customer_id', 'client_visible', 'client_update', 'client_updated_at'])) {
            abort(403, 'Client portal settings require client reporting access.');
        }

        $validated = $request->validate($rules, [
            'title.regex' => 'Project title must contain at least one letter and cannot be only numbers or special characters.',
        ]);
        unset($validated['customer_id'], $validated['client_visible'], $validated['client_update']);

        if (! $user->isAdmin() && $project->department) {
            unset($validated['department']);
        }

        if (! $canViewFinance) {
            unset($validated['deal_value']);
        } elseif (array_key_exists('deal_value', $validated)) {
            $validated['deal_value'] = (float) ($validated['deal_value'] ?? 0);
        }

        $oldPortal = [
            'customer_id' => $project->customer_id,
            'client_visible' => (bool) $project->client_visible,
            'client_update' => $project->client_update,
            'client_updated_at' => $project->client_updated_at?->toDateTimeString(),
        ];

        if ($canManagePortal || $canViewFinance) {
            $customerId = $request->has('customer_id')
                ? ($request->input('customer_id') !== null && $request->input('customer_id') !== '' ? (int) $request->input('customer_id') : null)
                : $project->customer_id;
            if ($customerId !== null && $request->has('customer_id')) {
                $customer = $user->isAdmin()
                    ? Customer::find($customerId)
                    : Customer::query()->forUser($user)->find($customerId);
                if ($customer === null) {
                    throw ValidationException::withMessages(['customer_id' => 'Select a customer you are authorized to manage.']);
                }
            }
            $validated['customer_id'] = $customerId;
        }

        if ($canManagePortal) {
            $customerId = $validated['customer_id'] ?? $project->customer_id;
            // A request that leaves these out keeps what is saved.
            $clientVisible = $request->has('client_visible') && $this->canTogglePortal($user, $project)
                ? $request->boolean('client_visible')
                : $customerId !== null && $project->client_visible;
            if ($clientVisible && $customerId === null) {
                throw ValidationException::withMessages(['client_visible' => 'Select a customer before sharing this project in the client portal.']);
            }

            $clientUpdate = $request->has('client_update')
                ? (trim((string) $request->input('client_update')) ?: null)
                : $project->client_update;
            $clientUpdatedAt = $project->client_updated_at;
            if ($clientUpdate !== $project->client_update) {
                $clientUpdatedAt = $clientUpdate !== null ? now() : null;
            }

            $validated['client_visible'] = $clientVisible;
            $validated['client_update'] = $clientUpdate;
            $validated['client_updated_at'] = $clientUpdatedAt;
        }

        // Only a change of name, client or department is checked, so older duplicates can still be edited.
        $identity = fn (Project $p) => [
            mb_strtolower(trim((string) $p->title)),
            (int) $p->customer_id,
            mb_strtolower(trim((string) $p->client_name)),
            mb_strtolower(trim((string) $p->department)),
        ];
        $next = (clone $project)->fill($validated);
        if ($identity($next) !== $identity($project)
            && Project::nameTaken($next->title, $next->customer_id ? (int) $next->customer_id : null, $next->client_name, $next->department, $project->id)) {
            throw ValidationException::withMessages(['title' => Project::DUPLICATE_MESSAGE]);
        }

        $project->update($validated);
        $project->refresh();
        $project->syncCompletionState();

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
                'project' => $project->fresh(),
                'message' => "Project \"{$project->title}\" updated successfully.",
            ]);
        }

        return back()->with('success', "Project \"{$project->title}\" updated successfully.");
    }

    /**
     * Mark work as delivered (or reopen delivery).
     * Automatically marks project completed only if full payment is already booked.
     */
    public function toggleDelivered(Request $request, Project $project)
    {
        $user = $request->user();
        if (! $project->canBeManagedBy($user)) {
            abort(403, 'Access denied.');
        }

        if ($project->delivered_at !== null) {
            $project->forceFill([
                'delivered_at' => null,
                'status' => $project->status === 'archived' ? 'archived' : 'active',
            ])->save();
            $message = 'Project reopened as In Progress.';
        } else {
            $project->forceFill(['delivered_at' => now()])->save();
            $project->refresh();
            $project->syncCompletionState();

            $message = $project->lifecycleState() === 'completed'
                ? 'Work delivered and full payment received — project marked Completed.'
                : 'Work marked delivered. Project will complete automatically once full payment is booked.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => [
                'lifecycle_state' => $project->lifecycleState(),
                'lifecycle_label' => $project->lifecycleLabel(),
                'status' => $project->status,
                'delivered_at' => optional($project->delivered_at)->toIso8601String(),
            ],
        ]);
    }

    /**
     * Archive or unarchive a project.
     */
    public function toggleArchive(Request $request, Project $project)
    {
        $user = $request->user();
        if (! $project->canBeManagedBy($user)) {
            abort(403, 'Access denied.');
        }

        if ($project->status === 'archived') {
            $project->forceFill(['status' => 'active'])->save();
            $project->refresh();
            $project->syncCompletionState();
            $message = 'Project restored from archive.';
        } else {
            $project->forceFill(['status' => 'archived'])->save();
            $message = 'Project archived.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => ['status' => $project->status, 'lifecycle_state' => $project->lifecycleState()],
        ]);
    }

    /**
     * Book a payment against a project.
     */
    public function storePayment(Request $request, Project $project)
    {
        $user = $request->user();
        if (! $this->canBookPayment($user) || ! $project->canBeManagedBy($user)) {
            abort(403, 'You do not have permission to book payments for this project.');
        }

        $validated = $request->validate([
            'amount' => 'required|numeric|min:1|max:999999999',
            'payment_date' => 'required|date',
            'payment_type' => 'required|in:upfront,milestone,final,partial,retainer,other',
            'label' => 'nullable|string|max:150',
            'payment_method' => 'nullable|in:bank_transfer,upi,card,cash,cheque,other',
            'notes' => 'nullable|string|max:1000',
        ]);

        $paymentMethod = $validated['payment_method'] ?? 'bank_transfer';
        $label = trim((string) ($validated['label'] ?? ''));
        $notes = trim((string) ($validated['notes'] ?? ''));

        $recentDuplicate = $project->payments()
            ->where('amount', $validated['amount'])
            ->whereDate('payment_date', $validated['payment_date'])
            ->where('payment_type', $validated['payment_type'])
            ->where('payment_method', $paymentMethod)
            ->whereRaw("TRIM(COALESCE(label, '')) = ?", [$label])
            ->whereRaw("TRIM(COALESCE(notes, '')) = ?", [$notes])
            ->where('created_at', '>=', now()->subMinutes(5))
            ->exists();

        if ($recentDuplicate) {
            throw ValidationException::withMessages([
                'amount' => 'Duplicate payment detected: an identical payment entry was already booked recently.',
            ]);
        }

        $payment = $project->payments()->create([
            'customer_id' => $project->customer_id,
            'amount' => $validated['amount'],
            'payment_date' => $validated['payment_date'],
            'payment_type' => $validated['payment_type'],
            'label' => $label !== '' ? $label : null,
            'payment_method' => $paymentMethod,
            'notes' => $notes !== '' ? $notes : null,
            'recorded_by' => $user->id,
        ]);

        $project->unsetRelation('payments');
        $project->syncCompletionState();
        ProjectInvoiceService::ensureForProject($project, $user->id);
        ProjectInvoiceService::syncProjectPayment($project, $payment, $user->id);

        AuditLogger::record('project_payment_booked', 'projects', $project->getKey(), null, [
            'payment_id' => $payment->id,
            'amount' => (float) $payment->amount,
            'payment_type' => $payment->payment_type,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Payment booked successfully.',
            'data' => ['payment_id' => $payment->id],
        ], 201);
    }

    /**
     * Remove a booked project payment.
     */
    public function destroyPayment(Request $request, Project $project, ProjectPayment $payment)
    {
        $user = $request->user();
        if (! $this->canBookPayment($user) || ! $project->canBeManagedBy($user) || (int) $payment->project_id !== (int) $project->id) {
            abort(403, 'Access denied.');
        }

        $payment->delete();
        $project->unsetRelation('payments');
        $project->syncCompletionState();
        ProjectInvoiceService::syncProjectPayment($project, $payment, $user->id);

        return response()->json([
            'success' => true,
            'message' => 'Payment entry removed.',
        ]);
    }

    /**
     * Milestones CRUD.
     */
    public function storeMilestone(Request $request, Project $project)
    {
        $user = $request->user();
        if (! $project->canBeAccessedBy($user)) {
            abort(403, 'Access denied.');
        }

        $validated = $request->validate([
            'title' => 'required|string|max:180',
            'due_date' => 'nullable|date',
            'amount' => 'nullable|numeric|min:0|max:999999999',
            'notes' => 'nullable|string|max:1000',
        ]);

        $milestone = $project->milestones()->create([
            'title' => $validated['title'],
            'due_date' => $validated['due_date'] ?? null,
            'amount' => $this->canViewFinance($user) ? ($validated['amount'] ?? null) : null,
            'status' => 'pending',
            'notes' => $validated['notes'] ?? null,
            'sort_order' => $project->milestones()->count(),
            'created_by' => $user->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Milestone added.',
            'data' => ['milestone' => $milestone],
        ], 201);
    }

    public function updateMilestone(Request $request, Project $project, ProjectMilestone $milestone)
    {
        $user = $request->user();
        if (! $project->canBeAccessedBy($user) || (int) $milestone->project_id !== (int) $project->id) {
            abort(403, 'Access denied.');
        }

        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:180',
            'due_date' => 'nullable|date',
            'amount' => 'nullable|numeric|min:0|max:999999999',
            'status' => 'sometimes|required|in:pending,in_progress,completed',
            'notes' => 'nullable|string|max:1000',
        ]);

        if (! $this->canViewFinance($user)) {
            unset($validated['amount']);
        }

        if (isset($validated['status'])) {
            $validated['completed_at'] = $validated['status'] === 'completed' ? now() : null;
        }

        $milestone->update($validated);

        return response()->json([
            'success' => true,
            'message' => 'Milestone updated.',
        ]);
    }

    public function destroyMilestone(Request $request, Project $project, ProjectMilestone $milestone)
    {
        $user = $request->user();
        if (! $project->canBeManagedBy($user) || (int) $milestone->project_id !== (int) $project->id) {
            abort(403, 'Access denied.');
        }

        $milestone->delete();

        return response()->json(['success' => true, 'message' => 'Milestone deleted.']);
    }

    /**
     * Deliverables CRUD.
     */
    public function storeDeliverable(Request $request, Project $project)
    {
        $user = $request->user();
        if (! $project->canBeAccessedBy($user)) {
            abort(403, 'Access denied.');
        }

        $validated = $request->validate([
            'title' => 'required|string|max:180',
            'description' => 'nullable|string|max:1000',
            'proof_url' => 'nullable|url|max:500',
            'due_date' => 'nullable|date',
        ]);

        $deliverable = $project->deliverables()->create([
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'proof_url' => $validated['proof_url'] ?? null,
            'due_date' => $validated['due_date'] ?? null,
            'status' => 'pending',
            'created_by' => $user->id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Deliverable added.',
            'data' => ['deliverable' => $deliverable],
        ], 201);
    }

    public function updateDeliverable(Request $request, Project $project, ProjectDeliverable $deliverable)
    {
        $user = $request->user();
        if (! $project->canBeAccessedBy($user) || (int) $deliverable->project_id !== (int) $project->id) {
            abort(403, 'Access denied.');
        }

        $validated = $request->validate([
            'title' => 'sometimes|required|string|max:180',
            'description' => 'nullable|string|max:1000',
            'proof_url' => 'nullable|url|max:500',
            'due_date' => 'nullable|date',
            'status' => 'sometimes|required|in:pending,in_review,approved,changes_requested',
        ]);

        if (isset($validated['status'])) {
            if ($validated['status'] === 'approved') {
                $validated['approved_at'] = now();
                $validated['approved_by'] = $user->id;
            } else {
                $validated['approved_at'] = null;
                $validated['approved_by'] = null;
            }
        }

        $deliverable->update($validated);

        return response()->json(['success' => true, 'message' => 'Deliverable updated.']);
    }

    public function destroyDeliverable(Request $request, Project $project, ProjectDeliverable $deliverable)
    {
        $user = $request->user();
        if (! $project->canBeManagedBy($user) || (int) $deliverable->project_id !== (int) $project->id) {
            abort(403, 'Access denied.');
        }

        $deliverable->delete();

        return response()->json(['success' => true, 'message' => 'Deliverable deleted.']);
    }

    /**
     * Team member assignment on a project.
     */
    public function addMember(Request $request, Project $project)
    {
        $user = $request->user();
        if (! $project->canBeManagedBy($user)) {
            abort(403, 'Access denied.');
        }

        $validated = $request->validate([
            'user_id' => 'required|integer|exists:users,id',
            'role' => 'nullable|in:lead,member',
        ]);

        $project->members()->syncWithoutDetaching([
            (int) $validated['user_id'] => ['role' => $validated['role'] ?? 'member'],
        ]);

        return response()->json(['success' => true, 'message' => 'Team member added.']);
    }

    public function updateMember(Request $request, Project $project, User $member)
    {
        $user = $request->user();
        if (! $project->canBeManagedBy($user)) {
            abort(403, 'Access denied.');
        }

        $validated = $request->validate([
            'role' => 'required|in:lead,member',
        ]);

        $project->members()->syncWithoutDetaching([
            $member->id => ['role' => $validated['role']],
        ]);

        return response()->json(['success' => true, 'message' => 'Member role updated.']);
    }

    public function removeMember(Request $request, Project $project, User $member)
    {
        $user = $request->user();
        if (! $project->canBeManagedBy($user)) {
            abort(403, 'Access denied.');
        }

        $project->members()->detach($member->id);

        return response()->json(['success' => true, 'message' => 'Team member removed.']);
    }

    /**
     * Delete a project.
     */
    public function destroy(Request $request, Project $project)
    {
        $user = $request->user();
        abort_unless($this->canCreateProject($user), 403, 'You do not have permission to delete projects.');

        if (! $project->canBeManagedBy($user)) {
            abort(403, 'Access denied. You can only delete projects belonging to your department.');
        }

        $title = $project->title;
        $project->delete();

        $project->load(['updates.author:id,name,avatar']);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => "Project \"{$title}\" deleted successfully.",
            ]);
        }

        return redirect()->route('tasks.index')->with('success', "Project \"{$title}\" deleted successfully.");
    }

    private function authorizeProjectView(User $user): void
    {
        abort_unless(
            $user->isAdmin() || $user->can('tasks.view') || ($user->isSales() && $user->can('customers.view')),
            403,
            'You do not have permission to view projects.'
        );
    }

    private function canCreateProject(User $user): bool
    {
        return $user->isAdmin()
            || ($user->isManager() && ! $user->isHr())
            || $user->can('tasks.create')
            || ($user->isSales() && $user->can('customers.edit'));
    }

    /** Who is asked whether a new project is in-house or for a client. */
    private function choosesProjectType(User $user): bool
    {
        return $user->isAdmin() || $user->isDepartmentHead();
    }

    /** Admins, and a department head for a project they manage. */
    private function canTogglePortal(User $user, Project $project): bool
    {
        return $user->isAdmin() || ($user->isDepartmentHead() && $project->canBeManagedBy($user));
    }

    private function canViewFinance(User $user): bool
    {
        return $user->isAdmin() || $user->can('invoices.view');
    }

    private function canBookPayment(User $user): bool
    {
        return $user->isAdmin() || $user->can('invoices.create') || $user->can('invoices.edit');
    }

    /**
     * Combine explicit project_members (with lead/member role) and task assignees.
     *
     * @param  \Illuminate\Support\Collection<int, Task>  $tasks
     * @return list<array<string, mixed>>
     */
    private function resolveProjectTeam(Project $project, $tasks): array
    {
        $byId = [];

        foreach ($project->members as $member) {
            $byId[$member->id] = [
                'id' => $member->id,
                'name' => $member->name,
                'avatar_url' => $member->avatar_url,
                'department' => $member->department,
                'designation' => $member->designation,
                'role' => $member->pivot?->role ?: 'member',
                'explicit' => true,
            ];
        }

        foreach ($tasks as $task) {
            $assignee = $task->assignee;
            if ($assignee && ! isset($byId[$assignee->id])) {
                $byId[$assignee->id] = [
                    'id' => $assignee->id,
                    'name' => $assignee->name,
                    'avatar_url' => $assignee->avatar_url,
                    'department' => $assignee->department,
                    'designation' => $assignee->designation,
                    'role' => 'member',
                    'explicit' => false,
                ];
            }

            if ($task->relationLoaded('subtasks')) {
                foreach ($task->subtasks as $subtask) {
                    $subAssignee = $subtask->assignee;
                    if (! $subAssignee || isset($byId[$subAssignee->id])) {
                        continue;
                    }
                    $byId[$subAssignee->id] = [
                        'id' => $subAssignee->id,
                        'name' => $subAssignee->name,
                        'avatar_url' => $subAssignee->avatar_url,
                        'department' => $subAssignee->department,
                        'designation' => $subAssignee->designation,
                        'role' => 'member',
                        'explicit' => false,
                    ];
                }
            }
        }

        return collect($byId)
            ->sortBy(fn ($m) => ($m['role'] === 'lead' ? '0_' : '1_') . strtolower((string) $m['name']))
            ->values()
            ->all();
    }

    /** The "Show on client portal" switch on the project page. */
    public function updateClientVisibility(Request $request, Project $project)
    {
        $user = $request->user();
        abort_unless($this->canTogglePortal($user, $project), 403, 'Only an admin or the department head can change portal visibility.');

        $visible = (bool) $request->validate(['client_visible' => ['required', 'boolean']])['client_visible'];
        if ($visible && $project->customer_id === null) {
            throw ValidationException::withMessages(['client_visible' => 'Select a customer before sharing this project in the client portal.']);
        }

        $old = (bool) $project->client_visible;
        $project->update(['client_visible' => $visible]);

        if ($old !== $visible) {
            AuditLogger::record('project_client_portal_updated', 'projects', $project->getKey(), ['client_visible' => $old], ['client_visible' => $visible]);
        }

        return response()->json([
            'success' => true,
            'message' => $visible ? 'Project is now shown on the client portal.' : 'Project is now hidden from the client portal.',
            'data' => ['client_visible' => $visible],
        ]);
    }

    /**
     * Allow any authorized project participant (Admin, Manager, or assigned Employee)
     * to post a client-facing progress update for the Client Portal.
     */
    public function updateClientUpdate(Request $request, Project $project)
    {
        $user = $request->user();
        abort_unless($project->canBeAccessedBy($user), 403, 'You do not have access to update this project.');

        $validated = $request->validate([
            'client_update' => ['required', 'string', 'max:5000'],
        ]);

        $body = trim($validated['client_update']);

        $project->updates()->create([
            'user_id' => $user->id,
            'body' => $body,
            'client_visible' => true,
        ]);

        $project->forceFill([
            'client_update' => $body,
            'client_updated_at' => now(),
        ])->save();

        AuditLogger::record('project_client_portal_updated', 'projects', $project->getKey(), null, [
            'client_update' => $project->client_update,
            'client_updated_at' => $project->client_updated_at?->toDateTimeString(),
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Client portal update posted.',
            'data' => [
                'client_update' => $project->client_update,
                'client_updated_at' => $project->client_updated_at?->toIso8601String(),
            ],
        ]);
    }

    /**
     * Add a new progress update to a project's update feed.
     * Any authorized project participant (Admin, Manager, or assigned Team Member) can post.
     */
    public function storeUpdate(Request $request, Project $project)
    {
        $user = $request->user();
        abort_unless($project->canBeAccessedBy($user), 403, 'You do not have access to update this project.');

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'client_visible' => ['nullable', 'boolean'],
        ]);

        $body = trim($validated['body']);
        $clientVisible = array_key_exists('client_visible', $validated)
            ? (bool) $validated['client_visible']
            : true;

        $update = $project->updates()->create([
            'user_id' => $user->id,
            'body' => $body,
            'client_visible' => $clientVisible,
        ]);

        if ($clientVisible) {
            $project->forceFill([
                'client_update' => $body,
                'client_updated_at' => now(),
            ])->save();
        }

        AuditLogger::record('project_update_added', 'projects', $project->getKey(), null, [
            'update_id' => $update->id,
            'client_visible' => $clientVisible,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Project update posted.',
            'data' => [
                'update' => [
                    'id' => $update->id,
                    'body' => $update->body,
                    'client_visible' => (bool) $update->client_visible,
                    'created_at' => optional($update->created_at)->toIso8601String(),
                    'created_human' => optional($update->created_at)->diffForHumans(),
                    'can_delete' => true,
                    'author' => [
                        'id' => $user->id,
                        'name' => $user->name,
                        'avatar_url' => $user->avatar_url,
                    ],
                ],
                'client_update' => $project->client_update,
                'client_updated_at' => $project->client_updated_at?->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * Delete a project progress update (author or project manager/admin).
     */
    public function destroyUpdate(Request $request, Project $project, ProjectUpdate $update)
    {
        $user = $request->user();
        if ((int) $update->project_id !== (int) $project->id) {
            abort(404);
        }

        $isAuthor = (int) $update->user_id === (int) $user->id;
        abort_unless($isAuthor || $project->canBeManagedBy($user), 403, 'You cannot delete this update.');

        $wasClientVisible = (bool) $update->client_visible;
        $update->delete();

        if ($wasClientVisible) {
            $latestVisible = $project->updates()->where('client_visible', true)->first();
            $project->forceFill([
                'client_update' => $latestVisible?->body,
                'client_updated_at' => $latestVisible?->created_at,
            ])->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Project update deleted.',
        ]);
    }
}
