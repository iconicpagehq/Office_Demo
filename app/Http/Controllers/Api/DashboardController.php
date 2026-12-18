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
        $todayDate = \Carbon\Carbon::today()->toDateString();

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

        $currentMonthStart = now()->startOfMonth()->toDateString();
        $currentMonthEnd = now()->endOfMonth()->toDateString();
        $prevMonthStart = now()->subMonthNoOverflow()->startOfMonth()->toDateString();
        $prevMonthEnd = now()->subMonthNoOverflow()->endOfMonth()->toDateString();

        // ---- Leads (1 grouped query + 1 month-growth query) ----
        $totalLeads = 0;
        $convertedLeads = 0;
        $conversionRate = 0;
        $leadsByStatus = [];
        $currentMonthLeads = 0;
        $prevMonthLeads = 0;
        $currentMonthConverted = 0;
        $prevMonthConverted = 0;
        $recentActivities = collect();

        if ($canLeads) {
            $leadCounts = Lead::query()
                ->applyDataScope($user, 'leads')
                ->select('status', DB::raw('COUNT(*) as total'))
                ->groupBy('status')
                ->pluck('total', 'status');

            $totalLeads = (int) $leadCounts->sum();
            $convertedLeads = (int) ($leadCounts['converted'] ?? 0) + (int) ($leadCounts['won'] ?? 0);
            $conversionRate = $totalLeads > 0 ? round(($convertedLeads / $totalLeads) * 100, 2) : 0;

            $leadsByStatus = [
                'New' => (int) ($leadCounts['new'] ?? 0),
                'Called' => (int) ($leadCounts['contacted'] ?? 0),
                'Called not picked' => (int) ($leadCounts['follow_up'] ?? 0),
                'Zoom meet done' => (int) ($leadCounts['interested'] ?? 0),
                'Quotation proposal sent' => (int) ($leadCounts['qualified'] ?? 0),
                'Won' => $convertedLeads,
                'Dead' => (int) ($leadCounts['lost'] ?? 0),
            ];

            $leadGrowthRow = Lead::query()
                ->applyDataScope($user, 'leads')
                ->selectRaw(
                    'SUM(CASE WHEN created_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as cur_leads, ' .
                    'SUM(CASE WHEN created_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as prev_leads, ' .
                    'SUM(CASE WHEN status IN (\'converted\', \'won\') AND updated_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as cur_conv, ' .
                    'SUM(CASE WHEN status IN (\'converted\', \'won\') AND updated_at BETWEEN ? AND ? THEN 1 ELSE 0 END) as prev_conv',
                    [
                        $currentMonthStart.' 00:00:00', $currentMonthEnd.' 23:59:59',
                        $prevMonthStart.' 00:00:00', $prevMonthEnd.' 23:59:59',
                        $currentMonthStart.' 00:00:00', $currentMonthEnd.' 23:59:59',
                        $prevMonthStart.' 00:00:00', $prevMonthEnd.' 23:59:59',
                    ]
                )
                ->first();

            $currentMonthLeads = (int) ($leadGrowthRow->cur_leads ?? 0);
            $prevMonthLeads = (int) ($leadGrowthRow->prev_leads ?? 0);
            $currentMonthConverted = (int) ($leadGrowthRow->cur_conv ?? 0);
            $prevMonthConverted = (int) ($leadGrowthRow->prev_conv ?? 0);

            $recentActivities = LeadActivity::has('lead')
                ->with(['lead:id,name,email,company', 'user:id,name'])
                ->whereHas('lead', fn ($q) => $q->applyDataScope($user, 'leads'))
                ->when(! $user->isAdmin() && ! $user->isManager(), fn ($q) => $q->where('user_id', $user->id))
                ->latest()
                ->take(8)
                ->get();
        }

        // ---- Customers (1 grouped query) ----
        $totalCustomers = 0;
        $activeCustomers = 0;
        $inactiveCustomers = 0;
        $customerOwnerIds = null;

        if ($canCustomers) {
            if (DataScope::scopeFor($user, 'customers') !== DataScope::ALL) {
                $customerOwnerIds = DataScope::scopeFor($user, 'customers') === DataScope::TEAM
                    ? DataScope::teamIds($user)
                    : [$user->id];
            }
            $custCounts = Customer::query()
                ->applyDataScope($user, 'customers')
                ->select('status', DB::raw('COUNT(*) as total'))
                ->groupBy('status')
                ->pluck('total', 'status');
            $activeCustomers = (int) ($custCounts['active'] ?? 0);
            $inactiveCustomers = (int) ($custCounts['inactive'] ?? 0);
            $totalCustomers = (int) $custCounts->sum();
        }

        // ---- Invoices & Revenue (only if $canInvoices) ----
        $paidInvoices = 0.0;
        $overdueInvoices = 0.0;
        $totalInvoiceAmount = 0.0;
        $pendingInvoices = 0.0;
        $unpaidInvoices = 0.0;
        $averageInvoiceValue = 0.0;
        $invoicesByStatus = [];
        $currentMonthRevenue = 0.0;
        $prevMonthRevenue = 0.0;
        $revenueByMonth = collect();
        $topPayingCustomers = collect();

        if ($canInvoices) {
            $invoiceOwnerIds = null;
            if (DataScope::scopeFor($user, 'invoices') !== DataScope::ALL) {
                $invoiceOwnerIds = DataScope::scopeFor($user, 'invoices') === DataScope::TEAM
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
                ->whereDate('invoices.due_date', '<', $todayDate)
                ->whereNotIn('invoices.status', ['paid', 'cancelled'])
                ->when($invoiceOwnerIds !== null, fn ($q) => $q->whereIn('invoices.created_by', $invoiceOwnerIds))
                ->selectRaw('COALESCE(SUM('.\App\Support\MonthExpression::greatest(
                    'invoices.total_amount - COALESCE(p.paid_amount, 0)',
                    '0'
                ).'), 0) as overdue_due_total')
                ->value('overdue_due_total');

            $invAgg = Invoice::query()
                ->applyDataScope($user, 'invoices')
                ->selectRaw(
                    'SUM(CASE WHEN status != \'cancelled\' THEN total_amount ELSE 0 END) as total_amt, ' .
                    'SUM(CASE WHEN status IN (\'sent\', \'partial\') THEN total_amount ELSE 0 END) as pending_amt, ' .
                    'SUM(CASE WHEN status != \'cancelled\' THEN 1 ELSE 0 END) as non_cancelled_cnt, ' .
                    'SUM(CASE WHEN status = \'draft\' THEN 1 ELSE 0 END) as draft_cnt, ' .
                    'SUM(CASE WHEN status = \'sent\' THEN 1 ELSE 0 END) as sent_cnt, ' .
                    'SUM(CASE WHEN status = \'partial\' THEN 1 ELSE 0 END) as partial_cnt, ' .
                    'SUM(CASE WHEN status = \'paid\' THEN 1 ELSE 0 END) as paid_cnt, ' .
                    'SUM(CASE WHEN status IN (\'sent\', \'partial\') AND due_date < ? THEN 1 ELSE 0 END) as overdue_cnt',
                    [$todayDate]
                )
                ->first();

            $totalInvoiceAmount = (float) ($invAgg->total_amt ?? 0);
            $pendingInvoices = (float) ($invAgg->pending_amt ?? 0);
            $unpaidInvoices = max(0, $totalInvoiceAmount - $paidInvoices);
            $invoiceCountNonCancelled = (int) ($invAgg->non_cancelled_cnt ?? 0);
            $averageInvoiceValue = $invoiceCountNonCancelled > 0
                ? round($totalInvoiceAmount / $invoiceCountNonCancelled, 2)
                : 0;

            $invoicesByStatus = [
                'Draft' => (int) ($invAgg->draft_cnt ?? 0),
                'Sent' => (int) ($invAgg->sent_cnt ?? 0),
                'Partial' => (int) ($invAgg->partial_cnt ?? 0),
                'Paid' => (int) ($invAgg->paid_cnt ?? 0),
                'Overdue' => (int) ($invAgg->overdue_cnt ?? 0),
            ];

            $revGrowth = DB::table('invoice_payments')
                ->join('invoices', 'invoices.id', '=', 'invoice_payments.invoice_id')
                ->whereNotIn('invoices.status', ['cancelled'])
                ->when($invoiceOwnerIds !== null, fn ($q) => $q->whereIn('invoices.created_by', $invoiceOwnerIds))
                ->selectRaw(
                    'SUM(CASE WHEN invoice_payments.payment_date BETWEEN ? AND ? THEN invoice_payments.amount ELSE 0 END) as cur_rev, ' .
                    'SUM(CASE WHEN invoice_payments.payment_date BETWEEN ? AND ? THEN invoice_payments.amount ELSE 0 END) as prev_rev',
                    [$currentMonthStart, $currentMonthEnd, $prevMonthStart, $prevMonthEnd]
                )
                ->first();
            $currentMonthRevenue = (float) ($revGrowth->cur_rev ?? 0);
            $prevMonthRevenue = (float) ($revGrowth->prev_rev ?? 0);

            $revenueByMonth = DB::table('invoice_payments')
                ->join('invoices', 'invoices.id', '=', 'invoice_payments.invoice_id')
                ->whereNotIn('invoices.status', ['cancelled'])
                ->when($invoiceOwnerIds !== null, fn ($q) => $q->whereIn('invoices.created_by', $invoiceOwnerIds))
                ->select(DB::raw(\App\Support\MonthExpression::for('invoice_payments.payment_date').' as month'), DB::raw('SUM(invoice_payments.amount) as total'))
                ->where('invoice_payments.payment_date', '>=', now()->subMonths(5)->startOfMonth()->toDateString())
                ->groupBy('month')
                ->pluck('total', 'month');

            if ($canCustomers) {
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
            }
        }

        // ---- Expenses (only if $canExpenses) ----
        $currentMonthExpenses = 0.0;
        $prevMonthExpenses = 0.0;
        $expenseByMonth = collect();

        if ($canExpenses) {
            $expGrowth = Expense::applyDataScope($user, 'expenses')
                ->where('status', 'approved')
                ->selectRaw(
                    'SUM(CASE WHEN expense_date BETWEEN ? AND ? THEN amount ELSE 0 END) as cur_exp, ' .
                    'SUM(CASE WHEN expense_date BETWEEN ? AND ? THEN amount ELSE 0 END) as prev_exp',
                    [$currentMonthStart, $currentMonthEnd, $prevMonthStart, $prevMonthEnd]
                )
                ->first();
            $currentMonthExpenses = (float) ($expGrowth->cur_exp ?? 0);
            $prevMonthExpenses = (float) ($expGrowth->prev_exp ?? 0);

            $expenseByMonth = Expense::query()
                ->applyDataScope($user, 'expenses')
                ->select(DB::raw(\App\Support\MonthExpression::for('expense_date').' as month'), DB::raw('SUM(amount) as total'))
                ->where('status', 'approved')
                ->where('expense_date', '>=', now()->subMonths(5)->startOfMonth()->toDateString())
                ->groupBy('month')
                ->pluck('total', 'month');
        }

        $currentMonthProfit = $currentMonthRevenue - $currentMonthExpenses;
        $prevMonthProfit = $prevMonthRevenue - $prevMonthExpenses;

        $growth = [
            'leads' => $canLeads ? $this->percentChange($currentMonthLeads, $prevMonthLeads) : null,
            'revenue' => $canInvoices ? $this->percentChange($currentMonthRevenue, $prevMonthRevenue) : null,
            'expenses' => $canExpenses ? $this->percentChange($currentMonthExpenses, $prevMonthExpenses) : null,
            'profit' => ($canInvoices && $canExpenses) ? $this->percentChange($currentMonthProfit, $prevMonthProfit) : null,
            'conversion' => $canLeads ? $this->percentChange(
                $currentMonthLeads > 0 ? ($currentMonthConverted / $currentMonthLeads) * 100 : 0,
                $prevMonthLeads > 0 ? ($prevMonthConverted / $prevMonthLeads) * 100 : 0
            ) : null,
            'paid' => $canInvoices ? $this->percentChange($currentMonthRevenue, $prevMonthRevenue) : null,
            'overdue' => null,
        ];

        $months = collect(range(5, 0))->map(fn ($i) => now()->subMonths($i)->format('Y-m'));
        $monthlyPnL = ($canInvoices || $canExpenses)
            ? $months->map(function ($month) use ($revenueByMonth, $expenseByMonth) {
                $rev = (float) ($revenueByMonth[$month] ?? 0);
                $exp = (float) ($expenseByMonth[$month] ?? 0);

                return ['month' => $month, 'revenue' => $rev, 'expenses' => $exp, 'profit' => $rev - $exp];
            })->values()
            : collect();

        $upcomingFollowups = $canFollowups
            ? LeadFollowup::has('lead')
                ->where('status', 'pending')
                ->where('followup_date', '>=', now())
                ->with(['lead:id,name,email,company', 'user:id,name'])
                ->whereHas('lead', fn ($q) => $q->applyDataScope($user, 'leads'))
                ->orderBy('followup_date')
                ->take(10)
                ->get()
            : collect();

        $taskSummary = null;
        if ($canTasks) {
            $taskAgg = \App\Models\Task::query()
                ->where('assigned_to', $user->id)
                ->selectRaw(
                    'SUM(CASE WHEN status IN (\'pending\', \'in_progress\') THEN 1 ELSE 0 END) as active_cnt, ' .
                    'SUM(CASE WHEN status = \'completed\' THEN 1 ELSE 0 END) as completed_cnt, ' .
                    'SUM(CASE WHEN status IN (\'pending\', \'in_progress\') AND due_date IS NOT NULL AND DATE(due_date) < ? THEN 1 ELSE 0 END) as overdue_cnt, ' .
                    'COUNT(*) as total_cnt',
                    [$todayDate]
                )
                ->first();

            $taskSummary = [
                'active' => (int) ($taskAgg->active_cnt ?? 0),
                'completed' => (int) ($taskAgg->completed_cnt ?? 0),
                'overdue' => (int) ($taskAgg->overdue_cnt ?? 0),
                'total' => (int) ($taskAgg->total_cnt ?? 0),
            ];
        }

        $hrStats = null;
        if ($canHrStats) {
            $teamIds = $this->teamScopeUserIds($user);
            $hrStats = [
                'total_employees' => $teamIds !== null
                    ? count($teamIds)
                    : User::active()->whereDoesntHave('roles', fn ($q) => $q->where('name', Rbac::ADMIN_ROLE))->count(),
                'present_today' => \App\Models\Attendance::whereDate('date', $todayDate)
                    ->when($teamIds !== null, fn ($q) => $q->whereIn('user_id', $teamIds))
                    ->whereIn('status', ['present', 'late', 'half_day'])->count(),
                'late_today' => \App\Models\Attendance::whereDate('date', $todayDate)
                    ->when($teamIds !== null, fn ($q) => $q->whereIn('user_id', $teamIds))
                    ->where('status', 'late')->count(),
                'on_leave_today' => max(
                    \App\Models\LeaveRequest::where('status', 'approved')
                        ->when($teamIds !== null, fn ($q) => $q->whereIn('user_id', $teamIds))
                        ->whereDate('start_date', '<=', $todayDate)->whereDate('end_date', '>=', $todayDate)->count(),
                    \App\Models\Attendance::whereDate('date', $todayDate)
                        ->when($teamIds !== null, fn ($q) => $q->whereIn('user_id', $teamIds))
                        ->where('status', 'on_leave')->count()
                ),
                'pending_leaves' => \App\Models\LeaveRequest::where('status', 'pending')
                    ->when($teamIds !== null, fn ($q) => $q->whereIn('user_id', $teamIds))
                    ->count(),
            ];
        }

        $adminCommandCenter = $user->isAdmin() ? $this->buildAdminCommandCenter($todayDate) : null;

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
            ['key' => 'new', 'label' => 'New', 'statuses' => ['new'], 'color' => '#3b82f6'],
            ['key' => 'contacted', 'label' => 'Called', 'statuses' => ['contacted'], 'color' => '#06b6d4'],
            ['key' => 'follow_up', 'label' => 'Called not picked', 'statuses' => ['follow_up'], 'color' => '#f59e0b'],
            ['key' => 'interested', 'label' => 'Zoom meet done', 'statuses' => ['interested'], 'color' => '#8b5cf6'],
            ['key' => 'qualified', 'label' => 'Quotation proposal sent', 'statuses' => ['qualified'], 'color' => '#d946ef'],
            ['key' => 'converted', 'label' => 'Won', 'statuses' => ['converted', 'won'], 'color' => '#10b981'],
            ['key' => 'lost', 'label' => 'Dead', 'statuses' => ['lost'], 'color' => '#f43f5e'],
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

    public function breakdown(Request $request)
    {
        $user = $request->user();
        $metric = $request->string('metric')->trim()->value();
        $monthStart = now()->startOfMonth()->toDateString();
        $monthEnd = now()->endOfMonth()->toDateString();

        $invoiceOwnerIds = null;
        if (DataScope::scopeFor($user, 'invoices') !== DataScope::ALL) {
            $invoiceOwnerIds = DataScope::scopeFor($user, 'invoices') === DataScope::TEAM
                ? DataScope::teamIds($user)
                : [$user->id];
        }

        if ($metric === 'revenue' || $metric === 'collected') {
            abort_unless($user->can('invoices.view'), 403);

            $query = DB::table('invoice_payments')
                ->join('invoices', 'invoices.id', '=', 'invoice_payments.invoice_id')
                ->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
                ->whereNotIn('invoices.status', ['cancelled'])
                ->when($invoiceOwnerIds !== null, fn ($q) => $q->whereIn('invoices.created_by', $invoiceOwnerIds))
                ->orderByDesc('invoice_payments.payment_date')
                ->orderByDesc('invoice_payments.id');

            if ($metric === 'revenue') {
                $query->whereBetween('invoice_payments.payment_date', [$monthStart, $monthEnd]);
            }

            $rows = $query->limit(50)->get([
                'invoice_payments.id',
                'invoice_payments.amount',
                'invoice_payments.payment_date',
                'invoices.id as invoice_id',
                'invoices.invoice_number',
                'customers.name as customer_name',
            ])->map(fn ($r) => [
                'id' => $r->id,
                'primary' => $r->invoice_number ?: "Invoice #{$r->invoice_id}",
                'secondary' => $r->customer_name ?: '—',
                'meta' => $r->payment_date,
                'amount' => (float) $r->amount,
                'to' => "/invoices/{$r->invoice_id}",
            ])->values();

            return $this->sendResponse([
                'title' => $metric === 'revenue' ? 'Revenue this month' : 'Payments collected',
                'rows' => $rows,
                'full_link' => '/invoices',
            ]);
        }

        if ($metric === 'mrr') {
            abort_unless(Navigation::can($user, 'customers.view'), 403);

            $rows = Customer::query()
                ->applyDataScope($user, 'customers')
                ->where('status', 'active')
                ->where('monthly_mrr', '>', 0)
                ->orderByDesc('monthly_mrr')
                ->limit(50)
                ->get(['id', 'name', 'company', 'monthly_mrr'])
                ->map(fn (Customer $c) => [
                    'id' => $c->id,
                    'primary' => $c->name,
                    'secondary' => $c->company ?: 'Active client',
                    'meta' => 'Monthly MRR',
                    'amount' => (float) $c->monthly_mrr,
                    'to' => "/customers/{$c->id}",
                ])->values();

            return $this->sendResponse([
                'title' => 'Monthly Recurring Revenue (MRR)',
                'rows' => $rows,
                'full_link' => '/customers',
            ]);
        }

        if ($metric === 'work_booked_month') {
            abort_unless($user->isAdmin(), 403);

            $rows = Project::query()
                ->with('customer:id,name')
                ->where('status', '!=', 'archived')
                ->whereBetween(DB::raw('COALESCE(start_date, DATE(created_at))'), [$monthStart, $monthEnd])
                ->orderByDesc('deal_value')
                ->limit(50)
                ->get(['id', 'title', 'customer_id', 'client_name', 'deal_value', 'start_date', 'created_at'])
                ->map(fn (Project $p) => [
                    'id' => $p->id,
                    'primary' => $p->title,
                    'secondary' => $p->customer?->name ?? $p->client_name ?? '—',
                    'meta' => optional($p->start_date ?? $p->created_at)->toDateString(),
                    'amount' => (float) ($p->deal_value ?? 0),
                    'to' => "/projects/{$p->id}",
                ])->values();

            return $this->sendResponse([
                'title' => 'Work booked · this month',
                'rows' => $rows,
                'full_link' => '/projects',
            ]);
        }

        if ($metric === 'payment_booked_month') {
            abort_unless($user->isAdmin(), 403);

            $rows = DB::table('project_payments')
                ->join('projects', 'projects.id', '=', 'project_payments.project_id')
                ->leftJoin('customers', 'customers.id', '=', 'projects.customer_id')
                ->where('projects.status', '!=', 'archived')
                ->whereBetween('project_payments.payment_date', [$monthStart, $monthEnd])
                ->orderByDesc('project_payments.payment_date')
                ->orderByDesc('project_payments.id')
                ->limit(50)
                ->get([
                    'project_payments.id',
                    'project_payments.amount',
                    'project_payments.payment_date',
                    'projects.id as project_id',
                    'projects.title as project_title',
                    'customers.name as customer_name',
                ])->map(fn ($r) => [
                    'id' => $r->id,
                    'primary' => $r->project_title,
                    'secondary' => $r->customer_name ?: '—',
                    'meta' => $r->payment_date,
                    'amount' => (float) $r->amount,
                    'to' => "/projects/{$r->project_id}",
                ])->values();

            return $this->sendResponse([
                'title' => 'Payment booked · this month',
                'rows' => $rows,
                'full_link' => '/projects',
            ]);
        }

        if ($metric === 'pending_to_collect') {
            abort_unless($user->isAdmin(), 403);

            $rows = Project::query()
                ->with(['customer:id,name', 'payments'])
                ->where('status', '!=', 'archived')
                ->get(['id', 'title', 'customer_id', 'client_name', 'deal_value'])
                ->map(fn (Project $p) => [
                    'id' => $p->id,
                    'primary' => $p->title,
                    'secondary' => $p->customer?->name ?? $p->client_name ?? '—',
                    'meta' => 'Pending balance',
                    'amount' => $p->paymentPending(),
                    'to' => "/projects/{$p->id}",
                ])
                ->filter(fn ($row) => $row['amount'] > 0)
                ->sortByDesc('amount')
                ->take(50)
                ->values();

            return $this->sendResponse([
                'title' => 'Pending to collect',
                'rows' => $rows,
                'full_link' => '/projects',
            ]);
        }

        if ($metric === 'present_today') {
            abort_unless($user->isAdmin() || ($user->can('attendance.view') && $user->can('leaves.view')), 403);
            $teamIds = $this->teamScopeUserIds($user);

            $rows = \App\Models\Attendance::query()
                ->with('user:id,name,department')
                ->whereDate('date', now()->toDateString())
                ->when($teamIds !== null, fn ($q) => $q->whereIn('user_id', $teamIds))
                ->whereIn('status', ['present', 'late', 'half_day'])
                ->orderBy('check_in')
                ->limit(50)
                ->get()
                ->map(fn ($a) => [
                    'id' => $a->id,
                    'primary' => $a->user?->name ?? 'Employee',
                    'secondary' => $a->user?->department ?: 'Team',
                    'meta' => ucfirst(str_replace('_', ' ', (string) $a->status)) . ($a->check_in ? ' · In ' . Carbon::parse($a->check_in)->format('h:i A') : ''),
                    'to' => '/admin/attendance',
                ])->values();

            return $this->sendResponse([
                'title' => 'Present today',
                'rows' => $rows,
                'full_link' => '/admin/attendance',
            ]);
        }

        if ($metric === 'pending_leaves') {
            abort_unless($user->isAdmin() || $user->can('leaves.view'), 403);
            $teamIds = $this->teamScopeUserIds($user);

            $rows = \App\Models\LeaveRequest::query()
                ->with(['user:id,name,department', 'leaveType:id,name'])
                ->where('status', 'pending')
                ->when($teamIds !== null, fn ($q) => $q->whereIn('user_id', $teamIds))
                ->latest('created_at')
                ->limit(50)
                ->get()
                ->map(fn ($l) => [
                    'id' => $l->id,
                    'primary' => $l->user?->name ?? 'Employee',
                    'secondary' => $l->leaveType?->name ?? 'Leave',
                    'meta' => "{$l->start_date?->toDateString()} ({$l->total_days}d)",
                    'to' => '/admin/leaves',
                ])->values();

            return $this->sendResponse([
                'title' => 'Pending leaves',
                'rows' => $rows,
                'full_link' => '/admin/leaves',
            ]);
        }

        if ($metric === 'outstanding' || $metric === 'overdue' || $metric === 'avg_invoice') {
            abort_unless($user->can('invoices.view'), 403);

            $paidSub = DB::table('invoice_payments')
                ->select('invoice_id', DB::raw('SUM(amount) as paid_amount'))
                ->groupBy('invoice_id');

            $query = DB::table('invoices')
                ->leftJoinSub($paidSub, 'p', fn ($join) => $join->on('p.invoice_id', '=', 'invoices.id'))
                ->leftJoin('customers', 'customers.id', '=', 'invoices.customer_id')
                ->whereNotIn('invoices.status', ['cancelled'])
                ->when($invoiceOwnerIds !== null, fn ($q) => $q->whereIn('invoices.created_by', $invoiceOwnerIds));

            if ($metric === 'outstanding' || $metric === 'overdue') {
                $query->whereNotIn('invoices.status', ['paid'])
                    ->whereRaw('invoices.total_amount - COALESCE(p.paid_amount, 0) > 0');
                if ($metric === 'overdue') {
                    $query->whereDate('invoices.due_date', '<', now()->toDateString());
                }
            }

            $rows = $query->orderByDesc('invoices.invoice_date')
                ->orderByDesc('invoices.id')
                ->limit(50)
                ->get([
                    'invoices.id',
                    'invoices.invoice_number',
                    'invoices.status',
                    'invoices.total_amount',
                    'invoices.due_date',
                    'customers.name as customer_name',
                    DB::raw('COALESCE(p.paid_amount, 0) as paid_amount'),
                ])->map(fn ($r) => [
                    'id' => $r->id,
                    'primary' => $r->invoice_number ?: "Invoice #{$r->id}",
                    'secondary' => $r->customer_name ?: '—',
                    'meta' => ucfirst((string) $r->status) . ($r->due_date ? " · Due {$r->due_date}" : ''),
                    'amount' => ($metric === 'outstanding' || $metric === 'overdue')
                        ? max(0.0, (float) $r->total_amount - (float) $r->paid_amount)
                        : (float) $r->total_amount,
                    'to' => "/invoices/{$r->id}",
                ])->values();

            return $this->sendResponse([
                'title' => $metric === 'overdue' ? 'Overdue invoices' : ($metric === 'outstanding' ? 'Outstanding invoices' : 'Invoices'),
                'rows' => $rows,
                'full_link' => '/invoices',
            ]);
        }

        if ($metric === 'leads') {
            abort_unless(Navigation::can($user, 'leads.view'), 403);

            $rows = Lead::query()
                ->applyDataScope($user, 'leads')
                ->with('assignee:id,name')
                ->latest('id')
                ->limit(50)
                ->get(['id', 'name', 'company', 'phone', 'status', 'assigned_to'])
                ->map(fn (Lead $l) => [
                    'id' => $l->id,
                    'primary' => $l->name ?: 'Lead',
                    'secondary' => $l->company ?: ($l->phone ?: '—'),
                    'meta' => ucwords(str_replace('_', ' ', (string) $l->status)) . ($l->assignee ? " · {$l->assignee->name}" : ''),
                    'to' => "/leads/{$l->id}",
                ])->values();

            return $this->sendResponse([
                'title' => 'Leads',
                'rows' => $rows,
                'full_link' => '/leads',
            ]);
        }

        if ($metric === 'customers') {
            abort_unless(Navigation::can($user, 'customers.view'), 403);

            $rows = Customer::query()
                ->applyDataScope($user, 'customers')
                ->latest('id')
                ->limit(50)
                ->get(['id', 'name', 'company', 'email', 'status'])
                ->map(fn (Customer $c) => [
                    'id' => $c->id,
                    'primary' => $c->name,
                    'secondary' => $c->company ?: ($c->email ?: '—'),
                    'meta' => ucfirst((string) $c->status),
                    'to' => "/customers/{$c->id}",
                ])->values();

            return $this->sendResponse([
                'title' => 'Customers',
                'rows' => $rows,
                'full_link' => '/customers',
            ]);
        }

        if ($metric === 'expenses' || $metric === 'profit') {
            abort_unless($user->can('expenses.view'), 403);

            $rows = Expense::query()
                ->applyDataScope($user, 'expenses')
                ->with(['category:id,name', 'user:id,name'])
                ->where('status', 'approved')
                ->whereBetween('expense_date', [$monthStart, $monthEnd])
                ->latest('expense_date')
                ->limit(50)
                ->get()
                ->map(fn (Expense $e) => [
                    'id' => $e->id,
                    'primary' => $e->description ?: ($e->category?->name ?? 'Expense'),
                    'secondary' => $e->user?->name ?? '—',
                    'meta' => $e->expense_date?->toDateString() ?? '',
                    'amount' => (float) $e->amount,
                    'to' => "/expenses/{$e->id}",
                ])->values();

            return $this->sendResponse([
                'title' => $metric === 'profit' ? 'This month expenses (Profit = Revenue − Expenses)' : 'Expenses this month',
                'rows' => $rows,
                'full_link' => $metric === 'profit' ? '/finance' : '/expenses',
            ]);
        }

        return $this->sendResponse(['title' => 'Details', 'rows' => [], 'full_link' => null]);
    }

    /**
     * Scope HR/team dashboard counters to the signed-in manager/department head's
     * supervised team (returns null for Admin/HR to view company-wide figures).
     *
     * @return list<int>|null
     */
    private function teamScopeUserIds(User $user): ?array
    {
        if ($user->isAdmin() || $user->isHr()) {
            return null;
        }

        return User::active()
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', Rbac::ADMIN_ROLE))
            ->where(function ($q) use ($user) {
                $q->where('manager_id', $user->id);
                if ($user->department) {
                    $q->orWhere('department', $user->department);
                }
            })
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}