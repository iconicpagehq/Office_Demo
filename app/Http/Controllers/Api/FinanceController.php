<?php

namespace App\Http\Controllers\Api;

use App\Models\Customer;
use App\Models\Expense;
use App\Models\FinanceMonthlyEntry;
use App\Models\Invoice;
use App\Models\Payroll;
use App\Models\Project;
use App\Models\ProjectPayment;
use Carbon\Carbon;
use Illuminate\Http\Request;

class FinanceController extends BaseApiController
{
    /**
     * Company Project Finance + All-Over Company Ledger payload.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        abort_unless(
            $user->isAdmin() || $user->can('invoices.view') || $user->can('expenses.view'),
            403,
            'You do not have permission to view Finance.'
        );

        $period = (string) $request->query('period', 'all_time');
        $allowedPeriods = ['all_time', 'this_month', 'today', 'last_30_days', 'this_quarter', 'this_year'];
        if (! in_array($period, $allowedPeriods, true)) {
            $period = 'all_time';
        }

        $now = Carbon::now();
        [$rangeStart, $rangeEnd, $periodLabel] = $this->resolvePeriodRange($period, $now);
        $currentMonthKey = $now->format('Y-m');

        // 1. Saved manual monthly entries (MRR & manual extra work booked)
        $monthlyEntries = FinanceMonthlyEntry::query()
            ->with('editor:id,name')
            ->orderByDesc('month')
            ->get();
        $entriesByMonth = $monthlyEntries->keyBy('month');

        $customerMrrSum = round((float) Customer::query()
            ->where('status', 'active')
            ->sum('monthly_mrr'), 2);

        $currentManualEntry = $entriesByMonth->get($currentMonthKey);
        $latestManualMrrEntry = $monthlyEntries->first(fn (FinanceMonthlyEntry $e) => $e->mrr !== null);

        if ($currentManualEntry && $currentManualEntry->mrr !== null) {
            $currentMrr = round((float) $currentManualEntry->mrr, 2);
            $mrrIsManual = true;
        } elseif ($latestManualMrrEntry) {
            $currentMrr = round((float) $latestManualMrrEntry->mrr, 2);
            $mrrIsManual = true;
        } else {
            $currentMrr = $customerMrrSum;
            $mrrIsManual = false;
        }

        // 2. Build rolling 12-month buckets ending in current month
        $monthKeys = [];
        $projectBuckets = [];
        $cashflowBuckets = [];
        for ($i = 11; $i >= 0; $i--) {
            $dt = $now->copy()->startOfMonth()->subMonthsNoOverflow($i);
            $key = $dt->format('Y-m');
            $monthKeys[] = $key;
            $label = ($i === 11 || $dt->month === 1) ? $dt->format('M y') : $dt->format('M');

            $projectBuckets[$key] = [
                'key' => $key,
                'label' => $label,
                'full_label' => $dt->format('M Y'),
                'work_booked' => 0.0,
                'payment_booked' => 0.0,
                'mrr' => 0.0,
            ];

            $cashflowBuckets[$key] = [
                'key' => $key,
                'label' => $label,
                'full_label' => $dt->format('M Y'),
                'inflow' => 0.0,
                'expenses' => 0.0,
                'payroll' => 0.0,
                'outflow' => 0.0,
                'net' => 0.0,
            ];
        }

        // Populate MRR & manual work booked per month
        $runningMrr = null;
        $manualWorkAllTime = 0.0;
        $manualWorkPeriod = 0.0;

        foreach ($monthlyEntries as $entry) {
            $manualAmt = round((float) ($entry->manual_work_booked ?? 0), 2);
            if ($manualAmt > 0) {
                $manualWorkAllTime += $manualAmt;
                try {
                    $entryDate = Carbon::createFromFormat('Y-m', $entry->month)->startOfMonth();
                    if ($this->inRange($entryDate, $rangeStart, $rangeEnd)) {
                        $manualWorkPeriod += $manualAmt;
                    }
                } catch (\Throwable) {
                }
                if (isset($projectBuckets[$entry->month])) {
                    $projectBuckets[$entry->month]['work_booked'] += $manualAmt;
                }
            }
        }

        foreach ($monthKeys as $idx => $mKey) {
            $entry = $entriesByMonth->get($mKey);
            if ($entry && $entry->mrr !== null) {
                $runningMrr = round((float) $entry->mrr, 2);
            }
            if ($runningMrr !== null) {
                $projectBuckets[$mKey]['mrr'] = $runningMrr;
            } elseif ($idx === count($monthKeys) - 1 && $customerMrrSum > 0) {
                $projectBuckets[$mKey]['mrr'] = $customerMrrSum;
            }
        }

        // 3. Projects + Project Payments
        $projects = Project::query()
            ->where('status', '!=', 'archived')
            ->with([
                'customer:id,name,company',
                'payments:id,project_id,amount,payment_date,payment_method,label,created_at',
            ])
            ->get();

        $projectsWithDealIds = [];
        $workBookedPeriod = $manualWorkPeriod;
        $paymentBookedPeriod = 0.0;
        $totalWorkAllTime = $manualWorkAllTime;
        $totalPaymentAllTime = 0.0;

        /** @var array<string, array<string, mixed>> $clientMap */
        $clientMap = [];
        /** @var list<array<string, mixed>> $ledger */
        $ledger = [];

        foreach ($projects as $project) {
            $deal = round((float) ($project->deal_value ?? 0), 2);
            $hasProjectPayments = $project->payments->isNotEmpty();

            if ($deal > 0 || $hasProjectPayments) {
                $projectsWithDealIds[$project->id] = true;
            } else {
                continue;
            }

            $totalWorkAllTime += $deal;
            $workDate = $project->start_date ?? $project->created_at;
            if ($workDate) {
                if ($this->inRange($workDate, $rangeStart, $rangeEnd)) {
                    $workBookedPeriod += $deal;
                }
                $wKey = $workDate->format('Y-m');
                if (isset($projectBuckets[$wKey])) {
                    $projectBuckets[$wKey]['work_booked'] += $deal;
                }
            }

            $projPaid = 0.0;
            $clientDisplayName = $project->customer?->company
                ?: $project->customer?->name
                ?: ($project->client_name ?: 'Unassigned Client');

            foreach ($project->payments as $payment) {
                $amt = round((float) ($payment->amount ?? 0), 2);
                $projPaid += $amt;
                $totalPaymentAllTime += $amt;
                $pDate = $payment->payment_date ?? $payment->created_at;

                if ($pDate) {
                    if ($this->inRange($pDate, $rangeStart, $rangeEnd)) {
                        $paymentBookedPeriod += $amt;
                        $ledger[] = [
                            'id' => 'pp-'.$payment->id,
                            'type' => 'in',
                            'date' => $pDate->toDateString(),
                            'date_label' => $pDate->format('d M Y'),
                            'title' => $payment->label ?: ('Project payment · '.$project->title),
                            'counterparty' => $clientDisplayName,
                            'category' => 'Project Payment',
                            'method' => $payment->payment_method ?: 'Bank / UPI',
                            'amount' => $amt,
                            'href' => '/projects/'.$project->id,
                        ];
                    }
                    $pKey = $pDate->format('Y-m');
                    if (isset($projectBuckets[$pKey])) {
                        $projectBuckets[$pKey]['payment_booked'] += $amt;
                    }
                    if (isset($cashflowBuckets[$pKey])) {
                        $cashflowBuckets[$pKey]['inflow'] += $amt;
                    }
                }
            }

            // Accumulate client receivables
            $cKey = $project->customer_id
                ? 'c-'.$project->customer_id
                : 'n-'.strtolower(trim($clientDisplayName));
            if (! isset($clientMap[$cKey])) {
                $clientMap[$cKey] = [
                    'customer_id' => $project->customer_id,
                    'name' => $clientDisplayName,
                    'contact_name' => $project->customer?->name,
                    'total_work' => 0.0,
                    'booked' => 0.0,
                    'projects_count' => 0,
                    'invoices_count' => 0,
                    'href' => $project->customer_id ? '/customers/'.$project->customer_id : '/projects/'.$project->id,
                ];
            }
            $clientMap[$cKey]['total_work'] += $deal;
            $clientMap[$cKey]['booked'] += $projPaid;
            $clientMap[$cKey]['projects_count']++;
        }

        // 3b. Direct Customer / Retainer Payments (no linked project)
        $directPayments = ProjectPayment::query()
            ->whereNull('project_id')
            ->whereNotNull('customer_id')
            ->with('customer:id,name,company')
            ->get();

        foreach ($directPayments as $payment) {
            $amt = round((float) ($payment->amount ?? 0), 2);
            $totalPaymentAllTime += $amt;
            $pDate = $payment->payment_date ?? $payment->created_at;
            $clientDisplayName = $payment->customer?->company
                ?: $payment->customer?->name
                ?: 'Client #'.$payment->customer_id;

            if ($pDate) {
                if ($this->inRange($pDate, $rangeStart, $rangeEnd)) {
                    $paymentBookedPeriod += $amt;
                    $ledger[] = [
                        'id' => 'cp-'.$payment->id,
                        'type' => 'in',
                        'date' => $pDate->toDateString(),
                        'date_label' => $pDate->format('d M Y'),
                        'title' => $payment->label ?: ('Customer payment · '.ucfirst(str_replace('_', ' ', (string) $payment->payment_type))),
                        'counterparty' => $clientDisplayName,
                        'category' => 'Client Payment',
                        'method' => $payment->payment_method ?: 'Bank / UPI',
                        'amount' => $amt,
                        'href' => '/customers/'.$payment->customer_id,
                    ];
                }
                $pKey = $pDate->format('Y-m');
                if (isset($projectBuckets[$pKey])) {
                    $projectBuckets[$pKey]['payment_booked'] += $amt;
                }
                if (isset($cashflowBuckets[$pKey])) {
                    $cashflowBuckets[$pKey]['inflow'] += $amt;
                }
            }

            $cKey = 'c-'.$payment->customer_id;
            if (! isset($clientMap[$cKey])) {
                $clientMap[$cKey] = [
                    'customer_id' => $payment->customer_id,
                    'name' => $clientDisplayName,
                    'contact_name' => $payment->customer?->name,
                    'total_work' => 0.0,
                    'booked' => 0.0,
                    'projects_count' => 0,
                    'invoices_count' => 0,
                    'href' => '/customers/'.$payment->customer_id,
                ];
            }
            $clientMap[$cKey]['booked'] += $amt;
        }

        // 4. Invoices + Invoice Payments (exclude invoices whose project already tracks deal_value/project_payments)
        $invoices = Invoice::query()
            ->whereNotIn('status', ['cancelled', 'draft'])
            ->with([
                'customer:id,name,company',
                'payments:id,invoice_id,amount,payment_date,payment_method,reference_number,created_at',
            ])
            ->get();

        foreach ($invoices as $invoice) {
            if ($invoice->project_id && isset($projectsWithDealIds[$invoice->project_id])) {
                continue;
            }

            $invTotal = round((float) ($invoice->total_amount ?? 0), 2);
            $totalWorkAllTime += $invTotal;
            $invDate = $invoice->invoice_date ?? $invoice->created_at;

            if ($invDate) {
                if ($this->inRange($invDate, $rangeStart, $rangeEnd)) {
                    $workBookedPeriod += $invTotal;
                }
                $iKey = $invDate->format('Y-m');
                if (isset($projectBuckets[$iKey])) {
                    $projectBuckets[$iKey]['work_booked'] += $invTotal;
                }
            }

            $invPaid = 0.0;
            $clientDisplayName = $invoice->customer?->company
                ?: $invoice->customer?->name
                ?: 'Client #'.$invoice->customer_id;

            foreach ($invoice->payments as $payment) {
                $amt = round((float) ($payment->amount ?? 0), 2);
                $invPaid += $amt;
                $totalPaymentAllTime += $amt;
                $pDate = $payment->payment_date ?? $payment->created_at;

                if ($pDate) {
                    if ($this->inRange($pDate, $rangeStart, $rangeEnd)) {
                        $paymentBookedPeriod += $amt;
                        $ledger[] = [
                            'id' => 'ip-'.$payment->id,
                            'type' => 'in',
                            'date' => $pDate->toDateString(),
                            'date_label' => $pDate->format('d M Y'),
                            'title' => 'Invoice '.$invoice->invoice_number,
                            'counterparty' => $clientDisplayName,
                            'category' => 'Invoice Payment',
                            'method' => $payment->payment_method ?: 'Bank Transfer',
                            'amount' => $amt,
                            'href' => '/invoices/'.$invoice->id,
                        ];
                    }
                    $pKey = $pDate->format('Y-m');
                    if (isset($projectBuckets[$pKey])) {
                        $projectBuckets[$pKey]['payment_booked'] += $amt;
                    }
                    if (isset($cashflowBuckets[$pKey])) {
                        $cashflowBuckets[$pKey]['inflow'] += $amt;
                    }
                }
            }

            // Fallback if invoice marked paid with no InvoicePayment rows
            if ($invPaid <= 0 && $invoice->status === 'paid' && $invTotal > 0) {
                $invPaid = $invTotal;
                $totalPaymentAllTime += $invTotal;
                if ($invDate && $this->inRange($invDate, $rangeStart, $rangeEnd)) {
                    $paymentBookedPeriod += $invTotal;
                }
                if ($invDate) {
                    $pKey = $invDate->format('Y-m');
                    if (isset($projectBuckets[$pKey])) {
                        $projectBuckets[$pKey]['payment_booked'] += $invTotal;
                    }
                    if (isset($cashflowBuckets[$pKey])) {
                        $cashflowBuckets[$pKey]['inflow'] += $invTotal;
                    }
                }
            }

            $cKey = $invoice->customer_id
                ? 'c-'.$invoice->customer_id
                : 'n-'.strtolower(trim($clientDisplayName));
            if (! isset($clientMap[$cKey])) {
                $clientMap[$cKey] = [
                    'customer_id' => $invoice->customer_id,
                    'name' => $clientDisplayName,
                    'contact_name' => $invoice->customer?->name,
                    'total_work' => 0.0,
                    'booked' => 0.0,
                    'projects_count' => 0,
                    'invoices_count' => 0,
                    'href' => $invoice->customer_id ? '/customers/'.$invoice->customer_id : '/invoices/'.$invoice->id,
                ];
            }
            $clientMap[$cKey]['total_work'] += $invTotal;
            $clientMap[$cKey]['booked'] += $invPaid;
            $clientMap[$cKey]['invoices_count']++;
        }

        // Build Money to collect by client list
        $clientsPending = [];
        foreach ($clientMap as $row) {
            $total = round((float) $row['total_work'], 2);
            $booked = round((float) $row['booked'], 2);
            $pendingAmt = round(max(0, $total - $booked), 2);
            if ($pendingAmt <= 0.01) {
                continue;
            }
            $pct = $total > 0 ? (int) min(100, round(($booked / $total) * 100)) : 0;
            $clientsPending[] = [
                'customer_id' => $row['customer_id'],
                'name' => $row['name'],
                'contact_name' => $row['contact_name'],
                'booked' => $booked,
                'total_work' => $total,
                'pending' => $pendingAmt,
                'percent' => $pct,
                'projects_count' => $row['projects_count'],
                'invoices_count' => $row['invoices_count'],
                'href' => $row['href'],
            ];
        }
        usort($clientsPending, fn ($a, $b) => $b['pending'] <=> $a['pending']);

        // 5. All-over company outflows: Approved Expenses + Paid Payroll
        $expenses = Expense::query()
            ->with(['category:id,name', 'user:id,name'])
            ->get();

        $operatingExpensesPeriod = 0.0;
        $operatingExpensesAllTime = 0.0;
        $pendingExpensesAmount = 0.0;
        $pendingExpensesCount = 0;
        /** @var array<string, float> $categoryTotals */
        $categoryTotals = [];

        foreach ($expenses as $expense) {
            $amt = round((float) ($expense->amount ?? 0), 2);
            if ($expense->status === 'pending') {
                $pendingExpensesAmount += $amt;
                $pendingExpensesCount++;
                continue;
            }
            if ($expense->status !== 'approved') {
                continue;
            }

            $operatingExpensesAllTime += $amt;
            $eDate = $expense->expense_date ?? $expense->created_at;
            $catName = $expense->category?->name ?: ($expense->ai_tool ?: 'General');

            if ($eDate) {
                if ($this->inRange($eDate, $rangeStart, $rangeEnd)) {
                    $operatingExpensesPeriod += $amt;
                    $categoryTotals[$catName] = ($categoryTotals[$catName] ?? 0.0) + $amt;
                    $ledger[] = [
                        'id' => 'exp-'.$expense->id,
                        'type' => 'out',
                        'date' => $eDate->toDateString(),
                        'date_label' => $eDate->format('d M Y'),
                        'title' => $expense->description ?: $catName,
                        'counterparty' => $expense->user?->name ?: 'Team Member',
                        'category' => $catName,
                        'method' => 'Expense',
                        'amount' => $amt,
                        'href' => '/expenses',
                    ];
                }
                $eKey = $eDate->format('Y-m');
                if (isset($cashflowBuckets[$eKey])) {
                    $cashflowBuckets[$eKey]['expenses'] += $amt;
                }
            }
        }

        $payrolls = Payroll::query()
            ->where('payment_status', 'paid')
            ->with('user:id,name')
            ->get();

        $payrollOutflowPeriod = 0.0;
        $payrollOutflowAllTime = 0.0;

        foreach ($payrolls as $payroll) {
            $amt = round((float) ($payroll->net_salary ?? 0), 2);
            $payrollOutflowAllTime += $amt;
            $payDate = $payroll->payment_date;
            if (! $payDate && $payroll->payroll_year && $payroll->payroll_month) {
                try {
                    $payDate = Carbon::create((int) $payroll->payroll_year, (int) $payroll->payroll_month, 1)->endOfMonth();
                } catch (\Throwable) {
                    $payDate = $payroll->created_at;
                }
            }

            if ($payDate) {
                if ($this->inRange($payDate, $rangeStart, $rangeEnd)) {
                    $payrollOutflowPeriod += $amt;
                    $categoryTotals['Payroll & Salaries'] = ($categoryTotals['Payroll & Salaries'] ?? 0.0) + $amt;
                    $ledger[] = [
                        'id' => 'pay-'.$payroll->id,
                        'type' => 'out',
                        'date' => $payDate->toDateString(),
                        'date_label' => $payDate->format('d M Y'),
                        'title' => 'Salary · '.($payroll->payroll_code ?: $payDate->format('M Y')),
                        'counterparty' => $payroll->user?->name ?: 'Employee',
                        'category' => 'Payroll & Salaries',
                        'method' => $payroll->payment_method ?: 'Bank Transfer',
                        'amount' => $amt,
                        'href' => '/payrolls',
                    ];
                }
                $pKey = $payDate->format('Y-m');
                if (isset($cashflowBuckets[$pKey])) {
                    $cashflowBuckets[$pKey]['payroll'] += $amt;
                }
            }
        }

        $totalOutflowPeriod = round($operatingExpensesPeriod + $payrollOutflowPeriod, 2);
        $totalOutflowAllTime = round($operatingExpensesAllTime + $payrollOutflowAllTime, 2);

        $chart = array_values(array_map(fn (array $b) => [
            'key' => $b['key'],
            'label' => $b['label'],
            'full_label' => $b['full_label'],
            'work_booked' => round($b['work_booked'], 2),
            'payment_booked' => round($b['payment_booked'], 2),
            'mrr' => round($b['mrr'], 2),
        ], $projectBuckets));

        $monthlyCashflow = array_values(array_map(function (array $b) {
            $out = round($b['expenses'] + $b['payroll'], 2);
            $in = round($b['inflow'], 2);

            return [
                'key' => $b['key'],
                'label' => $b['label'],
                'full_label' => $b['full_label'],
                'inflow' => $in,
                'expenses' => round($b['expenses'], 2),
                'payroll' => round($b['payroll'], 2),
                'outflow' => $out,
                'net' => round($in - $out, 2),
            ];
        }, $cashflowBuckets));

        arsort($categoryTotals);
        $expenseCategories = [];
        foreach (array_slice($categoryTotals, 0, 8, true) as $catName => $catAmt) {
            $expenseCategories[] = [
                'name' => $catName,
                'amount' => round($catAmt, 2),
                'share' => $totalOutflowPeriod > 0 ? round(($catAmt / $totalOutflowPeriod) * 100, 1) : 0.0,
            ];
        }

        usort($ledger, fn ($a, $b) => strcmp($b['date'], $a['date']));
        $ledger = array_slice($ledger, 0, 50);

        $pendingTotal = round(max(0, $totalWorkAllTime - $totalPaymentAllTime), 2);

        return $this->sendResponse([
            'period' => $period,
            'period_label' => $periodLabel,
            'current_month' => $currentMonthKey,
            'can_edit' => $user->isAdmin() || $user->can('invoices.edit') || $user->can('invoices.create'),
            'kpis' => [
                'mrr' => $currentMrr,
                'mrr_is_manual' => $mrrIsManual,
                'mrr_month' => $currentMonthKey,
                'work_booked' => round($workBookedPeriod, 2),
                'payment_booked' => round($paymentBookedPeriod, 2),
                'total_work_all_time' => round($totalWorkAllTime, 2),
                'total_payment_all_time' => round($totalPaymentAllTime, 2),
                'pending' => $pendingTotal,
            ],
            'chart' => $chart,
            'clients_pending' => $clientsPending,
            'monthly_entries' => $monthlyEntries->take(24)->map(fn (FinanceMonthlyEntry $e) => [
                'id' => $e->id,
                'month' => $e->month,
                'mrr' => $e->mrr !== null ? round((float) $e->mrr, 2) : null,
                'manual_work_booked' => round((float) ($e->manual_work_booked ?? 0), 2),
                'notes' => $e->notes,
                'updated_by_name' => $e->editor?->name,
                'updated_at' => optional($e->updated_at)->toIso8601String(),
            ])->values(),
            'overall' => [
                'summary' => [
                    'total_inflow' => round($paymentBookedPeriod, 2),
                    'total_outflow' => $totalOutflowPeriod,
                    'net_cashflow' => round($paymentBookedPeriod - $totalOutflowPeriod, 2),
                    'operating_expenses' => round($operatingExpensesPeriod, 2),
                    'payroll_outflow' => round($payrollOutflowPeriod, 2),
                    'all_time_inflow' => round($totalPaymentAllTime, 2),
                    'all_time_outflow' => $totalOutflowAllTime,
                    'all_time_net' => round($totalPaymentAllTime - $totalOutflowAllTime, 2),
                    'pending_receivables' => $pendingTotal,
                    'pending_expenses_amount' => round($pendingExpensesAmount, 2),
                    'pending_expenses_count' => $pendingExpensesCount,
                ],
                'monthly_cashflow' => $monthlyCashflow,
                'expense_categories' => $expenseCategories,
                'ledger' => $ledger,
            ],
        ], 'Finance overview loaded.');
    }

    /**
     * Save or update a month's MRR and/or manual extra work booked ("Set month's work" & MRR quick-edit).
     */
    public function upsertMonthlyEntry(Request $request)
    {
        $user = $request->user();
        abort_unless(
            $user->isAdmin() || $user->can('invoices.edit') || $user->can('invoices.create'),
            403,
            'You do not have permission to edit finance targets.'
        );

        $validated = $request->validate([
            'month' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'mrr' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'manual_work_booked' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $entry = FinanceMonthlyEntry::query()->firstOrNew([
            'month' => $validated['month'],
        ]);

        if (array_key_exists('mrr', $validated)) {
            $entry->mrr = $validated['mrr'];
        }
        if (array_key_exists('manual_work_booked', $validated) && $validated['manual_work_booked'] !== null) {
            $entry->manual_work_booked = $validated['manual_work_booked'];
        } elseif (! $entry->exists) {
            $entry->manual_work_booked = 0;
        }
        if (array_key_exists('notes', $validated)) {
            $entry->notes = $validated['notes'];
        }

        $entry->updated_by = $user->id;
        $entry->save();

        return $this->sendResponse([
            'id' => $entry->id,
            'month' => $entry->month,
            'mrr' => $entry->mrr !== null ? round((float) $entry->mrr, 2) : null,
            'manual_work_booked' => round((float) ($entry->manual_work_booked ?? 0), 2),
            'notes' => $entry->notes,
        ], "Saved finance metrics for {$entry->month}.");
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon, 2: string}
     */
    private function resolvePeriodRange(string $period, Carbon $now): array
    {
        return match ($period) {
            'today' => [$now->copy()->startOfDay(), $now->copy()->endOfDay(), 'today'],
            'this_month' => [$now->copy()->startOfMonth(), $now->copy()->endOfMonth(), 'this month'],
            'last_30_days' => [$now->copy()->subDays(29)->startOfDay(), $now->copy()->endOfDay(), 'last 30 days'],
            'this_quarter' => [$now->copy()->startOfQuarter(), $now->copy()->endOfQuarter(), 'this quarter'],
            'this_year' => [$now->copy()->startOfYear(), $now->copy()->endOfYear(), 'this year'],
            default => [null, null, 'all time'],
        };
    }

    private function inRange(Carbon $date, ?Carbon $start, ?Carbon $end): bool
    {
        if (! $start || ! $end) {
            return true;
        }

        return $date->betweenIncluded($start, $end);
    }
}
