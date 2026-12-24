<?php

namespace App\Http\Controllers\Api;

use App\Models\FinanceMonthlyEntry;
use App\Services\FinanceSummaryService;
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

        $finance = app(FinanceSummaryService::class);
        [$rangeStart, $rangeEnd, $periodLabel] = $finance->resolvePeriodRange($period, Carbon::now());
        $overview = $finance->overview($rangeStart, $rangeEnd);

        return $this->sendResponse([
            'period' => $period,
            'period_label' => $periodLabel,
            'current_month' => $overview['current_month'],
            'can_edit' => $user->isAdmin() || $user->can('invoices.edit') || $user->can('invoices.create'),
        ] + $overview, 'Finance overview loaded.');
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
}
