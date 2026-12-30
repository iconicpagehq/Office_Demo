<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\ClientPortal\OnboardingController as PortalOnboardingController;
use App\Http\Requests\StoreCustomerRequest;
use App\Http\Requests\UpdateCustomerRequest;
use App\Http\Resources\CustomerResource;
use App\Models\ClientProfile;
use App\Models\Customer;
use App\Models\CustomerActivity;
use App\Models\CustomerContact;
use App\Models\Department;
use App\Models\Project;
use App\Models\ProjectPayment;
use App\Models\Task;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CustomerController extends BaseApiController
{
    /**
     * Clients overview: KPI strip, 12-month revenue chart, MRR, project value & payment progress per client.
     */
    public function index(Request $request)
    {
        $this->authorize('viewAny', Customer::class);

        $user = $request->user();
        $period = $request->string('period', 'all')->trim()->value() ?: 'all';
        $sort = $request->string('sort', 'value_desc')->trim()->value() ?: 'value_desc';
        $pendingOnly = $request->boolean('pending_only');

        $periodStart = match ($period) {
            'today' => Carbon::today(),
            'month' => Carbon::now()->startOfMonth(),
            'quarter' => Carbon::now()->startOfQuarter(),
            'year' => Carbon::now()->startOfYear(),
            default => null,
        };

        $baseQuery = Customer::query()
            ->with([
                'creator:id,name',
                'assignedPerson:id,name,avatar,designation',
                'contacts',
                'payments' => fn ($q) => $q->whereNull('project_id'),
                'projects' => fn ($q) => $q->with('payments'),
            ]);

        if (\App\Rbac\DataScope::scopeFor($user, 'customers') !== 'all') {
            $baseQuery->where(function ($q) use ($user) {
                $q->applyDataScope($user, 'customers')
                    ->orWhereHas('projects', fn ($pq) => $pq->where('created_by', $user->id))
                    ->orWhereHas('convertedLeads', fn ($lq) => $lq->where('assigned_to', $user->id)->orWhere('created_by', $user->id));
            });
        }

        $allScoped = (clone $baseQuery)->get();

        // Compute overview KPIs and 12-month chart across all scoped customers
        $activeCount = 0;
        $inactiveCount = 0;
        $totalMrr = 0.0;
        $workBookedPeriod = 0.0;
        $paymentBookedPeriod = 0.0;
        $totalWorkAllTime = 0.0;
        $totalPaidAllTime = 0.0;
        $totalPendingAllTime = 0.0;

        $year = Carbon::now()->year;
        $monthlyBuckets = [];
        for ($m = 1; $m <= 12; $m++) {
            $monthlyBuckets[$m] = [
                'month' => $m,
                'label' => Carbon::create($year, $m, 1)->format('M'),
                'work_booked' => 0.0,
                'payment_booked' => 0.0,
                'mrr' => 0.0,
            ];
        }

        $enrichedAll = $allScoped->map(function (Customer $customer) use (
            $periodStart,
            $year,
            &$activeCount,
            &$inactiveCount,
            &$totalMrr,
            &$workBookedPeriod,
            &$paymentBookedPeriod,
            &$totalWorkAllTime,
            &$totalPaidAllTime,
            &$totalPendingAllTime,
            &$monthlyBuckets
        ) {
            $isActive = $customer->status === 'active';
            if ($isActive) {
                $activeCount++;
                $totalMrr += (float) ($customer->monthly_mrr ?? 0);
            } else {
                $inactiveCount++;
            }

            // Add client MRR into months starting from when the client existed in current year
            if ($isActive && (float) ($customer->monthly_mrr ?? 0) > 0) {
                $startMonth = ($customer->created_at && $customer->created_at->year === $year)
                    ? max(1, $customer->created_at->month)
                    : 1;
                $endMonth = Carbon::now()->month;
                for ($m = $startMonth; $m <= $endMonth; $m++) {
                    $monthlyBuckets[$m]['mrr'] += (float) $customer->monthly_mrr;
                }
            }

            $projects = $customer->projects->reject(fn (Project $p) => $p->status === 'archived');
            $runningProjects = 0;
            $clientValue = 0.0;
            $clientPaid = 0.0;
            $clientPending = 0.0;

            foreach ($projects as $project) {
                $state = $project->lifecycleState();
                if (in_array($state, ['in_progress', 'on_hold', 'delivered_due'], true)) {
                    $runningProjects++;
                }

                $deal = round((float) ($project->deal_value ?? 0), 2);
                $paid = $project->paymentBooked();
                $pending = $project->paymentPending();

                $clientValue += $deal;
                $clientPaid += $paid;
                $clientPending += $pending;

                $totalWorkAllTime += $deal;
                $totalPaidAllTime += $paid;

                $workDate = $project->start_date ?? $project->created_at;
                if ($periodStart === null || ($workDate && $workDate->gte($periodStart))) {
                    $workBookedPeriod += $deal;
                }

                if ($workDate && $workDate->year === $year) {
                    $monthlyBuckets[$workDate->month]['work_booked'] += $deal;
                }

                foreach ($project->payments as $payment) {
                    $pAmount = (float) $payment->amount;
                    $pDate = $payment->payment_date ?? $payment->created_at;
                    if ($periodStart === null || ($pDate && $pDate->gte($periodStart))) {
                        $paymentBookedPeriod += $pAmount;
                    }
                    if ($pDate && $pDate->year === $year) {
                        $monthlyBuckets[$pDate->month]['payment_booked'] += $pAmount;
                    }
                }
            }

            // Include direct/retainer payments recorded on the customer without a linked project
            $directPaid = 0.0;
            foreach ($customer->payments->whereNull('project_id') as $payment) {
                $pAmount = round((float) ($payment->amount ?? 0), 2);
                $directPaid += $pAmount;
                $totalPaidAllTime += $pAmount;
                $pDate = $payment->payment_date ?? $payment->created_at;
                if ($periodStart === null || ($pDate && $pDate->gte($periodStart))) {
                    $paymentBookedPeriod += $pAmount;
                }
                if ($pDate && $pDate->year === $year) {
                    $monthlyBuckets[$pDate->month]['payment_booked'] += $pAmount;
                }
            }

            $paymentStats = $this->computeClientPaymentStats(
                $clientValue,
                $clientPaid,
                $clientPending,
                $directPaid,
                (float) ($customer->monthly_mrr ?? 0)
            );
            $clientPaid = $paymentStats['booked'];
            $clientPending = $paymentStats['pending'];
            $paymentPercent = $paymentStats['percent'];
            $totalPendingAllTime += $clientPending;

            $primaryContact = $customer->contacts->firstWhere('is_primary', true)
                ?? $customer->contacts->first();

            return [
                'model' => $customer,
                'row' => array_merge((new CustomerResource($customer))->resolve(), [
                    'display_name' => $customer->company ?: $customer->name,
                    'primary_contact' => [
                        'name' => $primaryContact?->name ?? $customer->name,
                        'phone' => $primaryContact?->phone ?? $customer->phone,
                        'email' => $primaryContact?->email ?? $customer->email,
                    ],
                    'owner' => $customer->assignedPerson ? [
                        'id' => $customer->assignedPerson->id,
                        'name' => $customer->assignedPerson->name,
                        'avatar_url' => $customer->assignedPerson->avatar_url,
                    ] : ($customer->creator ? [
                        'id' => $customer->creator->id,
                        'name' => $customer->creator->name,
                        'avatar_url' => null,
                    ] : null),
                    'running_projects_count' => $runningProjects,
                    'total_projects_count' => $projects->count(),
                    'total_value' => round($clientValue, 2),
                    'payment_booked' => round($clientPaid, 2),
                    'payment_pending' => round($clientPending, 2),
                    'payment_percent' => $paymentPercent,
                ]),
            ];
        });

        // Apply filters for the table rows
        $statusFilter = $request->string('status')->trim()->value();
        $assignedToFilter = $request->input('assigned_to');
        $searchFilter = strtolower(trim((string) $request->input('search', '')));

        $filtered = $enrichedAll->filter(function (array $entry) use ($statusFilter, $assignedToFilter, $searchFilter, $pendingOnly) {
            /** @var Customer $c */
            $c = $entry['model'];
            $row = $entry['row'];

            if ($statusFilter !== '' && $c->status !== $statusFilter) {
                return false;
            }
            if ($assignedToFilter && (int) $c->assigned_to !== (int) $assignedToFilter) {
                return false;
            }
            if ($pendingOnly && (float) $row['payment_pending'] <= 0) {
                return false;
            }
            if ($searchFilter !== '') {
                $hay = strtolower(implode(' ', array_filter([
                    $c->name,
                    $c->company,
                    $c->email,
                    $c->phone,
                    $c->industry,
                    implode(' ', $c->brands_list),
                    $row['primary_contact']['name'] ?? '',
                    $row['primary_contact']['phone'] ?? '',
                ])));
                if (! str_contains($hay, $searchFilter)) {
                    return false;
                }
            }

            return true;
        });

        // Apply sorting
        $sorted = match ($sort) {
            'pending_desc' => $filtered->sortByDesc(fn ($e) => $e['row']['payment_pending']),
            'mrr_desc' => $filtered->sortByDesc(fn ($e) => $e['row']['monthly_mrr']),
            'name_asc' => $filtered->sortBy(fn ($e) => strtolower((string) $e['row']['display_name'])),
            'newest' => $filtered->sortByDesc(fn ($e) => $e['model']->created_at?->timestamp ?? 0),
            default => $filtered->sortByDesc(fn ($e) => [$e['row']['total_value'], $e['row']['monthly_mrr']]),
        };

        $perPage = 25;
        $page = max(1, (int) $request->input('page', 1));
        $total = $sorted->count();
        $lastPage = max(1, (int) ceil($total / $perPage));
        $pageItems = $sorted->slice(($page - 1) * $perPage, $perPage)->pluck('row')->values()->all();

        $monthlyChart = collect($monthlyBuckets)->map(fn ($b) => [
            'month' => $b['month'],
            'label' => $b['label'],
            'work_booked' => round($b['work_booked'], 2),
            'payment_booked' => round($b['payment_booked'], 2),
            'mrr' => round($b['mrr'], 2),
        ])->values()->all();

        return $this->sendResponse([
            'data' => $pageItems,
            'meta' => [
                'current_page' => $page,
                'last_page' => $lastPage,
                'per_page' => $perPage,
                'total' => $total,
            ],
            'overview' => [
                'active_count' => $activeCount,
                'inactive_count' => $inactiveCount,
                'total_count' => $activeCount + $inactiveCount,
                'mrr' => round($totalMrr, 2),
                'work_booked' => round($workBookedPeriod, 2),
                'payment_booked' => round($paymentBookedPeriod, 2),
                'total_work_all_time' => round($totalWorkAllTime, 2),
                'total_paid_all_time' => round($totalPaidAllTime, 2),
                'pending' => round($totalPendingAllTime, 2),
            ],
            'monthly_chart' => $monthlyChart,
            'period' => $period,
        ], 'Customers retrieved successfully.');
    }

    /**
     * Active service packages for the Create Customer form.
     */
    public function services(Request $request)
    {
        $this->authorize('create', Customer::class);

        $services = \App\Models\Service::active()
            ->orderBy('name')
            ->get()
            ->map(fn ($service) => [
                'id' => $service->id,
                'name' => $service->name,
                'rate' => (float) $service->rate,
                'frequency_label' => $service->frequency_label,
            ])
            ->values();

        return $this->sendResponse($services, 'Services retrieved successfully.');
    }

    /**
     * Store a newly created customer.
     */
    public function store(StoreCustomerRequest $request)
    {
        $this->authorize('create', Customer::class);
        $data = $request->validated();

        $projectName = trim((string) ($data['project_name'] ?? ''));
        $serviceIds = array_values(array_unique(array_filter(
            array_map('intval', (array) ($data['service_ids'] ?? []))
        )));
        $otherServiceName = trim((string) ($data['other_service_name'] ?? '')) ?: null;
        $otherServiceAmount = round(max(0, (float) ($data['other_service_amount'] ?? 0)), 2);
        $dealValue = round(max(0, (float) ($data['deal_value'] ?? 0)), 2);
        $bookedNow = round(max(0, (float) ($data['payment_booked_now'] ?? 0)), 2);

        unset(
            $data['project_name'],
            $data['service_ids'],
            $data['other_service_name'],
            $data['other_service_amount'],
            $data['deal_value'],
            $data['payment_booked_now']
        );

        $customer = Customer::create([
            ...$data,
            'monthly_mrr' => isset($data['monthly_mrr']) ? (float) $data['monthly_mrr'] : 0,
            'created_by' => Auth::id(),
        ]);
        app(\App\Services\ClientPortalProvisioningService::class)->ensureUser($customer);

        // Seed primary contact automatically from the customer record
        $customer->contacts()->create([
            'name' => $customer->name,
            'email' => $customer->email,
            'phone' => $customer->phone,
            'is_primary' => true,
            'created_by' => Auth::id(),
        ]);

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => Auth::id(),
            'action' => 'created',
            'title' => 'Client created',
            'description' => ($customer->company ?: $customer->name) . ' added to clients.',
        ]);

        if ($projectName !== '' || ! empty($serviceIds) || $otherServiceName !== null || $dealValue > 0 || $bookedNow > 0) {
            $serviceLabels = ! empty($serviceIds)
                ? \App\Models\Service::query()->whereIn('id', $serviceIds)->pluck('name')->all()
                : [];
            if ($otherServiceName !== null) {
                $serviceLabels[] = $otherServiceName;
            }
            $desc = ! empty($serviceLabels)
                ? implode("\n", array_map(fn ($lbl, $i) => ($i + 1) . ". {$lbl}", $serviceLabels, array_keys($serviceLabels)))
                : null;

            $project = Project::create([
                'title' => $projectName !== '' ? $projectName : (($customer->company ?: $customer->name) . ' — Deal'),
                'description' => $desc,
                'customer_id' => $customer->id,
                'client_name' => $customer->company ?: $customer->name,
                'start_date' => now()->toDateString(),
                'deal_value' => $dealValue,
                'status' => 'active',
                'color' => 'indigo',
                'created_by' => Auth::id(),
            ]);

            if ($bookedNow > 0) {
                ProjectPayment::create([
                    'project_id' => $project->id,
                    'customer_id' => $customer->id,
                    'amount' => $bookedNow,
                    'payment_date' => now()->toDateString(),
                    'payment_type' => 'upfront',
                    'label' => 'Booked on client creation',
                    'payment_method' => 'bank_transfer',
                    'recorded_by' => Auth::id(),
                ]);
                $project->syncCompletionState();
            }

            \App\Services\ProjectInvoiceService::ensureForProject(
                $project,
                (int) Auth::id(),
                $bookedNow,
                now()->toDateString(),
                $serviceIds,
                $otherServiceName,
                $otherServiceAmount
            );
        }

        return $this->sendResponse(new CustomerResource($customer), 'Customer created successfully.', 201);
    }

    /**
     * Display rich client detail: financial summary, projects, unified payment book, contacts, timeline & invoices.
     */
    public function show(Request $request, Customer $customer)
    {
        $this->authorize('view', $customer);

        $user = $request->user();
        $customer->load([
            'creator:id,name',
            'assignedPerson:id,name,avatar,designation',
            'contacts',
            'activities.actor:id,name',
            'payments' => fn ($q) => $q->whereNull('project_id')->with('recorder:id,name'),
            'projects' => fn ($q) => $q->with([
                'members:id,name,avatar',
                'tasks:id,project_id,status,assigned_to',
                'tasks.assignee:id,name,avatar',
                'payments.recorder:id,name',
            ])->latest('id'),
        ]);

        $projectsPayload = [];
        $paymentBook = [];
        $totalValue = 0.0;
        $projectPaid = 0.0;
        $projectPending = 0.0;
        $directPaid = 0.0;
        $runningProjects = 0;

        foreach ($customer->projects as $project) {
            if ($project->status === 'archived') {
                continue;
            }

            $state = $project->lifecycleState();
            if (in_array($state, ['in_progress', 'on_hold', 'delivered_due'], true)) {
                $runningProjects++;
            }

            $deal = round((float) ($project->deal_value ?? 0), 2);
            $paid = $project->paymentBooked();
            $pending = $project->paymentPending();
            $payPct = $project->paymentPercent();

            $totalValue += $deal;
            $projectPaid += $paid;
            $projectPending += $pending;

            $totalTasks = $project->tasks->count();
            $completedTasks = $project->tasks->where('status', 'completed')->count();
            $workPct = $totalTasks > 0 ? (int) round(($completedTasks / $totalTasks) * 100) : 0;

            $teamMap = [];
            foreach ($project->members as $m) {
                $teamMap[$m->id] = ['id' => $m->id, 'name' => $m->name, 'avatar_url' => $m->avatar_url];
            }
            foreach ($project->tasks as $t) {
                if ($t->assignee && ! isset($teamMap[$t->assignee->id])) {
                    $teamMap[$t->assignee->id] = ['id' => $t->assignee->id, 'name' => $t->assignee->name, 'avatar_url' => $t->assignee->avatar_url];
                }
            }

            $projectsPayload[] = [
                'id' => $project->id,
                'title' => $project->title,
                'status' => $project->status,
                'lifecycle_state' => $state,
                'lifecycle_label' => $project->lifecycleLabel(),
                'start_date' => optional($project->start_date)->toDateString(),
                'due_date' => optional($project->due_date)->toDateString(),
                'work_percent' => $workPct,
                'total_tasks' => $totalTasks,
                'completed_tasks' => $completedTasks,
                'deal_value' => $deal,
                'payment_booked' => $paid,
                'payment_pending' => $pending,
                'payment_percent' => $payPct,
                'is_fully_paid' => $project->isFullyPaid(),
                'team' => array_values($teamMap),
            ];

            foreach ($project->payments as $payment) {
                $paymentBook[] = [
                    'id' => $payment->id,
                    'project_id' => $project->id,
                    'project_title' => $project->title,
                    'amount' => round((float) $payment->amount, 2),
                    'payment_date' => optional($payment->payment_date)->toDateString(),
                    'payment_type' => $payment->payment_type,
                    'label' => $payment->label,
                    'payment_method' => $payment->payment_method,
                    'notes' => $payment->notes,
                    'recorded_by' => $payment->recorder?->name,
                    'sort_ts' => $payment->payment_date?->timestamp ?? $payment->created_at?->timestamp ?? 0,
                ];
            }
        }

        // Direct customer payments (no linked project, e.g. monthly MRR / retainer)
        foreach ($customer->payments->whereNull('project_id') as $payment) {
            $amt = round((float) $payment->amount, 2);
            $directPaid += $amt;
            $paymentBook[] = [
                'id' => $payment->id,
                'project_id' => null,
                'project_title' => 'Direct / Retainer',
                'amount' => $amt,
                'payment_date' => optional($payment->payment_date)->toDateString(),
                'payment_type' => $payment->payment_type,
                'label' => $payment->label,
                'payment_method' => $payment->payment_method,
                'notes' => $payment->notes,
                'recorded_by' => $payment->recorder?->name,
                'sort_ts' => $payment->payment_date?->timestamp ?? $payment->created_at?->timestamp ?? 0,
            ];
        }

        usort($paymentBook, fn ($a, $b) => ($b['sort_ts'] <=> $a['sort_ts']) ?: ($b['id'] <=> $a['id']));

        // Contacts: explicit contacts or fallback primary from customer row
        $contactsPayload = $customer->contacts->map(fn (CustomerContact $c) => [
            'id' => $c->id,
            'name' => $c->name,
            'email' => $c->email,
            'phone' => $c->phone,
            'designation' => $c->designation,
            'is_primary' => (bool) $c->is_primary,
        ])->values()->all();

        // Unified timeline: explicit CustomerActivity + project creations + payments booked
        $timeline = [];
        foreach ($customer->activities as $act) {
            $timeline[] = [
                'id' => 'act-' . $act->id,
                'action' => $act->action,
                'title' => $act->title,
                'description' => $act->description,
                'actor' => $act->actor?->name,
                'created_at' => optional($act->created_at)->toIso8601String(),
                'sort_ts' => $act->created_at?->timestamp ?? 0,
            ];
        }
        foreach ($customer->projects->take(10) as $project) {
            $timeline[] = [
                'id' => 'proj-' . $project->id,
                'action' => 'project_created',
                'title' => 'Project added',
                'description' => $project->title,
                'actor' => null,
                'created_at' => optional($project->created_at)->toIso8601String(),
                'sort_ts' => $project->created_at?->timestamp ?? 0,
            ];
        }
        foreach (array_slice($paymentBook, 0, 10) as $pb) {
            $timeline[] = [
                'id' => 'pay-' . $pb['id'],
                'action' => 'payment_booked',
                'title' => 'Payment booked',
                'description' => '₹' . number_format($pb['amount']) . ' on ' . $pb['project_title'],
                'actor' => $pb['recorded_by'],
                'created_at' => $pb['payment_date'],
                'sort_ts' => $pb['sort_ts'],
            ];
        }
        usort($timeline, fn ($a, $b) => $b['sort_ts'] <=> $a['sort_ts']);
        $timeline = array_slice($timeline, 0, 20);

        $invoices = $customer->invoices()->latest()->take(6)->get();
        $paymentStats = $this->computeClientPaymentStats(
            $totalValue,
            $projectPaid,
            $projectPending,
            $directPaid,
            (float) ($customer->monthly_mrr ?? 0)
        );
        $totalPaid = $paymentStats['booked'];
        $totalPending = $paymentStats['pending'];
        $paymentPercent = $paymentStats['percent'];

        $departments = Department::where('is_active', true)->orderBy('name')->pluck('name');
        $employees = User::active()
            ->where(function ($q) {
                $q->whereNull('department')
                    ->orWhereRaw('LOWER(department) != ?', ['sales']);
            })
            ->orderBy('name')
            ->get(['id', 'name', 'department']);

        return $this->sendResponse([
            'customer' => array_merge((new CustomerResource($customer))->resolve(), [
                'display_name' => $customer->company ?: $customer->name,
                'owner' => $customer->assignedPerson ? [
                    'id' => $customer->assignedPerson->id,
                    'name' => $customer->assignedPerson->name,
                    'avatar_url' => $customer->assignedPerson->avatar_url,
                ] : ($customer->creator ? [
                    'id' => $customer->creator->id,
                    'name' => $customer->creator->name,
                    'avatar_url' => null,
                ] : null),
            ]),
            'summary' => [
                'total_value' => round($totalValue, 2),
                'payment_booked' => round($totalPaid, 2),
                'payment_pending' => round($totalPending, 2),
                'payment_percent' => $paymentPercent,
                'monthly_mrr' => round((float) ($customer->monthly_mrr ?? 0), 2),
                'running_projects_count' => $runningProjects,
                'total_projects_count' => count($projectsPayload),
            ],
            'projects' => $projectsPayload,
            'payment_book' => $paymentBook,
            'contacts' => $contactsPayload,
            'timeline' => $timeline,
            'invoices' => $invoices,
            'departments' => $departments,
            'employees' => $employees,
            'abilities' => [
                'edit' => $user->can('customers.edit'),
                'delete' => $user->can('customers.delete'),
                'create_project' => $user->can('create', Task::class) || $user->isAdmin() || ($user->isSales() && $user->can('customers.edit')),
                'book_payment' => $this->canBookPayment($user),
            ],
            'metrics' => [
                'total_invoiced' => (float) $customer->invoices()->sum('total_amount'),
                'total_paid' => (float) $customer->invoices()->where('status', 'paid')->sum('total_amount'),
                'total_outstanding' => (float) $customer->invoices()->whereIn('status', ['sent', 'partially_paid', 'overdue'])->sum('total_amount'),
                'invoices_count' => $customer->invoices()->count(),
            ],
        ], 'Customer retrieved successfully.');
    }

    /**
     * Update the specified customer.
     */
    public function update(UpdateCustomerRequest $request, Customer $customer)
    {
        $this->authorize('update', $customer);
        $data = $request->validated();

        if (array_key_exists('monthly_mrr', $data)) {
            $data['monthly_mrr'] = $data['monthly_mrr'] !== null ? (float) $data['monthly_mrr'] : 0;
        }

        $customer->update($data);

        return $this->sendResponse(new CustomerResource($customer), 'Customer updated successfully.');
    }

    /**
     * Quick update monthly recurring revenue (MRR) for a client.
     */
    public function updateMrr(Request $request, Customer $customer)
    {
        $this->authorize('update', $customer);

        $validated = $request->validate([
            'monthly_mrr' => 'required|numeric|min:0|max:999999999',
        ]);

        $old = (float) ($customer->monthly_mrr ?? 0);
        $new = round((float) $validated['monthly_mrr'], 2);
        $customer->update(['monthly_mrr' => $new]);

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $request->user()->id,
            'action' => 'mrr_updated',
            'title' => 'MRR updated',
            'description' => 'Monthly retainer changed from ₹' . number_format($old) . ' to ₹' . number_format($new) . '/mo.',
        ]);

        return $this->sendResponse(['monthly_mrr' => $new], 'Client MRR updated.');
    }

    /**
     * Toggle client active / inactive status.
     */
    public function toggleStatus(Request $request, Customer $customer)
    {
        $this->authorize('update', $customer);

        $next = $customer->status === 'active' ? 'inactive' : 'active';
        $customer->update(['status' => $next]);

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $request->user()->id,
            'action' => 'status_changed',
            'title' => $next === 'inactive' ? 'Client completed / archived' : 'Client reactivated',
            'description' => 'Status set to ' . ucfirst($next) . '.',
        ]);

        return $this->sendResponse(['status' => $next], $next === 'inactive' ? 'Client marked inactive.' : 'Client reactivated.');
    }

    /**
     * Contacts CRUD for a client.
     */
    public function storeContact(Request $request, Customer $customer)
    {
        $this->authorize('update', $customer);

        $validated = $request->validate([
            'name' => 'required|string|max:150',
            'email' => 'nullable|email|max:190',
            'phone' => 'nullable|string|max:40',
            'designation' => 'nullable|string|max:120',
            'is_primary' => 'nullable|boolean',
        ]);

        $isPrimary = (bool) ($validated['is_primary'] ?? false);
        if ($isPrimary || $customer->contacts()->count() === 0) {
            $isPrimary = true;
            $customer->contacts()->update(['is_primary' => false]);
        }

        $contact = $customer->contacts()->create([
            'name' => $validated['name'],
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'designation' => $validated['designation'] ?? null,
            'is_primary' => $isPrimary,
            'created_by' => $request->user()->id,
        ]);

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $request->user()->id,
            'action' => 'contact_added',
            'title' => 'Contact added',
            'description' => "{$contact->name} added as a contact.",
        ]);

        return $this->sendResponse(['contact' => $contact], 'Contact added.', 201);
    }

    public function updateContact(Request $request, Customer $customer, CustomerContact $contact)
    {
        $this->authorize('update', $customer);
        if ((int) $contact->customer_id !== (int) $customer->id) {
            abort(404);
        }

        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:150',
            'email' => 'nullable|email|max:190',
            'phone' => 'nullable|string|max:40',
            'designation' => 'nullable|string|max:120',
            'is_primary' => 'sometimes|boolean',
        ]);

        if (! empty($validated['is_primary'])) {
            $customer->contacts()->where('id', '!=', $contact->id)->update(['is_primary' => false]);
        }

        $contact->update($validated);

        return $this->sendResponse(['contact' => $contact->fresh()], 'Contact updated.');
    }

    public function destroyContact(Request $request, Customer $customer, CustomerContact $contact)
    {
        $this->authorize('update', $customer);
        if ((int) $contact->customer_id !== (int) $customer->id) {
            abort(404);
        }

        $name = $contact->name;
        $contact->delete();

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $request->user()->id,
            'action' => 'contact_removed',
            'title' => 'Contact removed',
            'description' => "{$name} removed from contacts.",
        ]);

        return $this->sendResponse([], 'Contact removed.');
    }

    /**
     * Remove the specified customer.
     */
    public function destroy(Customer $customer)
    {
        $this->authorize('delete', $customer);
        try {
            $customer->delete();
        } catch (\Exception $e) {
            return $this->sendError('Failed to delete customer: ' . $e->getMessage());
        }

        return $this->sendResponse([], 'Customer deleted successfully.');
    }

    /**
     * Mark an amount as paid / book a payment directly on a Customer (either linked to a project or direct/retainer).
     */
    public function storePayment(Request $request, Customer $customer)
    {
        $this->authorize('view', $customer);
        $user = $request->user();

        if (! $this->canBookPayment($user)) {
            abort(403, 'You do not have permission to mark payments as paid.');
        }

        $validated = $request->validate([
            'project_id' => 'nullable|integer|exists:projects,id',
            'amount' => 'required|numeric|min:1|max:999999999',
            'payment_date' => 'required|date',
            'payment_type' => 'required|in:upfront,milestone,final,partial,retainer,other',
            'label' => 'nullable|string|max:150',
            'payment_method' => 'nullable|in:bank_transfer,upi,card,cash,cheque,other',
            'notes' => 'nullable|string|max:1000',
        ]);

        $project = null;
        if (! empty($validated['project_id'])) {
            $project = Project::where('id', (int) $validated['project_id'])
                ->where('customer_id', $customer->id)
                ->first();
            if (! $project) {
                return $this->sendError('Selected project does not belong to this client.', [
                    'project_id' => ['Select a valid project for this client.'],
                ], 422);
            }
        }

        $paymentMethod = $validated['payment_method'] ?? 'bank_transfer';
        $label = trim((string) ($validated['label'] ?? ''));
        $notes = trim((string) ($validated['notes'] ?? ''));

        $duplicateQuery = ProjectPayment::query()
            ->where('customer_id', $customer->id)
            ->where('amount', $validated['amount'])
            ->whereDate('payment_date', $validated['payment_date'])
            ->where('payment_type', $validated['payment_type'])
            ->where('payment_method', $paymentMethod)
            ->whereRaw("TRIM(COALESCE(label, '')) = ?", [$label])
            ->whereRaw("TRIM(COALESCE(notes, '')) = ?", [$notes])
            ->where('created_at', '>=', now()->subMinutes(5));

        if ($project !== null) {
            $duplicateQuery->where('project_id', $project->id);
        } else {
            $duplicateQuery->whereNull('project_id');
        }

        if ($duplicateQuery->exists()) {
            throw ValidationException::withMessages([
                'amount' => 'Duplicate payment detected: an identical payment entry was already booked recently.',
            ]);
        }

        $payment = ProjectPayment::create([
            'project_id' => $project?->id,
            'customer_id' => $customer->id,
            'amount' => $validated['amount'],
            'payment_date' => $validated['payment_date'],
            'payment_type' => $validated['payment_type'],
            'label' => $label !== '' ? $label : null,
            'payment_method' => $paymentMethod,
            'notes' => $notes !== '' ? $notes : null,
            'recorded_by' => $user->id,
        ]);

        if ($project) {
            $project->unsetRelation('payments');
            $project->syncCompletionState();
            \App\Services\ProjectInvoiceService::ensureForProject($project, $user->id);
            \App\Services\ProjectInvoiceService::syncProjectPayment($project, $payment, $user->id);
        } else {
            \App\Services\ProjectInvoiceService::createForDirectPayment($customer, $payment, $user->id);
        }

        $descTarget = $project ? $project->title : 'Direct / Retainer';
        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $user->id,
            'action' => 'payment_booked',
            'title' => 'Payment marked as paid',
            'description' => '₹' . number_format((float) $payment->amount) . " · {$descTarget}" . ($payment->label ? " ({$payment->label})" : ''),
        ]);

        return $this->sendResponse([
            'payment' => [
                'id' => $payment->id,
                'project_id' => $payment->project_id,
                'customer_id' => $payment->customer_id,
                'amount' => round((float) $payment->amount, 2),
                'payment_date' => optional($payment->payment_date)->toDateString(),
                'payment_type' => $payment->payment_type,
                'label' => $payment->label,
                'payment_method' => $payment->payment_method,
            ],
        ], 'Payment marked as paid successfully.', 201);
    }

    /**
     * Remove a recorded payment from a Customer.
     */
    public function destroyPayment(Request $request, Customer $customer, ProjectPayment $payment)
    {
        $this->authorize('view', $customer);
        $user = $request->user();

        if (! $this->canBookPayment($user)) {
            abort(403, 'You do not have permission to remove payments.');
        }

        $belongsToCustomer = (int) $payment->customer_id === (int) $customer->id
            || ($payment->project && (int) $payment->project->customer_id === (int) $customer->id);
        if (! $belongsToCustomer) {
            abort(404);
        }

        $project = $payment->project;
        $amount = (float) $payment->amount;
        $payment->delete();

        if ($project) {
            $project->unsetRelation('payments');
            $project->syncCompletionState();
        }

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $user->id,
            'action' => 'payment_removed',
            'title' => 'Payment removed',
            'description' => '₹' . number_format($amount) . ' payment entry removed.',
        ]);

        return $this->sendResponse([], 'Payment entry removed.');
    }

    private function canBookPayment(User $user): bool
    {
        return $user->isAdmin()
            || $user->can('customers.edit')
            || $user->can('invoices.create')
            || $user->can('invoices.edit');
    }

    /**
     * Compute booked, pending, and completion % for a client combining project deals and MRR retainers.
     *
     * @return array{booked: float, pending: float, percent: int}
     */
    private function computeClientPaymentStats(
        float $projectDealValue,
        float $projectPaid,
        float $projectPending,
        float $directPaid,
        float $monthlyMrr
    ): array {
        $totalPaid = round($projectPaid + $directPaid, 2);
        $mrr = round(max(0.0, $monthlyMrr), 2);

        $includeMrrTarget = $mrr > 0 && ($projectDealValue <= 0 || $directPaid > 0);
        $retainerTarget = $includeMrrTarget ? $mrr : 0.0;
        $retainerPending = $includeMrrTarget ? round(max(0.0, $mrr - $directPaid), 2) : 0.0;

        $effectiveTarget = round($projectDealValue + $retainerTarget, 2);
        $effectivePending = round($projectPending + $retainerPending, 2);

        $percent = $effectiveTarget > 0
            ? (int) min(100, round(($totalPaid / $effectiveTarget) * 100))
            : 0;

        return [
            'booked' => $totalPaid,
            'pending' => $effectivePending,
            'percent' => $percent,
        ];
    }

    /**
     * Fetch client onboarding profile + questionnaire for a customer (Staff read access).
     */
    public function onboarding(Request $request, Customer $customer, PortalOnboardingController $onboarding)
    {
        $this->authorize('view', $customer);

        $portalUser = $this->resolveOnboardingPortalUser($customer);

        if (! $portalUser) {
            return $this->sendResponse([
                'has_portal_user' => false,
                'portal_user' => null,
                'completed' => false,
                'completed_at' => null,
                'profile' => null,
                'answers' => [],
                'business_types' => config('client_onboarding.business_types'),
                'objectives' => config('client_onboarding.objectives'),
                'services' => config('client_onboarding.services'),
                'budgets' => config('client_onboarding.budgets'),
                'channels' => config('client_onboarding.channels'),
                'update_frequencies' => config('client_onboarding.update_frequencies'),
                'approval_turnarounds' => config('client_onboarding.approval_turnarounds'),
                'shoots' => config('client_onboarding.shoots'),
                'previous_marketing' => config('client_onboarding.previous_marketing'),
            ], 'No client portal account linked to this customer yet.');
        }

        $options = $onboarding->options($portalUser);

        return $this->sendResponse([
            'has_portal_user' => true,
            'portal_user' => [
                'id' => $portalUser->id,
                'name' => $portalUser->name,
                'email' => $portalUser->email,
            ],
            'completed_at' => optional($portalUser->clientProfile?->completed_at)->toIso8601String(),
            ...$options,
        ], 'Customer onboarding loaded.');
    }

    /**
     * Update client onboarding profile + questionnaire for a customer (Staff write access).
     */
    public function updateOnboarding(Request $request, Customer $customer, PortalOnboardingController $onboarding)
    {
        $this->authorize('update', $customer);

        $portalUser = $this->resolveOnboardingPortalUser($customer);
        if (! $portalUser) {
            return $this->sendError('Link a Client Portal account to this customer before editing onboarding details.', [], 422);
        }

        $types = array_keys(config('client_onboarding.business_types', []));
        $objectives = array_keys(config('client_onboarding.objectives', []));
        $services = array_keys(config('client_onboarding.services', []));

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'designation' => ['nullable', 'string', 'max:100'],
            'business_type' => ['nullable', Rule::in($types)],
            'business_type_other' => ['nullable', 'string', 'max:150'],
            'company_name' => ['nullable', 'string', 'max:150'],
            'website' => ['nullable', 'string', 'max:255'],
            'gst_number' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
            'billing_name' => ['nullable', 'string', 'max:150'],
            'billing_email' => ['nullable', 'email', 'max:255'],
            'billing_phone' => ['nullable', 'string', 'max:30'],
            'preferred_contact' => ['nullable', Rule::in(array_keys(config('client_onboarding.channels', [])))],
            'notes' => ['nullable', 'string', 'max:1000'],
            'owner_name' => ['nullable', 'string', 'max:150'],
            'contact_person' => ['nullable', 'string', 'max:150'],
            'business_email' => ['nullable', 'email', 'max:255'],
            'whatsapp_number' => ['nullable', 'string', 'max:30'],
            'instagram' => ['nullable', 'string', 'max:255'],
            'facebook' => ['nullable', 'string', 'max:255'],
            'linkedin' => ['nullable', 'string', 'max:255'],
            'youtube' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'products_services' => ['nullable', 'string', 'max:2000'],
            'years_operating' => ['nullable', 'string', 'max:100'],
            'uniqueness' => ['nullable', 'string', 'max:1000'],
            'ideal_customers' => ['nullable', 'string', 'max:2000'],
            'business_goals' => ['nullable', 'string', 'max:2000'],
            'objectives' => ['nullable', 'array'],
            'objectives.*' => [Rule::in($objectives)],
            'priorities' => ['nullable', 'array', 'max:3'],
            'priorities.*' => [Rule::in($objectives)],
            'services' => ['nullable', 'array'],
            'services.*' => [Rule::in($services)],
            'monthly_budget' => ['nullable', Rule::in(array_keys(config('client_onboarding.budgets', [])))],
            'ads_budget' => ['nullable', Rule::in(array_keys(config('client_onboarding.budgets', [])))],
            'shoots' => ['nullable', Rule::in(array_keys(config('client_onboarding.shoots', [])))],
            'previous_marketing' => ['nullable', Rule::in(array_keys(config('client_onboarding.previous_marketing', [])))],
            'previous_results' => ['nullable', 'string', 'max:2000'],
            'expectations' => ['nullable', 'string', 'max:2000'],
            'timeline' => ['nullable', 'string', 'max:150'],
            'success_90' => ['nullable', 'string', 'max:2000'],
            'asset_logo' => ['nullable', 'string', 'max:500'],
            'asset_brand_guidelines' => ['nullable', 'string', 'max:500'],
            'asset_company_profile' => ['nullable', 'string', 'max:500'],
            'asset_product_images' => ['nullable', 'string', 'max:500'],
            'asset_testimonials' => ['nullable', 'string', 'max:500'],
            'competitors' => ['nullable', 'string', 'max:1000'],
            'competitor_websites' => ['nullable', 'string', 'max:1000'],
            'competitor_instagram' => ['nullable', 'string', 'max:1000'],
            'inspiring_brands' => ['nullable', 'string', 'max:1000'],
            'campaign_references' => ['nullable', 'string', 'max:1000'],
            'likes_about_brands' => ['nullable', 'string', 'max:1000'],
            'dislikes' => ['nullable', 'string', 'max:1000'],
            'avoid_communication' => ['nullable', 'string', 'max:1000'],
            'primary_contact' => ['nullable', 'string', 'max:150'],
            'approver' => ['nullable', 'string', 'max:150'],
            'update_frequency' => ['nullable', Rule::in(array_keys(config('client_onboarding.update_frequencies', [])))],
            'approval_turnaround' => ['nullable', Rule::in(array_keys(config('client_onboarding.approval_turnarounds', [])))],
            'meeting_availability' => ['nullable', 'string', 'max:500'],
            'upcoming_launches' => ['nullable', 'string', 'max:1000'],
            'important_dates' => ['nullable', 'string', 'max:1000'],
            'advertising_restrictions' => ['nullable', 'string', 'max:1000'],
            'other_challenges' => ['nullable', 'string', 'max:1000'],
            'anything_else' => ['nullable', 'string', 'max:2000'],
            'business' => ['nullable', 'array'],
        ]);

        if (! empty($validated['name']) && $validated['name'] !== $portalUser->name) {
            $portalUser->forceFill(['name' => $validated['name']])->save();
        }

        $profile = ClientProfile::firstOrNew(['user_id' => $portalUser->id]);
        $existingQ = is_array($profile->questionnaire) ? $profile->questionnaire : [];

        $profileFields = [
            'phone', 'designation', 'business_type', 'company_name', 'website', 'gst_number',
            'address', 'city', 'state', 'postal_code', 'country', 'billing_name',
            'billing_email', 'billing_phone', 'preferred_contact', 'notes',
        ];
        foreach ($profileFields as $field) {
            if (array_key_exists($field, $validated)) {
                $profile->{$field} = is_string($validated[$field]) && trim($validated[$field]) === ''
                    ? null
                    : $validated[$field];
            }
        }

        $textKeys = [
            'owner_name', 'contact_person', 'business_email', 'whatsapp_number', 'business_type_other',
            'instagram', 'facebook', 'linkedin', 'youtube', 'description', 'products_services',
            'years_operating', 'uniqueness', 'ideal_customers', 'business_goals',
            'monthly_budget', 'ads_budget', 'shoots', 'previous_marketing', 'previous_results',
            'expectations', 'timeline', 'success_90', 'asset_logo', 'asset_brand_guidelines',
            'asset_company_profile', 'asset_product_images', 'asset_testimonials',
            'competitors', 'competitor_websites', 'competitor_instagram', 'inspiring_brands',
            'campaign_references', 'likes_about_brands', 'dislikes', 'avoid_communication',
            'primary_contact', 'approver', 'update_frequency', 'approval_turnaround',
            'meeting_availability', 'upcoming_launches', 'important_dates',
            'advertising_restrictions', 'other_challenges', 'anything_else',
        ];
        foreach ($textKeys as $key) {
            if (array_key_exists($key, $validated)) {
                $val = $validated[$key];
                $existingQ[$key] = is_string($val) && trim($val) === '' ? null : $val;
            }
        }

        foreach (['objectives', 'priorities', 'services'] as $arrKey) {
            if (array_key_exists($arrKey, $validated)) {
                $existingQ[$arrKey] = array_values(array_unique($validated[$arrKey] ?? []));
            }
        }

        if (array_key_exists('business', $validated) && is_array($validated['business'])) {
            $bizType = $profile->business_type;
            $bizOut = [];
            foreach ($validated['business'] as $k => $v) {
                $cleanKey = $bizType && str_starts_with((string) $k, "{$bizType}_")
                    ? substr((string) $k, strlen("{$bizType}_"))
                    : (string) $k;
                if (is_string($v) && trim($v) !== '') {
                    $bizOut[$cleanKey] = trim($v);
                }
            }
            $existingQ['business'] = $bizOut;
        }

        $profile->questionnaire = $existingQ;
        $profile->save();

        CustomerActivity::create([
            'customer_id' => $customer->id,
            'user_id' => $request->user()->id,
            'action' => 'onboarding_updated',
            'title' => 'Onboarding form updated',
            'description' => 'Updated client onboarding profile details.',
        ]);

        $portalUser->refresh()->load('clientProfile');

        return $this->sendResponse([
            'has_portal_user' => true,
            'portal_user' => [
                'id' => $portalUser->id,
                'name' => $portalUser->name,
                'email' => $portalUser->email,
            ],
            'completed_at' => optional($portalUser->clientProfile?->completed_at)->toIso8601String(),
            ...$onboarding->options($portalUser),
        ], 'Customer onboarding updated.');
    }

    private function resolveOnboardingPortalUser(Customer $customer): ?User
    {
        $users = $customer->portalUsers()->with('clientProfile')->get();
        if ($users->isEmpty()) {
            return null;
        }

        return $users->first(fn (User $u) => $u->clientProfile?->completed_at !== null)
            ?? $users->first(fn (User $u) => $u->clientProfile !== null)
            ?? $users->first();
    }
}
