<?php

namespace App\Gamification\Rankings\Services;

use App\Gamification\Rankings\Models\PerformancePeriod;
use App\Gamification\Rankings\Models\PerformanceRanking;
use App\Models\User;
use App\Rbac\AuditLogger;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PerformancePeriodFinalizer
{
    public function __construct(private readonly PerformanceMetricsService $metrics)
    {
    }

    public function periodFor(string $type, CarbonInterface|string|null $date = null, bool $create = true): PerformancePeriod
    {
        $type = strtolower($type);
        if (! in_array($type, [PerformancePeriod::TYPE_MONTHLY, PerformancePeriod::TYPE_QUARTERLY, PerformancePeriod::TYPE_YEARLY], true)) {
            throw ValidationException::withMessages(['type' => 'Period type must be monthly, quarterly or yearly.']);
        }

        $anchor = $date ? Carbon::parse($date) : now();
        [$startsAt, $endsAt, $key] = match ($type) {
            PerformancePeriod::TYPE_MONTHLY => [$anchor->copy()->startOfMonth(), $anchor->copy()->endOfMonth()->endOfDay(), $anchor->format('Y-m')],
            PerformancePeriod::TYPE_QUARTERLY => [$anchor->copy()->startOfQuarter(), $anchor->copy()->endOfQuarter()->endOfDay(), $anchor->format('Y') . '-Q' . $anchor->quarter],
            PerformancePeriod::TYPE_YEARLY => [$anchor->copy()->startOfYear(), $anchor->copy()->endOfYear()->endOfDay(), $anchor->format('Y')],
        };

        if ($create) {
            return PerformancePeriod::query()->firstOrCreate(
                ['period_key' => $key],
                [
                    'type' => $type,
                    'starts_at' => $startsAt,
                    'ends_at' => $endsAt,
                    'status' => PerformancePeriod::STATUS_DRAFT,
                    'rules_version' => 1,
                    'minimum_verified_tasks' => (int) config('gamification.ranking.minimum_verified_tasks', 1),
                ]
            );
        }

        return new PerformancePeriod([
            'type' => $type,
            'period_key' => $key,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'status' => PerformancePeriod::STATUS_DRAFT,
            'rules_version' => 1,
            'minimum_verified_tasks' => (int) config('gamification.ranking.minimum_verified_tasks', 1),
        ]);
    }

    public function finalize(PerformancePeriod $period, ?User $actor = null, bool $dryRun = false): Collection|array
    {
        if ($period->ends_at->isFuture()) {
            throw ValidationException::withMessages(['period' => 'A performance period cannot be finalized before it ends.']);
        }

        if (in_array($period->status, [PerformancePeriod::STATUS_FINALIZED, PerformancePeriod::STATUS_PUBLISHED], true)) {
            if ($dryRun) {
                return $period->rankings()->with('user')->get();
            }

            throw ValidationException::withMessages(['period' => 'This performance period has already been finalized.']);
        }

        $snapshot = $this->buildSnapshot($period);

        if ($dryRun) {
            return $snapshot;
        }

        DB::transaction(function () use ($period, $actor, $snapshot) {
            $locked = PerformancePeriod::query()->whereKey($period->id)->lockForUpdate()->firstOrFail();
            if (in_array($locked->status, [PerformancePeriod::STATUS_FINALIZED, PerformancePeriod::STATUS_PUBLISHED], true)) {
                throw ValidationException::withMessages(['period' => 'This performance period has already been finalized.']);
            }

            $locked->rankings()->delete();
            foreach ($snapshot as $row) {
                $locked->rankings()->create($row);
            }

            $locked->update([
                'status' => PerformancePeriod::STATUS_FINALIZED,
                'finalized_at' => now(),
                'finalized_by' => $actor?->id,
                'rules_version' => $locked->rules_version,
            ]);
        });

        AuditLogger::record('period.finalized', 'gamification.periods', $period->id, null, [
            'period_key' => $period->period_key,
            'ranking_count' => count($snapshot),
            'dry_run' => false,
        ], $actor?->id);

        return $period->rankings()->with('user')->get();
    }

    public function publish(PerformancePeriod $period, User $actor): PerformancePeriod
    {
        if ($period->status !== PerformancePeriod::STATUS_FINALIZED) {
            throw ValidationException::withMessages(['period' => 'Only a finalized period can be published.']);
        }

        $period->update([
            'status' => PerformancePeriod::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);

        AuditLogger::record('period.published', 'gamification.periods', $period->id, [
            'status' => PerformancePeriod::STATUS_FINALIZED,
        ], [
            'status' => PerformancePeriod::STATUS_PUBLISHED,
            'published_at' => now()->toDateTimeString(),
        ], $actor->id);
        DB::afterCommit(fn () => event(new \App\Gamification\Events\PerformancePeriodPublished($period)));

        return $period;
    }

    public function finalizeAndPublish(PerformancePeriod $period, User $actor): PerformancePeriod
    {
        $this->finalize($period, $actor);
        $period->refresh();

        return $this->publish($period, $actor);
    }

    public function correct(PerformancePeriod $period, User $actor): PerformancePeriod
    {
        return DB::transaction(function () use ($period, $actor) {
            $period->update(['status' => PerformancePeriod::STATUS_CORRECTED]);
            $key = substr($period->period_key . '-v' . ($period->rules_version + 1), 0, 20);
            $corrected = PerformancePeriod::query()->create([
                'type' => $period->type,
                'period_key' => $key,
                'starts_at' => $period->starts_at,
                'ends_at' => $period->ends_at,
                'status' => PerformancePeriod::STATUS_DRAFT,
                'rules_version' => $period->rules_version + 1,
                'minimum_verified_tasks' => $period->minimum_verified_tasks,
            ]);

            AuditLogger::record('period.correction_created', 'gamification.periods', $corrected->id, [
                'original_period_id' => $period->id,
            ], [
                'period_key' => $corrected->period_key,
                'rules_version' => $corrected->rules_version,
            ], $actor->id);

            return $corrected;
        });
    }

    public function latestPublished(string $type): ?PerformancePeriod
    {
        return PerformancePeriod::query()
            ->where('type', $type)
            ->where('status', PerformancePeriod::STATUS_PUBLISHED)
            ->orderByDesc('ends_at')
            ->first();
    }

    public function latestDueMonthlyPeriod(): ?PerformancePeriod
    {
        return $this->duePeriod(PerformancePeriod::TYPE_MONTHLY);
    }

    public function duePeriod(string $type): ?PerformancePeriod
    {
        $graceDays = (int) config('gamification.ranking.grace_days', 2);
        $anchor = now()->subDays($graceDays + 1);
        $period = $this->periodFor($type, $anchor);

        return $period->ends_at->lte(now()->subDays($graceDays)) ? $period : null;
    }

    protected function buildSnapshot(PerformancePeriod $period): array
    {
        $users = User::query()->active()->with('roles')->get()
            ->filter(function (User $user) {
                return ! $user->isAdmin()
                    && ! $user->isClientReportingUser()
                    && ($user->designation || $user->roles->isNotEmpty());
            });
        $userRows = [];
        $departmentTasks = [];
        $departmentMembers = [];

        foreach ($users as $user) {
            $tasks = $this->metrics->tasksForUser($user, $period->starts_at, $period->ends_at);
            $metrics = $this->metrics->calculateMetricsForTasks($tasks, $period->starts_at, $period->ends_at);
            $verified = $this->metrics->verifiedTaskMetrics($user, $period->starts_at, $period->ends_at);

            if (! $metrics['has_data'] || $verified['verified_task_count'] < $period->minimum_verified_tasks) {
                continue;
            }

            $summary = array_merge($metrics['summary'], $verified, [
                'collaboration_task_count' => $this->metrics->verifiedCollaborationTaskCount($user),
            ]);
            $userRows[] = [
                'scope_type' => PerformanceRanking::SCOPE_USER,
                'scope_key' => (string) $user->id,
                'user_id' => $user->id,
                'metrics' => $summary,
                'score' => $summary['performance_score'],
                'has_data' => true,
            ];

            $department = strtolower(trim((string) $user->department)) ?: 'general';
            $departmentTasks[$department] = ($departmentTasks[$department] ?? collect())
                ->concat($tasks)
                ->unique('id')
                ->values();
            $departmentMembers[$department][] = $user->id;
        }

        usort($userRows, fn (array $a, array $b) => $this->compareRows($a, $b));
        foreach ($userRows as $index => &$row) {
            $row['rank'] = $index + 1;
            $row['previous_rank'] = $this->previousRank($period, $row['scope_type'], $row['scope_key']);
            $row['ranking_key'] = "period:{$period->id}:user:{$row['scope_key']}";
        }
        unset($row);

        $departmentRows = [];
        foreach ($departmentTasks as $department => $tasks) {
            $metrics = $this->metrics->calculateMetricsForTasks($tasks, $period->starts_at, $period->ends_at);
            $summary = array_merge($metrics['summary'], [
                'member_count' => count($departmentMembers[$department]),
                'member_ids' => $departmentMembers[$department],
            ]);
            $departmentRows[] = [
                'scope_type' => PerformanceRanking::SCOPE_DEPARTMENT,
                'scope_key' => $department,
                'user_id' => null,
                'metrics' => $summary,
                'score' => $summary['performance_score'],
                'has_data' => true,
            ];
        }

        usort($departmentRows, fn (array $a, array $b) => $this->compareRows($a, $b));
        foreach ($departmentRows as $index => &$row) {
            $row['rank'] = $index + 1;
            $row['previous_rank'] = $this->previousRank($period, $row['scope_type'], $row['scope_key']);
            $row['ranking_key'] = "period:{$period->id}:department:{$row['scope_key']}";
        }
        unset($row);

        return array_merge($userRows, $departmentRows);
    }

    protected function compareRows(array $a, array $b): int
    {
        return ($b['score'] <=> $a['score'])
            ?: ($b['metrics']['completed_tasks'] <=> $a['metrics']['completed_tasks'])
            ?: ($b['metrics']['on_time_rate'] <=> $a['metrics']['on_time_rate'])
            ?: (($b['metrics']['quality_approval_rate'] ?? 0) <=> ($a['metrics']['quality_approval_rate'] ?? 0))
            ?: ((int) ($a['user_id'] ?? 0) <=> (int) ($b['user_id'] ?? 0))
            ?: ($a['scope_key'] <=> $b['scope_key']);
    }

    protected function previousRank(PerformancePeriod $period, string $scopeType, string $scopeKey): ?int
    {
        $previousPeriodIds = PerformancePeriod::query()
            ->where('id', '!=', $period->id)
            ->where('type', $period->type)
            ->where('ends_at', '<=', $period->starts_at)
            ->where('status', PerformancePeriod::STATUS_PUBLISHED)
            ->orderByDesc('ends_at')
            ->pluck('id');

        $ranking = PerformanceRanking::query()
            ->whereIn('period_id', $previousPeriodIds)
            ->where('scope_type', $scopeType)
            ->where('scope_key', $scopeKey)
            ->orderByDesc('period_id')
            ->first();

        return $ranking?->rank;
    }
}
