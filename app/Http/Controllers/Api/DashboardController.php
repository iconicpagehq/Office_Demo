<?php

namespace App\Http\Controllers\Api;

use App\Models\Customer;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowup;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Rbac\DataScope;
use App\Rbac\Rbac;
use App\Support\Navigation;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * Dashboard payload for the standalone SPA. Mirrors the figures the legacy
 * Blade dashboard shows, scoped to what the signed-in user may see.
 */
class DashboardController extends BaseApiController
{
    public function index(Request $request)
    {
        $user = $request->user();

        $customerQuery = Customer::query()->applyDataScope($user, 'customers');
        $leadQuery = Lead::query()->applyDataScope($user, 'leads');
        $expenseQuery = Expense::query()->applyDataScope($user, 'expenses');
        $invoiceQuery = Invoice::query()->applyDataScope($user, 'invoices');

        $totalCustomers = (clone $customerQuery)->count();
        $totalLeads = (clone $leadQuery)->count();
        $convertedLeads = (clone $leadQuery)->where('status', 'converted')->count();
        $conversionRate = $totalLeads > 0 ? round(($convertedLeads / $totalLeads) * 100, 2) : 0;

        $leadsByStatus = [
            'New' => (clone $leadQuery)->where('status', 'new')->count(),
            'Contacted' => (clone $leadQuery)->where('status', 'contacted')->count(),
            'Interested' => (clone $leadQuery)->where('status', 'interested')->count(),
            'Qualified' => (clone $leadQuery)->where('status', 'qualified')->count(),
            'Converted' => $convertedLeads,
            'Lost' => (clone $leadQuery)->where('status', 'lost')->count(),
        ];

        $invoiceOwnerIds = null;
        if (DataScope::scopeFor($user, 'invoices') !== DataScope::ALL) {
            $invoiceOwnerIds = DataScope::scopeFor($user, 'invoices') === DataScope::TEAM
                ? DataScope::teamIds($user)
                : [$user->id];
        }

        $customerOwnerIds = null;
        if (DataScope::scopeFor($user, 'customers') !== DataScope::ALL) {
            $customerOwnerIds = DataScope::scopeFor($user, 'customers') === DataScope::TEAM
                ? DataScope::teamIds($user)
                : [$user->id];
        }

        $paidInvoices = (float) DB::table('invoice_payments')
            ->join('invoices', 'invoices.id', '=', 'invoice_payments.invoice_id')
            ->whereNotIn('invoices.status', ['cancelled'])
            ->when($invoiceOwnerIds !== null, fn ($q) => $q->whereIn('invoices.created_by', $invoiceOwnerIds))
            ->sum('invoice_payments.amount');

        $paidByInvoiceSub = DB::table('invoice_payments')
            ->select('invoice_id', DB::raw('SUM(amount) as paid_amount'))
            ->groupBy('invoice_id');

        $overdueInvoices = (float) DB::table('invoices')
            ->leftJoinSub($paidByInvoiceSub, 'p', fn ($join) => $join->on('p.invoice_id', '=', 'invoices.id'))
            ->whereDate('invoices.due_date', '<', now()->toDateString())
            ->whereNotIn('invoices.status', ['paid', 'cancelled'])
            ->when($invoiceOwnerIds !== null, fn ($q) => $q->whereIn('invoices.created_by', $invoiceOwnerIds))
            ->selectRaw('COALESCE(SUM('.\App\Support\MonthExpression::greatest(
                'invoices.total_amount - COALESCE(p.paid_amount, 0)',
                '0'
            ).'), 0) as overdue_due_total')
            ->value('overdue_due_total');

        $totalInvoiceAmount = (clone $invoiceQuery)->whereNotIn('status', ['cancelled'])->sum('total_amount');
        $pendingInvoices = (clone $invoiceQuery)->whereIn('status', ['sent', 'partial'])->sum('total_amount');
        $unpaidInvoices = max(0, (float) $totalInvoiceAmount - $paidInvoices);

        $invoiceCountNonCancelled = (clone $invoiceQuery)->whereNotIn('status', ['cancelled'])->count();
        $averageInvoiceValue = $invoiceCountNonCancelled > 0
            ? round((float) $totalInvoiceAmount / $invoiceCountNonCancelled, 2)
            : 0;

        $invoicesByStatus = [
            'Draft' => (clone $invoiceQuery)->where('status', 'draft')->count(),
            'Sent' => (clone $invoiceQuery)->where('status', 'sent')->count(),
            'Partial' => (clone $invoiceQuery)->where('status', 'partial')->count(),
            'Paid' => (clone $invoiceQuery)->where('status', 'paid')->count(),
            'Overdue' => (clone $invoiceQuery)->overdue()->count(),
        ];

        $activeCustomers = (clone $customerQuery)->where('status', 'active')->count();
        $inactiveCustomers = (clone $customerQuery)->where('status', 'inactive')->count();

        // Month-over-month growth
        $currentMonthStart = now()->startOfMonth()->toDateString();
        $currentMonthEnd = now()->endOfMonth()->toDateString();
        $prevMonthStart = now()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $prevMonthEnd = now()->subMonthNoOverflow()->endOfMonth()->toDateString();

        $currentMonthLeads = Lead::applyDataScope($user, 'leads')
            ->whereBetween('created_at', [$currentMonthStart.' 00:00:00', $currentMonthEnd.' 23:59:59'])->count();
        $prevMonthLeads = Lead::applyDataScope($user, 'leads')
            ->whereBetween('created_at', [$prevMonthStart.' 00:00:00', $prevMonthEnd.' 23:59:59'])->count();

        $currentMonthConverted = Lead::applyDataScope($user, 'leads')->where('status', 'converted')
            ->whereBetween('updated_at', [$currentMonthStart.' 00:00:00', $currentMonthEnd.' 23:59:59'])->count();
        $prevMonthConverted = Lead::applyDataScope($user, 'leads')->where('status', 'converted')
            ->whereBetween('updated_at', [$prevMonthStart.' 00:00:00', $prevMonthEnd.' 23:59:59'])->count();

        $currentMonthRevenue = (float) DB::table('invoice_payments')
            ->whereBetween('payment_date', [$currentMonthStart, $currentMonthEnd])->sum('amount');
        $prevMonthRevenue = (float) DB::table('invoice_payments')
            ->whereBetween('payment_date', [$prevMonthStart, $prevMonthEnd])->sum('amount');

        $currentMonthExpenses = (float) Expense::applyDataScope($user, 'expenses')->where('status', 'approved')
            ->whereBetween('expense_date', [$currentMonthStart, $currentMonthEnd])->sum('amount');
        $prevMonthExpenses = (float) Expense::applyDataScope($user, 'expenses')->where('status', 'approved')
            ->whereBetween('expense_date', [$prevMonthStart, $prevMonthEnd])->sum('amount');

        $currentMonthProfit = $currentMonthRevenue - $currentMonthExpenses;
        $prevMonthProfit = $prevMonthRevenue - $prevMonthExpenses;

        $growth = [
            'leads' => $this->percentChange($currentMonthLeads, $prevMonthLeads),
            'revenue' => $this->percentChange($currentMonthRevenue, $prevMonthRevenue),
            'expenses' => $this->percentChange($currentMonthExpenses, $prevMonthExpenses),
            'profit' => $this->percentChange($currentMonthProfit, $prevMonthProfit),
            'conversion' => $this->percentChange(
                $currentMonthLeads > 0 ? ($currentMonthConverted / $currentMonthLeads) * 100 : 0,
                $prevMonthLeads > 0 ? ($prevMonthConverted / $prevMonthLeads) * 100 : 0
            ),
            'paid' => $this->percentChange($currentMonthRevenue, $prevMonthRevenue),
            'overdue' => null,
        ];

        // Monthly P&L (last 6 months)
        $months = collect(range(5, 0))->map(fn ($i) => now()->subMonths($i)->format('Y-m'));
        $revenueByMonth = DB::table('invoice_payments')
            ->select(DB::raw(\App\Support\MonthExpression::for('payment_date').' as month'), DB::raw('SUM(amount) as total'))
            ->where('payment_date', '>=', now()->subMonths(5)->startOfMonth()->toDateString())
            ->groupBy('month')
            ->pluck('total', 'month');
        $expenseByMonth = Expense::query()
            ->applyDataScope($user, 'expenses')
            ->select(DB::raw(\App\Support\MonthExpression::for('expense_date').' as month'), DB::raw('SUM(amount) as total'))
            ->where('status', 'approved')
            ->where('expense_date', '>=', now()->subMonths(5)->startOfMonth()->toDateString())
            ->groupBy('month')
            ->pluck('total', 'month');

        $monthlyPnL = $months->map(function ($month) use ($revenueByMonth, $expenseByMonth) {
            $rev = (float) ($revenueByMonth[$month] ?? 0);
            $exp = (float) ($expenseByMonth[$month] ?? 0);

            return ['month' => $month, 'revenue' => $rev, 'expenses' => $exp, 'profit' => $rev - $exp];
        })->values();

        $recentActivities = LeadActivity::has('lead')
            ->with(['lead:id,name,email,company', 'user:id,name'])
            ->whereHas('lead', fn ($q) => $q->applyDataScope($user, 'leads'))
            ->when(! $user->isAdmin() && ! $user->isManager(), fn ($q) => $q->where('user_id', $user->id))
            ->latest()
            ->take(8)
            ->get();

        $upcomingFollowups = LeadFollowup::has('lead')
            ->where('status', 'pending')
            ->where('followup_date', '>=', now())
            ->with(['lead:id,name,email,company', 'user:id,name'])
            ->whereHas('lead', fn ($q) => $q->applyDataScope($user, 'leads'))
            ->orderBy('followup_date')
            ->take(10)
            ->get();

        $topPayingCustomers = DB::table('invoice_payments')
            ->join('invoices', 'invoices.id', '=', 'invoice_payments.invoice_id')
            ->join('customers', 'customers.id', '=', 'invoices.customer_id')
            ->whereNotIn('invoices.status', ['cancelled'])
            ->when($invoiceOwnerIds !== null, fn ($q) => $q->whereIn('invoices.created_by', $invoiceOwnerIds))
            ->when($customerOwnerIds !== null, fn ($q) => $q->whereIn('customers.created_by', $customerOwnerIds))
            ->select('customers.id', 'customers.name', 'customers.email', 'customers.company', DB::raw('SUM(invoice_payments.amount) as total_paid'))
            ->groupBy('customers.id', 'customers.name', 'customers.email', 'customers.company')
            ->orderByDesc('total_paid')
            ->limit(5)
            ->get();

        $canInvoices = $user->can('invoices.view');
        $canExpenses = $user->can('expenses.view');
        $canLeads = Navigation::can($user, 'leads.view');
        $canCustomers = Navigation::can($user, 'customers.view');
        $canFollowups = Navigation::can($user, 'followups.view');
        $canTasks = Navigation::can($user, 'tasks.view');
        $canMyAttendance = Navigation::can($user, 'my_attendance.view');
        $canMyLeaves = Navigation::can($user, 'my_leaves.view');
        $canMyExpenses = Navigation::can($user, 'my_expenses.view');
        $canMyKyc = Navigation::can($user, 'my_kyc.view');
        $canHrStats = $user->isAdmin() || ($user->can('attendance.view') && $user->can('leaves.view'));

        $todayDate = \Carbon\Carbon::today()->toDateString();
        $todayAttendance = $canMyAttendance
            ? \App\Models\Attendance::where('user_id', $user->id)
                ->whereDate('date', $todayDate)
                ->first()
            : null;

        $shift = null;
        if ($canMyAttendance && $todayAttendance) {
            $workedMinutes = (int) $todayAttendance->total_minutes;
            if ($workedMinutes === 0 && $todayAttendance->check_in && ! $todayAttendance->check_out) {
                $workedMinutes = max(0, \Carbon\Carbon::parse($todayAttendance->check_in)->diffInMinutes(now()));
            }
            $shift = [
                'state' => $todayAttendance->check_out ? 'out' : ($todayAttendance->check_in ? 'in' : 'none'),
                'check_in' => $todayAttendance->check_in ? \Carbon\Carbon::parse($todayAttendance->check_in)->format('h:i A') : null,
                'check_out' => $todayAttendance->check_out ? \Carbon\Carbon::parse($todayAttendance->check_out)->format('h:i A') : null,
                'worked' => intdiv($workedMinutes, 60).'h '.($workedMinutes % 60).'m',
            ];
        }

        $taskSummary = null;
        if ($canTasks && ! $user->isAdmin()) {
            $taskSummary = [
                'active' => \App\Models\Task::where('assigned_to', $user->id)
                    ->whereIn('status', ['pending', 'in_progress'])->count(),
                'completed' => \App\Models\Task::where('assigned_to', $user->id)
                    ->where('status', 'completed')->count(),
                'overdue' => \App\Models\Task::where('assigned_to', $user->id)
                    ->whereIn('status', ['pending', 'in_progress'])
                    ->whereNotNull('due_date')
                    ->whereDate('due_date', '<', $todayDate)->count(),
                'total' => \App\Models\Task::where('assigned_to', $user->id)->count(),
            ];
        }

        $hrStats = null;
        if ($canHrStats) {
            $hrStats = [
                'total_employees' => \App\Models\User::active()
                    ->whereDoesntHave('roles', fn ($q) => $q->where('name', Rbac::ADMIN_ROLE))->count(),
                'present_today' => \App\Models\Attendance::whereDate('date', $todayDate)
                    ->whereIn('status', ['present', 'late', 'half_day'])->count(),
                'late_today' => \App\Models\Attendance::whereDate('date', $todayDate)->where('status', 'late')->count(),
                'on_leave_today' => max(
                    \App\Models\LeaveRequest::where('status', 'approved')
                        ->whereDate('start_date', '<=', $todayDate)->whereDate('end_date', '>=', $todayDate)->count(),
                    \App\Models\Attendance::whereDate('date', $todayDate)->where('status', 'on_leave')->count()
                ),
                'pending_leaves' => \App\Models\LeaveRequest::where('status', 'pending')->count(),
            ];
        }

        $adminCommandCenter = $user->isAdmin()
            ? $this->buildAdminCommandCenter($todayDate)
            : null;

        return $this->sendResponse([
            'user' => [
                'name' => $user->name,
                'first_name' => strtok($user->name ?? '', ' ') ?: $user->name,
                'is_admin' => $user->isAdmin(),
                'role_label' => $user->isAdmin() ? 'Admin' : ($user->roles->first()?->name ?? 'Team Member'),
            ],
            'capabilities' => [
                'invoices' => $canInvoices,
                'expenses' => $canExpenses,
                'leads' => $canLeads,
                'customers' => $canCustomers,
                'followups' => $canFollowups,
                'tasks' => $canTasks,
                'my_attendance' => $canMyAttendance,
                'my_leaves' => $canMyLeaves,
                'my_expenses' => $canMyExpenses,
                'my_kyc' => $canMyKyc,
                'hr_stats' => $canHrStats,
            ],
            'shift' => $shift,
            'taskSummary' => $taskSummary,
            'stats' => [
                'revenue' => $canInvoices ? (float) $currentMonthRevenue : 0.0,
                'outstanding' => $canInvoices ? (float) $unpaidInvoices : 0.0,
                'overdue' => $canInvoices ? (float) $overdueInvoices : 0.0,
                'leads' => $canLeads ? $totalLeads : 0,
                'converted' => $canLeads ? $convertedLeads : 0,
                'customers' => $canCustomers ? $totalCustomers : 0,
                'active_customers' => $canCustomers ? $activeCustomers : 0,
                'inactive_customers' => $canCustomers ? $inactiveCustomers : 0,
                'expenses' => $canExpenses ? (float) $currentMonthExpenses : 0.0,
                'profit' => ($canInvoices && $canExpenses) ? (float) $currentMonthProfit : 0.0,
                'paid_amount' => $canInvoices ? (float) $paidInvoices : 0.0,
                'invoiced' => $canInvoices ? (float) $totalInvoiceAmount : 0.0,
                'pending_invoices' => $canInvoices ? (float) $pendingInvoices : 0.0,
                'avg_invoice' => $canInvoices ? (float) $averageInvoiceValue : 0.0,
                'conversion_rate' => $canLeads ? $conversionRate : 0.0,
            ],
            'growth' => $growth,
            'leadsByStatus' => $canLeads ? $leadsByStatus : [],
            'invoicesByStatus' => $canInvoices ? $invoicesByStatus : [],
            'monthlyPnL' => ($canInvoices || $canExpenses)
                ? $monthlyPnL->map(fn ($row) => [
                    'month' => \Carbon\Carbon::parse($row['month'].'-01')->format('M'),
                    'revenue' => $canInvoices ? (float) $row['revenue'] : 0.0,
                    'expenses' => $canExpenses ? (float) $row['expenses'] : 0.0,
                    'profit' => ($canInvoices && $canExpenses) ? (float) $row['profit'] : 0.0,
                ])->values()
                : [],
            'recentActivities' => $canLeads
                ? $recentActivities->map(fn ($activity) => [
                    'id' => $activity->id,
                    'user' => $activity->user->name ?? 'User',
                    'description' => $activity->description,
                    'lead_name' => $activity->lead->name ?? null,
                    'lead_url' => $activity->lead ? route('leads.show', $activity->lead_id) : null,
                    'time' => $activity->created_at?->diffForHumans(),
                ])->values()
                : [],
            'upcomingFollowups' => $canFollowups
                ? $upcomingFollowups->map(fn ($followup) => [
                    'id' => $followup->id,
                    'lead_name' => $followup->lead->name ?? 'Lead',
                    'lead_url' => route('leads.show', $followup->lead_id),
                    'type' => $followup->followup_type,
                    'date' => $followup->followup_date?->format('M d, Y'),
                    'time' => $followup->followup_date?->format('h:i A'),
                ])->values()
                : [],
            'topPayingCustomers' => ($canCustomers && $canInvoices)
                ? $topPayingCustomers->map(fn ($customer) => [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'meta' => $customer->company ?: $customer->email,
                    'paid' => (float) $customer->total_paid,
                ])->values()
                : [],
            'hrStats' => $hrStats,
            'admin_command_center' => $adminCommandCenter,
            'links' => [
                'leads' => $canLeads ? route('leads.index') : null,
                'customers' => $canCustomers ? route('customers.index') : null,
                'invoices' => $canInvoices ? route('invoices.index') : null,
                'tasks' => ($canTasks && Route::has('tasks.index')) ? route('tasks.index') : null,
                'projects' => (($canTasks || ($user->isSales() && $canCustomers)) && Route::has('projects.index')) ? route('projects.index') : null,
                'attendance' => ($canMyAttendance && Route::has('my-attendance.index')) ? route('my-attendance.index') : null,
                'leaves' => ($canMyLeaves && Route::has('my-leaves.index')) ? route('my-leaves.index') : null,
                'expenses' => $canExpenses ? '/expenses' : ($canMyExpenses ? '/my-expenses' : null),
                'kyc' => $canMyKyc ? '/my-kyc' : null,
            ],
        ], 'Dashboard loaded.');
    }

    private function buildAdminCommandCenter(string $todayDate): array
    {
        $now = Carbon::now();
        $monthStart = $now->copy()->startOfMonth();
        $monthEnd = $now->copy()->endOfMonth();

        // 1. MRR from active clients
        $mrr = round((float) Customer::where('status', 'active')->sum('monthly_mrr'), 2);
        $activeClientsCount = Customer::where('status', 'active')->count();
        $mrrClientsCount = Customer::where('status', 'active')->where('monthly_mrr', '>', 0)->count();

        // 2. Last 6 months rolling buckets (safe startOfMonth stepping)
        $trendBuckets = [];
        for ($i = 5; $i >= 0; $i--) {
            $dt = $now->copy()->startOfMonth()->subMonthsNoOverflow($i);
            $key = $dt->format('Y-m');
            $trendBuckets[$key] = [
                'key' => $key,
                'label' => $dt->format('M'),
                'full_label' => $dt->format('M Y'),
                'work_booked' => 0.0,
                'payment_booked' => 0.0,
            ];
        }

        // 3. Projects financial KPIs & 6-month work/payment trend
        $projects = Project::query()
            ->where('status', '!=', 'archived')
            ->with('payments:id,project_id,amount,payment_date,created_at')
            ->get();

        $activeProjectsCount = 0;
        $deliveredDueCount = 0;
        $workBookedThisMonth = 0.0;
        $paymentBookedThisMonth = 0.0;
        $paymentsThisMonthCount = 0;
        $pendingToCollect = 0.0;

        foreach ($projects as $project) {
            $state = $project->lifecycleState();
            if (in_array($state, ['in_progress', 'on_hold', 'delivered_due'], true)) {
                $activeProjectsCount++;
            }
            if ($state === 'delivered_due') {
                $deliveredDueCount++;
            }

            $deal = round((float) ($project->deal_value ?? 0), 2);
            $pendingToCollect += $project->paymentPending();

            $workDate = $project->start_date ?? $project->created_at;
            if ($workDate) {
                if ($workDate->betweenIncluded($monthStart, $monthEnd)) {
                    $workBookedThisMonth += $deal;
                }
                $workKey = $workDate->format('Y-m');
                if (isset($trendBuckets[$workKey])) {
                    $trendBuckets[$workKey]['work_booked'] += $deal;
                }
            }

            foreach ($project->payments as $payment) {
                $amount = round((float) ($payment->amount ?? 0), 2);
                $pDate = $payment->payment_date ?? $payment->created_at;
                if ($pDate) {
                    if ($pDate->betweenIncluded($monthStart, $monthEnd)) {
                        $paymentBookedThisMonth += $amount;
                        $paymentsThisMonthCount++;
                    }
                    $payKey = $pDate->format('Y-m');
                    if (isset($trendBuckets[$payKey])) {
                        $trendBuckets[$payKey]['payment_booked'] += $amount;
                    }
                }
            }
        }

        $moneyTrend = array_values(array_map(fn (array $b) => [
            'key' => $b['key'],
            'label' => $b['label'],
            'full_label' => $b['full_label'],
            'work_booked' => round($b['work_booked'], 2),
            'payment_booked' => round($b['payment_booked'], 2),
        ], $trendBuckets));

        // 4. My Day — upcoming & overdue follow-ups, topped up with due tasks if fewer than 5
        $myDay = [];
        $followups = LeadFollowup::query()
            ->has('lead')
            ->where('status', 'pending')
            ->with(['lead:id,name,company,source,status'])
            ->orderBy('followup_date')
            ->limit(6)
            ->get();

        foreach ($followups as $followup) {
            $lead = $followup->lead;
            $fDate = $followup->followup_date;
            $isOverdue = $fDate !== null && $fDate->isPast();
            $dateLabel = null;
            if ($fDate) {
                $dateLabel = $fDate->isToday()
                    ? 'Today · '.$fDate->format('h:i A')
                    : $fDate->format('d M, h:i A');
            }

            $myDay[] = [
                'id' => 'followup-'.$followup->id,
                'kind' => 'followup',
                'title' => $lead->name ?? 'Lead',
                'context' => $lead->company ?: ($lead->source ?: 'Lead'),
                'channel' => ucfirst(str_replace('_', ' ', (string) ($followup->followup_type ?: 'Follow up'))),
                'status_label' => ucfirst(str_replace('_', ' ', (string) ($lead->status ?? 'new'))),
                'status_key' => $lead->status ?? 'new',
                'badge' => $isOverdue ? 'Overdue' : 'Follow up',
                'is_overdue' => $isOverdue,
                'date_label' => $dateLabel,
                'href' => '/leads/'.$followup->lead_id,
            ];
        }

        if (count($myDay) < 5) {
            $needed = 5 - count($myDay);
            $dueTasks = Task::query()
                ->whereNotIn('status', ['completed', 'cancelled'])
                ->with(['assignee:id,name', 'project:id,title'])
                ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END ASC')
                ->orderBy('due_date')
                ->orderByDesc('id')
                ->limit($needed)
                ->get();

            foreach ($dueTasks as $task) {
                $isOverdue = $task->due_date !== null && $task->due_date->lt(Carbon::parse($todayDate));
                $myDay[] = [
                    'id' => 'task-'.$task->id,
                    'kind' => 'task',
                    'title' => $task->title,
                    'context' => $task->project?->title ?: ($task->department ?: 'Task'),
                    'channel' => $task->assignee?->name ?: 'Unassigned',
                    'status_label' => Task::STATUSES[$task->status] ?? ucfirst(str_replace('_', ' ', (string) $task->status)),
                    'status_key' => $task->status,
                    'badge' => $isOverdue ? 'Overdue task' : 'Task',
                    'is_overdue' => $isOverdue,
                    'date_label' => $task->due_date ? $task->due_date->format('d M') : null,
                    'href' => '/tasks/'.$task->id,
                ];
            }
        }

        // 5. Pipeline Snapshot
        $leadCounts = Lead::query()
            ->select('status', DB::raw('COUNT(*) as total'))
            ->groupBy('status')
            ->pluck('total', 'status');

        $stageDefs = [
            ['key' => 'new', 'label' => 'New', 'statuses' => ['new'], 'color' => '#002e79'],
            ['key' => 'contacted', 'label' => 'Contacted', 'statuses' => ['contacted'], 'color' => '#2563eb'],
            ['key' => 'follow_up', 'label' => 'Follow Up', 'statuses' => ['follow_up'], 'color' => '#d97706'],
            ['key' => 'interested', 'label' => 'Interested', 'statuses' => ['interested'], 'color' => '#7c3aed'],
            ['key' => 'qualified', 'label' => 'Qualified', 'statuses' => ['qualified'], 'color' => '#0891b2'],
            ['key' => 'converted', 'label' => 'Converted', 'statuses' => ['converted', 'won'], 'color' => '#0b8a62'],
            ['key' => 'lost', 'label' => 'Lost', 'statuses' => ['lost'], 'color' => '#9ca3af'],
        ];

        $stages = [];
        $pipelineTotal = 0;
        $convertedTotal = 0;
        $lostTotal = 0;

        foreach ($stageDefs as $def) {
            $count = 0;
            foreach ($def['statuses'] as $st) {
                $count += (int) ($leadCounts[$st] ?? 0);
            }
            $pipelineTotal += $count;
            if ($def['key'] === 'converted') {
                $convertedTotal = $count;
            }
            if ($def['key'] === 'lost') {
                $lostTotal = $count;
            }
            $stages[] = [
                'key' => $def['key'],
                'label' => $def['label'],
                'count' => $count,
                'color' => $def['color'],
            ];
        }

        $pipelineSnapshot = [
            'total_leads' => $pipelineTotal,
            'active_leads' => max(0, $pipelineTotal - $convertedTotal - $lostTotal),
            'converted_leads' => $convertedTotal,
            'conversion_rate' => $pipelineTotal > 0 ? round(($convertedTotal / $pipelineTotal) * 100, 1) : 0.0,
            'stages' => $stages,
        ];

        // 6. Team Capacity (open tasks per active non-admin employee)
        $openTaskRows = Task::query()
            ->whereNotNull('assigned_to')
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->select(
                'assigned_to',
                DB::raw('COUNT(*) as open_tasks'),
                DB::raw("SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) as in_progress_tasks"),
                DB::raw('SUM(CASE WHEN due_date IS NOT NULL AND due_date < ? THEN 1 ELSE 0 END) as overdue_tasks')
            )
            ->addBinding($todayDate, 'select')
            ->groupBy('assigned_to')
            ->get()
            ->keyBy('assigned_to');

        $employees = User::active()
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', Rbac::ADMIN_ROLE))
            ->select('id', 'name', 'department', 'designation')
            ->get();

        $totalOpenTasks = 0;
        $totalOverdueTasks = 0;

        $capacityList = $employees->map(function (User $emp) use ($openTaskRows, &$totalOpenTasks, &$totalOverdueTasks) {
            $row = $openTaskRows->get($emp->id);
            $open = (int) ($row->open_tasks ?? 0);
            $overdue = (int) ($row->overdue_tasks ?? 0);
            $inProgress = (int) ($row->in_progress_tasks ?? 0);
            $totalOpenTasks += $open;
            $totalOverdueTasks += $overdue;

            return [
                'id' => $emp->id,
                'name' => $emp->name,
                'department' => $emp->department ?: ($emp->designation ?: 'Team'),
                'open_tasks' => $open,
                'in_progress_tasks' => $inProgress,
                'overdue_tasks' => $overdue,
            ];
        })
            ->sort(function (array $a, array $b) {
                if ($a['open_tasks'] !== $b['open_tasks']) {
                    return $b['open_tasks'] <=> $a['open_tasks'];
                }
                if ($a['overdue_tasks'] !== $b['overdue_tasks']) {
                    return $b['overdue_tasks'] <=> $a['overdue_tasks'];
                }

                return strcasecmp($a['name'], $b['name']);
            })
            ->values();

        return [
            'kpis' => [
                'mrr' => $mrr,
                'active_clients_count' => $activeClientsCount,
                'mrr_clients_count' => $mrrClientsCount,
                'work_booked_this_month' => round($workBookedThisMonth, 2),
                'active_projects_count' => $activeProjectsCount,
                'delivered_due_count' => $deliveredDueCount,
                'payment_booked_this_month' => round($paymentBookedThisMonth, 2),
                'payments_this_month_count' => $paymentsThisMonthCount,
                'pending_to_collect' => round($pendingToCollect, 2),
                'total_projects_count' => $projects->count(),
            ],
            'money_trend' => $moneyTrend,
            'my_day' => $myDay,
            'pipeline_snapshot' => $pipelineSnapshot,
            'team_capacity' => [
                'total_open_tasks' => $totalOpenTasks,
                'total_overdue_tasks' => $totalOverdueTasks,
                'members' => $capacityList->take(8)->values(),
            ],
        ];
    }

    private function percentChange(float|int $current, float|int $previous): ?float
    {
        if ($previous == 0) {
            return $current == 0 ? 0.0 : 100.0;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }
}