<?php

namespace App\Http\Controllers\Admin;

use App\Gamification\Rankings\Models\PerformancePeriod;
use App\Gamification\Rankings\Models\PerformanceRanking;
use App\Gamification\Rankings\Services\PerformancePeriodFinalizer;
use App\Gamification\Recognition\Services\RecognitionAwardService;
use App\Http\Controllers\Admin\Concerns\AuthorizesByPermission;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Performance periods: draft, finalize, publish, correct.
 *
 * A finalized period is a snapshot that frames and recognition are issued from,
 * so nothing here edits history in place — a correction opens a new rules version
 * and leaves the original row readable.
 */
class PeriodController extends Controller
{
    use AuthorizesByPermission;

    public function __construct(
        private readonly PerformancePeriodFinalizer $finalizer,
        private readonly RecognitionAwardService $recognition,
    ) {
    }

    public function index(Request $request)
    {
        $this->authorizePermission('performance_periods.view');

        $periods = PerformancePeriod::query()
            ->withCount(['rankings' => fn ($q) => $q->where('scope_type', PerformanceRanking::SCOPE_USER)])
            ->withCount(['rankings as department_count' => fn ($q) => $q->where('scope_type', PerformanceRanking::SCOPE_DEPARTMENT)])
            ->orderByDesc('starts_at')
            ->paginate(20);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'periods' => $periods->getCollection()->map(fn (PerformancePeriod $period) => [
                    'id' => (int) $period->id,
                    'periodKey' => $period->period_key,
                    'type' => $period->type,
                    'status' => $period->status,
                    'rulesVersion' => (int) $period->rules_version,
                    'startsAt' => $period->starts_at?->toDateString(),
                    'endsAt' => $period->ends_at?->toDateString(),
                    'finalizedAt' => $period->finalized_at?->toIso8601String(),
                    'publishedAt' => $period->published_at?->toIso8601String(),
                    'minimumVerifiedTasks' => (int) $period->minimum_verified_tasks,
                    'rankedCount' => (int) ($period->rankings_count ?? 0),
                    'departmentCount' => (int) ($period->department_count ?? 0),
                ])->all(),
                'due' => $this->pendingKeys(),
                'page' => [
                    'current' => $periods->currentPage(),
                    'last' => $periods->lastPage(),
                    'total' => $periods->total(),
                ],
            ]]);
        }

        return view('admin.gamification.periods.index', [
            'periods' => $periods,
            'due' => $this->pendingKeys(),
        ]);
    }

    public function store(Request $request)
    {
        $this->authorizePermission('performance_periods.finalize');

        $data = $request->validate([
            'type' => ['required', Rule::in([PerformancePeriod::TYPE_MONTHLY, PerformancePeriod::TYPE_QUARTERLY, PerformancePeriod::TYPE_YEARLY])],
            'month' => ['required', 'date_format:Y-m'],
        ]);

        $period = $this->finalizer->periodFor($data['type'], $data['month'].'-01');

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Period {$period->period_key} is ready to finalize.",
                'period' => ['id' => (int) $period->id, 'periodKey' => $period->period_key],
            ]);
        }

        return redirect()->route('admin.gamification.periods.show', $period)
            ->with('success', "Period {$period->period_key} is ready to finalize.");
    }

    public function show(Request $request, PerformancePeriod $period)
    {
        $this->authorizePermission('performance_periods.view');

        $scope = $request->query('scope', PerformanceRanking::SCOPE_USER);
        $rankings = $period->rankings()
            ->where('scope_type', $scope)
            ->with('user:id,name,email,department,designation')
            ->orderBy('rank')
            ->paginate(50);

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'period' => [
                    'id' => (int) $period->id,
                    'periodKey' => $period->period_key,
                    'type' => $period->type,
                    'status' => $period->status,
                    'rulesVersion' => (int) $period->rules_version,
                    'startsAt' => $period->starts_at?->toIso8601String(),
                    'endsAt' => $period->ends_at?->toIso8601String(),
                    'finalizedAt' => $period->finalized_at?->toIso8601String(),
                    'publishedAt' => $period->published_at?->toIso8601String(),
                    'minimumVerifiedTasks' => (int) $period->minimum_verified_tasks,
                ],
                'scope' => $scope,
                'rankings' => $rankings->getCollection()->map(function (PerformanceRanking $row) {
                    $metrics = (array) $row->metrics;

                    return [
                        'rank' => (int) $row->rank,
                        'previousRank' => $row->previous_rank === null ? null : (int) $row->previous_rank,
                        'score' => (float) $row->score,
                        'scope' => $row->scope_key,
                        'hasData' => (bool) $row->has_data,
                        'verified' => (int) ($metrics['verified_task_count'] ?? 0),
                        'onTime' => (float) ($metrics['on_time_completion_rate'] ?? 0),
                        'user' => $row->user ? [
                            'id' => (int) $row->user->id,
                            'name' => $row->user->name,
                            'email' => $row->user->email,
                            'department' => $row->user->department,
                            'designation' => $row->user->designation,
                        ] : null,
                    ];
                })->all(),
                'page' => [
                    'current' => $rankings->currentPage(),
                    'last' => $rankings->lastPage(),
                    'total' => $rankings->total(),
                ],
            ]]);
        }

        return view('admin.gamification.periods.show', [
            'period' => $period,
            'scope' => $scope,
            'rankings' => $rankings,
        ]);
    }

    public function finalize(Request $request, PerformancePeriod $period)
    {
        $this->authorizePermission('performance_periods.finalize');

        $dryRun = $request->boolean('dry_run');

        if ($dryRun) {
            $rows = $this->finalizer->finalize($period, $request->user(), true);
            $message = 'Dry run: '.count($rows).' ranking rows would be written. Nothing was saved.';

            if ($request->wantsJson()) {
                return response()->json(['success' => true, 'message' => $message, 'dry_run' => true, 'rows' => count($rows)]);
            }

            return back()->with('status', $message);
        }

        $rows = $this->finalizer->finalize($period, $request->user());
        $message = "{$period->period_key} finalized with ".count($rows).' ranking rows. Review, then publish.';

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message, 'rows' => count($rows)]);
        }

        return redirect()->route('admin.gamification.periods.show', $period)
            ->with('success', $message);
    }

    public function publish(Request $request, PerformancePeriod $period)
    {
        $this->authorizePermission('performance_periods.finalize');

        $this->finalizer->publish($period, $request->user());
        $message = "{$period->period_key} is published. Ranks, rank frames and recognition now read from this snapshot.";

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return back()->with('success', $message);
    }

    public function correct(Request $request, PerformancePeriod $period)
    {
        $this->authorizePermission('performance_periods.finalize');

        $corrected = $this->finalizer->correct($period, $request->user());
        $message = "{$period->period_key} was marked corrected. Recomputing as {$corrected->period_key} (rules v{$corrected->rules_version}).";

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => $message,
                'period' => ['id' => (int) $corrected->id, 'periodKey' => $corrected->period_key],
            ]);
        }

        return redirect()->route('admin.gamification.periods.show', $corrected)
            ->with('success', $message);
    }

    public function generateRecognition(Request $request, PerformancePeriod $period)
    {
        $this->authorizePermission('recognitions.manage');

        $awards = $this->recognition->generateForPeriod($period, $request->user());
        $message = $awards->isEmpty()
            ? 'No recognition generated — this period has no published rankings yet.'
            : $awards->count().' recognition award(s) generated and issued as temporary frames.';

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'message' => $message, 'awards' => $awards->count()]);
        }

        return back()->with('success', $message);
    }

    /**
     * Period keys sitting in the grace window, still draft.
     *
     * Read-only on purpose: asking the finalizer for the "due" period would
     * create the row as a side effect, and an index page must not write.
     *
     * @return list<string>
     */
    private function pendingKeys(): array
    {
        $graceDays = (int) config('gamification.ranking.grace_days', 2);

        return PerformancePeriod::query()
            ->where('status', PerformancePeriod::STATUS_DRAFT)
            ->where('ends_at', '<=', now()->subDays($graceDays))
            ->orderBy('ends_at')
            ->pluck('period_key')
            ->all();
    }
}
