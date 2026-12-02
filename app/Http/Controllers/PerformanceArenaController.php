<?php

namespace App\Http\Controllers;

use App\Gamification\Achievements\Models\EmployeeAchievement;
use App\Gamification\Frames\Services\FrameDisplayResolver;
use App\Gamification\Rankings\Models\PerformancePeriod;
use App\Gamification\Rankings\Models\PerformanceRanking;
use App\Gamification\Rankings\Services\PerformanceMetricsService;
use App\Gamification\Rankings\Services\PerformancePeriodFinalizer;
use App\Gamification\Recognition\Models\RecognitionAward;
use App\Gamification\Frames\Support\FrameDisplayPayload;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The Performance Arena: what people actually see of the ranking engine.
 *
 * Everything on this page is read from a published snapshot, never from live task
 * rows, so a rank shown here cannot change underneath the person who earned it. The
 * only live number is the viewer's own in-progress score, which is labelled as
 * provisional because it has no rank attached to it.
 */
class PerformanceArenaController extends Controller
{
    private const TYPES = [
        PerformancePeriod::TYPE_MONTHLY,
        PerformancePeriod::TYPE_QUARTERLY,
        PerformancePeriod::TYPE_YEARLY,
    ];

    public function __construct(
        private readonly PerformancePeriodFinalizer $periods,
        private readonly PerformanceMetricsService $metrics,
        private readonly FrameDisplayResolver $displays,
    ) {
    }

    public function index(Request $request)
    {
        $type = in_array((string) $request->query('type'), self::TYPES, true)
            ? (string) $request->query('type')
            : PerformancePeriod::TYPE_MONTHLY;

        $user = $request->user();
        $periodOptions = $this->publishedPeriodOptions($type);
        $period = $this->resolvePeriod($request, $type, $periodOptions);

        $rankings = $period
            ? $period->rankings()
                ->where('scope_type', PerformanceRanking::SCOPE_USER)
                ->with('user')
                ->orderBy('rank')
                ->get()
            : collect();

        $departments = $rankings
            ->map(fn (PerformanceRanking $row) => trim((string) $row->user?->department))
            ->filter()
            ->unique()
            ->sort()
            ->values();

        $department = (string) $request->query('department', '');
        if ($department !== '' && $departments->contains($department)) {
            $rankings = $rankings->filter(fn (PerformanceRanking $row) => $row->user?->department === $department)->values();
        }

        $teams = $period
            ? $period->rankings()->where('scope_type', PerformanceRanking::SCOPE_DEPARTMENT)->orderBy('rank')->limit(6)->get()
            : collect();

        $standing = $period
            ? $period->rankings()
                ->where('scope_type', PerformanceRanking::SCOPE_USER)
                ->where('user_id', $user->id)
                ->first()
            : null;

        $feed = RecognitionAward::query()
            ->active()
            ->with(['user', 'period:id,period_key,type'])
            ->latest('awarded_at')
            ->limit(8)
            ->get();

        /*
         * One batch over every person the page draws an avatar for — board, feed and the
         * viewer — so a longer leaderboard cannot grow the query count.
         */
        $participants = $rankings->pluck('user')->filter()
            ->merge($feed->pluck('user')->filter())
            ->push($user)
            ->unique(fn (User $person) => (int) $person->id)
            ->values();
        $displays = $this->displays->resolveMany($participants, $user);
        $badges = $this->badgesFor($rankings->pluck('user_id'));

        if ($request->wantsJson()) {
            $me = $displays[$user->id] ?? $this->displays->resolve($user, $user);
            $byId = fn (int $id) => FrameDisplayPayload::fromDisplay($displays[$id] ?? []);

            return response()->json(['success' => true, 'data' => [
                'type' => $type,
                'department' => $department,
                'departments' => $departments->all(),
                'periodOptions' => $periodOptions->map(fn (PerformancePeriod $option) => [
                    'id' => (int) $option->id,
                    'period_key' => $option->period_key,
                    'ends_at' => $option->ends_at?->toDateString(),
                ])->all(),
                'period' => $period ? [
                    'period_key' => $period->period_key,
                    'starts_at' => $period->starts_at->toDateString(),
                    'ends_at' => $period->ends_at->toDateString(),
                    'published_at' => $period->published_at?->toDateTimeString(),
                    'rules_version' => $period->rules_version,
                ] : null,
                'rankings' => $rankings->map(function (PerformanceRanking $row) use ($byId, $badges, $user) {
                    $metrics = (array) $row->metrics;

                    return [
                        'rank' => (int) $row->rank,
                        'previousRank' => $row->previous_rank === null ? null : (int) $row->previous_rank,
                        'score' => (float) $row->score,
                        'verified' => (int) ($metrics['verified_task_count'] ?? 0),
                        'onTime' => (float) ($metrics['on_time_completion_rate'] ?? 0),
                        'isMe' => (int) $row->user_id === (int) $user->id,
                        'user' => $row->user ? [
                            'id' => (int) $row->user->id,
                            'name' => $row->user->name,
                            'department' => $row->user->department,
                            'designation' => $row->user->designation,
                        ] : null,
                        'frame' => $row->user ? $byId((int) $row->user_id) : null,
                        'badges' => ($badges->get((int) $row->user_id) ?? collect())
                            ->map(fn (EmployeeAchievement $badge) => [
                                'name' => $badge->achievement?->name,
                                'rarity' => $badge->achievement?->rarity,
                                'description' => $badge->achievement?->description,
                            ])->values()->all(),
                    ];
                })->all(),
                'teams' => $teams->map(fn (PerformanceRanking $row) => [
                    'rank' => (int) $row->rank,
                    'scope' => $row->scope_key,
                    'score' => (float) $row->score,
                ])->all(),
                'feed' => $feed->map(fn (RecognitionAward $award) => [
                    'id' => (int) $award->id,
                    'type' => $award->type,
                    'reason' => $award->reason,
                    'expiresAt' => $award->expires_at?->toDateString(),
                    'periodKey' => $award->period?->period_key,
                    'user' => $award->user ? [
                        'id' => (int) $award->user->id,
                        'name' => $award->user->name,
                    ] : null,
                    'frame' => $award->user ? $byId((int) $award->user_id) : null,
                ])->all(),
                'me' => [
                    'id' => (int) $user->id,
                    'name' => $user->name,
                    'rank' => $standing?->rank === null ? null : (int) $standing->rank,
                    'previousRank' => $standing?->previous_rank === null ? null : (int) $standing->previous_rank,
                    'score' => $standing ? (float) $standing->score : null,
                    'note' => $standing === null && $period
                        ? 'Not ranked in this snapshot — it needs at least one verified task in the window.'
                        : null,
                    'frame' => FrameDisplayPayload::fromDisplay($me),
                ],
                'provisional' => array_map(
                    fn ($value) => $value instanceof \DateTimeInterface ? $value->toIso8601String() : $value,
                    $this->provisional($user, $type),
                ),
            ]]);
        }

        return view('arena.index', [
            'type' => $type,
            'period' => $period,
            'periodOptions' => $periodOptions,
            'rankings' => $rankings,
            'podium' => $rankings->take(3)->values(),
            'rest' => $rankings->slice(3)->values(),
            'departments' => $departments,
            'department' => $department,
            'displays' => $displays,
            'badges' => $badges,
            'teams' => $teams,
            'standing' => $standing,
            'provisional' => $this->provisional($user, $type),
            'feed' => $feed,
        ]);
    }

    public function hallOfFame(Request $request)
    {
        $periods = PerformancePeriod::query()
            ->where('status', PerformancePeriod::STATUS_PUBLISHED)
            ->orderByDesc('ends_at')
            ->limit(24)
            ->get();

        $ids = $periods->pluck('id');

        $champions = PerformanceRanking::query()
            ->whereIn('period_id', $ids)
            ->where('scope_type', PerformanceRanking::SCOPE_USER)
            ->where('rank', 1)
            ->with('user')
            ->get()
            ->groupBy('period_id');

        $teams = PerformanceRanking::query()
            ->whereIn('period_id', $ids)
            ->where('scope_type', PerformanceRanking::SCOPE_DEPARTMENT)
            ->where('rank', 1)
            ->get()
            ->groupBy('period_id');

        $awards = RecognitionAward::query()
            ->whereIn('period_id', $ids)
            ->whereIn('type', [
                RecognitionAward::TYPE_MONTHLY_CHAMPION,
                RecognitionAward::TYPE_QUARTERLY_CHAMPION,
                RecognitionAward::TYPE_EMPLOYEE_OF_YEAR,
            ])
            ->with('user:id,name,department,designation')
            ->get()
            ->groupBy('period_id');

        $displays = $this->displays->resolveMany(
            $champions->flatten()
                ->pluck('user')
                ->filter()
                ->merge($awards->flatten()->pluck('user')->filter()),
            $request->user()
        );

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'periods' => $periods->map(function (PerformancePeriod $period) use ($champions, $teams, $awards, $displays) {
                    $champion = $champions->get($period->id)?->first();
                    $award = $awards->get($period->id)?->first();

                    return [
                        'periodKey' => $period->period_key,
                        'type' => $period->type,
                        'endsAt' => $period->ends_at?->toDateString(),
                        'team' => $teams->get($period->id)?->first()?->scope_key,
                        'champion' => $champion?->user ? [
                            'id' => (int) $champion->user->id,
                            'name' => $champion->user->name,
                            'designation' => $champion->user->designation,
                            'department' => $champion->user->department,
                            'score' => (float) $champion->score,
                            'frame' => FrameDisplayPayload::fromDisplay($displays[(int) $champion->user_id] ?? []),
                            'awardedAt' => $award?->awarded_at?->toDateString(),
                        ] : null,
                    ];
                })->all(),
                'mostWins' => $champions->flatten()
                    ->filter(fn (PerformanceRanking $row) => $row->user !== null)
                    ->groupBy(fn (PerformanceRanking $row) => (int) $row->user_id)
                    ->map(fn ($rows, $id) => [
                        'id' => (int) $id,
                        'name' => $rows->first()->user->name,
                        'wins' => $rows->count(),
                        'frame' => FrameDisplayPayload::fromDisplay($displays[(int) $id] ?? []),
                    ])
                    ->sortByDesc('wins')->take(5)->values()->all(),
            ]]);
        }

        return view('arena.hall-of-fame', [
            'periods' => $periods,
            'champions' => $champions,
            'teams' => $teams,
            'awards' => $awards,
            'displays' => $displays,
        ]);
    }

    /**
     * The viewer's own numbers for the window that is still open.
     *
     * Deliberately score only: without a finalized snapshot there is no reproducible
     * ordering to publish, so no rank is implied here.
     */
    private function provisional(User $user, string $type): array
    {
        $window = $this->periods->periodFor($type, now(), false);
        $tasks = $this->metrics->tasksForUser($user, $window->starts_at, $window->ends_at);
        $calculated = $this->metrics->calculateMetricsForTasks($tasks, $window->starts_at, $window->ends_at);
        $verified = $this->metrics->verifiedTaskMetrics($user, $window->starts_at, $window->ends_at);

        return [
            'period_key' => $window->period_key,
            'ends_at' => $window->ends_at,
            'verified_task_count' => $verified['verified_task_count'],
            'on_time_completion_rate' => $verified['on_time_completion_rate'],
            'quality_approval_count' => $verified['quality_approval_count'],
            'score' => $calculated['summary']['performance_score'] ?? 0,
            'minimum_verified_tasks' => (int) config('gamification.ranking.minimum_verified_tasks', 1),
        ];
    }

    /**
     * @param  Collection<int, int>  $userIds
     */
    private function badgesFor(Collection $userIds): Collection
    {
        if ($userIds->isEmpty()) {
            return collect();
        }

        return EmployeeAchievement::query()
            ->active()
            ->with('achievement:id,name,slug,rarity,category')
            ->whereIn('user_id', $userIds->unique())
            ->orderByDesc('unlocked_at')
            ->get()
            ->groupBy('user_id');
    }

    /**
     * A published snapshot only. An unpublished period would show ranks that the
     * engine has not committed to, which is exactly what this page must not do.
     */
    private function resolvePeriod(Request $request, string $type, Collection $options): ?PerformancePeriod
    {
        $id = (int) $request->query('period');

        if ($id > 0) {
            /** @var PerformancePeriod|null $found */
            $found = $options->firstWhere('id', $id);

            if ($found) {
                return PerformancePeriod::query()->find($found->id);
            }
        }

        return $this->periods->latestPublished($type);
    }

    private function publishedPeriodOptions(string $type): Collection
    {
        return PerformancePeriod::query()
            ->where('type', $type)
            ->where('status', PerformancePeriod::STATUS_PUBLISHED)
            ->orderByDesc('ends_at')
            ->limit(12)
            ->get(['id', 'period_key', 'ends_at', 'rules_version']);
    }
}
