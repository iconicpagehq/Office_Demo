<?php

namespace App\Gamification\Frames\Services;

use App\Gamification\Achievements\Models\EmployeeAchievement;
use App\Gamification\Rankings\Models\PerformancePeriod;
use App\Gamification\Rankings\Models\PerformanceRanking;
use App\Gamification\Rankings\Services\PerformanceMetricsService;
use App\Gamification\Recognition\Models\RecognitionAward;
use App\Models\User;

class FrameCriteriaEvaluator
{
    /** @var list<string> Every condition type evaluate() understands. */
    public const CRITERIA_TYPES = [
        'default',
        'verified_task_count',
        'priority_task_count',
        'collaboration_task_count',
        'on_time_completion_rate',
        'quality_approval_count',
        'quality_approval_rate',
        'achievement_count',
        'achievement_slug',
        'performance_score',
        'xp_points',
        'consistent_performance_periods',
        'ranking_top',
        'recognition_type',
        'career_level',
        'event_window',
        'manual_admin',
    ];

    private array $contextCache = [];

    public function __construct(private readonly PerformanceMetricsService $metrics)
    {
    }

    /**
     * @return array{eligible: bool, current: mixed, target: mixed, percentage: ?int, label: string, error: ?string}
     */
    public function evaluate(User $user, array $criteria, array $context = []): array
    {
        if (array_key_exists('all', $criteria)) {
            return $this->evaluateGroup($user, (array) $criteria['all'], 'all', $context);
        }

        if (array_key_exists('any', $criteria)) {
            return $this->evaluateGroup($user, (array) $criteria['any'], 'any', $context);
        }

        $type = (string) ($criteria['type'] ?? '');
        $data = $context + $this->context($user);

        return match ($type) {
            'default' => $this->result(true, 1, 1, 100, 'Default frame'),
            'xp_points' => $this->countResult(
                (int) app(\App\Gamification\Points\Services\XpLedgerService::class)->summary($user)['total_xp'],
                (int) ($criteria['min'] ?? $criteria['count'] ?? 100),
                'XP points earned'
            ),
            'verified_task_count' => $this->countResult(
                (int) $data['verified']['verified_task_count'],
                (int) ($criteria['count'] ?? 1),
                'verified tasks completed'
            ),
            'priority_task_count' => $this->countResult(
                collect($data['verified']['priority_counts'])
                    ->only((array) ($criteria['priorities'] ?? ['high', 'critical', 'urgent']))
                    ->sum(),
                (int) ($criteria['count'] ?? 1),
                'priority tasks completed'
            ),
            'collaboration_task_count' => $this->countResult(
                (int) $data['collaboration_task_count'],
                (int) ($criteria['count'] ?? 1),
                'verified tasks contributed to'
            ),
            'on_time_completion_rate' => $this->rateResult(
                (float) $data['verified']['on_time_completion_rate'],
                (int) $data['verified']['verified_task_count'],
                (float) ($criteria['min'] ?? 100),
                (int) ($criteria['minimum_tasks'] ?? 1),
                'on-time completion rate'
            ),
            'quality_approval_count' => $this->countResult(
                (int) $data['verified']['quality_approval_count'],
                (int) ($criteria['count'] ?? 1),
                'reviewed tasks approved'
            ),
            'quality_approval_rate' => $this->rateResult(
                (float) $data['verified']['quality_approval_rate'],
                (int) $data['verified']['quality_reviewed_count'],
                (float) ($criteria['min'] ?? 100),
                (int) ($criteria['minimum_tasks'] ?? 1),
                'quality approval rate'
            ),
            'achievement_count' => $this->countResult(
                (int) $data['achievement_count'],
                (int) ($criteria['count'] ?? 1),
                'achievements earned'
            ),
            'achievement_slug' => $this->result(
                in_array((string) ($criteria['slug'] ?? ''), $data['achievement_slugs'], true),
                in_array((string) ($criteria['slug'] ?? ''), $data['achievement_slugs'], true) ? 1 : 0,
                1,
                in_array((string) ($criteria['slug'] ?? ''), $data['achievement_slugs'], true) ? 100 : 0,
                'Required achievement'
            ),
            'performance_score' => $this->performanceResult($data, $criteria),
            'consistent_performance_periods' => $this->consistentPeriodsResult($data, $criteria),
            'ranking_top' => $this->rankingResult($data, $criteria),
            'recognition_type' => $this->recognitionResult($data, $criteria),
            'career_level' => $this->careerResult($user, $criteria),
            'event_window' => $this->result(
                (bool) ($data['event_window'] ?? false),
                ($data['event_window'] ?? false) ? 1 : 0,
                1,
                null,
                'Available during the event window'
            ),
            'manual_admin' => $this->result(
                (bool) ($data['manual_admin'] ?? false),
                ($data['manual_admin'] ?? false) ? 1 : 0,
                1,
                null,
                'Requires an administrator award'
            ),
            default => $this->result(false, null, null, null, 'Unsupported unlock condition', "Unknown criteria type [{$type}]."),
        };
    }

    public function context(User $user): array
    {
        if (isset($this->contextCache[$user->id])) {
            return $this->contextCache[$user->id];
        }

        $rankings = PerformanceRanking::query()
            ->with('period')
            ->where('user_id', $user->id)
            ->whereHas('period', fn ($query) => $query->where('status', PerformancePeriod::STATUS_PUBLISHED))
            ->get()
            ->sortByDesc(fn (PerformanceRanking $ranking) => $ranking->period->starts_at->getTimestamp())
            ->values();

        $achievements = EmployeeAchievement::query()
            ->where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->with('achievement')
            ->get();

        $recognitionTypes = RecognitionAward::query()
            ->where('user_id', $user->id)
            ->active()
            ->pluck('type')
            ->all();

        return $this->contextCache[$user->id] = [
            'verified' => $this->metrics->verifiedTaskMetrics($user),
            'collaboration_task_count' => $this->metrics->verifiedCollaborationTaskCount($user),
            'achievement_count' => $achievements->count(),
            'achievement_slugs' => $achievements->pluck('achievement.slug')->filter()->values()->all(),
            'rankings' => $rankings,
            'recognition_types' => $recognitionTypes,
            'manual_admin' => false,
            'event_window' => false,
        ];
    }

    protected function evaluateGroup(User $user, array $conditions, string $operator, array $context): array
    {
        if ($conditions === []) {
            return $this->result($operator === 'all', null, null, $operator === 'all' ? 100 : 0, 'No conditions configured');
        }

        $results = array_map(fn (array $condition) => $this->evaluate($user, $condition, $context), $conditions);

        if ($operator === 'all') {
            $incomplete = collect($results)->first(fn (array $result) => ! $result['eligible']);

            return $incomplete ?? $this->result(true, null, null, 100, 'All conditions completed');
        }

        $eligible = collect($results)->first(fn (array $result) => $result['eligible']);
        if ($eligible) {
            return $this->result(true, $eligible['current'], $eligible['target'], 100, $eligible['label']);
        }

        $best = collect($results)->sortByDesc(function (array $result) {
            if ($result['percentage'] !== null) {
                return $result['percentage'];
            }

            return $result['eligible'] ? 100 : -1;
        })->first();

        return $best ?? $this->result(false, null, null, 0, 'No conditions completed');
    }

    protected function countResult(int $current, int $target, string $label): array
    {
        $target = max(1, $target);

        return $this->result(
            $current >= $target,
            $current,
            $target,
            min(100, (int) round(($current / $target) * 100)),
            number_format($current) . ' / ' . number_format($target) . ' ' . $label
        );
    }

    protected function rateResult(float $current, int $sampleCount, float $target, int $minimumTasks, string $label): array
    {
        $target = max(1, $target);
        $minimumTasks = max(1, $minimumTasks);
        $rateProgress = min(100, (int) round(($current / $target) * 100));
        $sampleProgress = min(100, (int) round(($sampleCount / $minimumTasks) * 100));

        return $this->result(
            $current >= $target && $sampleCount >= $minimumTasks,
            round($current, 1),
            $target,
            min($rateProgress, $sampleProgress),
            number_format($current, 1) . '% / ' . number_format($target, 0) . '% ' . $label . ' (' . $sampleCount . '/' . $minimumTasks . ' tasks)'
        );
    }

    protected function performanceResult(array $data, array $criteria): array
    {
        $periodType = (string) ($criteria['period_type'] ?? PerformancePeriod::TYPE_MONTHLY);
        $ranking = collect($data['rankings'])->first(
            fn (PerformanceRanking $ranking) => $ranking->period->type === $periodType
        );
        $target = (float) ($criteria['min'] ?? 80);
        $current = $ranking ? (float) $ranking->score : null;

        return $this->result(
            $current !== null && $current >= $target,
            $current,
            $target,
            $current === null ? 0 : min(100, (int) round(($current / $target) * 100)),
            $current === null
                ? 'No finalized ' . $periodType . ' performance period yet'
                : number_format($current, 1) . ' / ' . number_format($target, 0) . ' finalized performance score'
        );
    }

    protected function consistentPeriodsResult(array $data, array $criteria): array
    {
        $periodType = (string) ($criteria['period_type'] ?? PerformancePeriod::TYPE_MONTHLY);
        $target = max(1, (int) ($criteria['count'] ?? 2));
        $minimumScore = (float) ($criteria['min_score'] ?? 70);
        $current = collect($data['rankings'])
            ->filter(fn (PerformanceRanking $ranking) => $ranking->period->type === $periodType && (float) $ranking->score >= $minimumScore)
            ->pluck('period_id')
            ->unique()
            ->count();

        return $this->result(
            $current >= $target,
            $current,
            $target,
            min(100, (int) round(($current / $target) * 100)),
            $current . ' / ' . $target . ' consecutive-eligible ' . $periodType . ' periods at ' . $minimumScore . '+'
        );
    }

    protected function rankingResult(array $data, array $criteria): array
    {
        $periodType = (string) ($criteria['period_type'] ?? PerformancePeriod::TYPE_MONTHLY);
        $target = max(1, (int) ($criteria['max_rank'] ?? 10));
        $ranking = collect($data['rankings'])->first(
            fn (PerformanceRanking $ranking) => $ranking->period->type === $periodType
        );
        $current = $ranking ? (int) $ranking->rank : null;

        return $this->result(
            $current !== null && $current <= $target,
            $current,
            $target,
            $current === null ? 0 : min(100, (int) round(($target / $current) * 100)),
            $current === null
                ? 'No finalized ' . $periodType . ' rank yet'
                : 'Current finalized rank #' . $current . ' (target Top ' . $target . ')'
        );
    }

    protected function recognitionResult(array $data, array $criteria): array
    {
        $types = (array) ($criteria['types'] ?? []);
        if (isset($criteria['type'])) {
            $types[] = $criteria['type'];
        }
        $matches = array_values(array_intersect($types, $data['recognition_types']));

        return $this->result(
            $matches !== [],
            count($matches),
            1,
            $matches === [] ? 0 : 100,
            $matches === [] ? 'Required active recognition' : 'Active recognition: ' . implode(', ', $matches)
        );
    }

    protected function careerResult(User $user, array $criteria): array
    {
        $levels = (array) config('gamification.career_levels', []);
        $current = $this->careerLevel($user);
        $target = strtolower((string) ($criteria['value'] ?? 'specialist'));
        $currentRank = array_search($current, array_keys($levels), true);
        $targetRank = array_search($target, array_keys($levels), true);
        $eligible = $currentRank !== false && $targetRank !== false && $currentRank >= $targetRank;

        return $this->result(
            $eligible,
            $levels[$current]['label'] ?? $current,
            $levels[$target]['label'] ?? $target,
            $eligible ? 100 : ($currentRank !== false && $targetRank !== false ? (int) round(($currentRank / max(1, $targetRank)) * 100) : 0),
            'Career level: ' . ($levels[$current]['label'] ?? $current)
        );
    }

    public function careerLevel(User $user): string
    {
        $designation = strtolower(trim((string) $user->designation));

        if (str_contains($designation, 'department leader') || str_contains($designation, 'head of') || str_contains($designation, 'director')) {
            return 'department leader';
        }
        if (str_contains($designation, 'intern')) {
            return 'intern';
        }
        if ($user->isManager() || str_contains($designation, 'manager')) {
            return 'manager';
        }
        if (str_contains($designation, 'team leader') || $designation === 'tl') {
            return 'team leader';
        }
        if (str_contains($designation, 'senior')) {
            return 'senior specialist';
        }
        if (str_contains($designation, 'junior')) {
            return 'junior specialist';
        }

        return $designation === '' ? 'intern' : 'specialist';
    }

    protected function result(bool $eligible, mixed $current, mixed $target, ?int $percentage, string $label, ?string $error = null): array
    {
        return [
            'eligible' => $eligible,
            'current' => $current,
            'target' => $target,
            'percentage' => $percentage,
            'label' => $label,
            'error' => $error,
        ];
    }
}
