<?php

namespace App\Gamification\Recognition\Services;

use App\Gamification\Events\RecognitionAwarded;
use App\Gamification\Frames\Models\AvatarFrame;
use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use App\Gamification\Frames\Services\FrameCriteriaEvaluator;
use App\Gamification\Frames\Services\FrameUnlockEngine;
use App\Gamification\Rankings\Models\PerformancePeriod;
use App\Gamification\Rankings\Models\PerformanceRanking;
use App\Gamification\Recognition\Models\RecognitionAward;
use App\Models\User;
use App\Rbac\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class RecognitionAwardService
{
    public function __construct(
        private readonly FrameUnlockEngine $frames,
        private readonly FrameCriteriaEvaluator $criteria,
    ) {
    }

    public function recommend(User $actor, User $subject, string $type, string $reason, array $attributes = []): RecognitionAward
    {
        $this->assertType($type);
        $this->assertCanRecommend($actor, $subject);
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages(['reason' => 'A recommendation reason is required.']);
        }

        $award = RecognitionAward::query()->create([
            'award_key' => 'recommendation:' . (string) \Illuminate\Support\Str::uuid(),
            'user_id' => $subject->id,
            'type' => $type,
            'period_id' => $attributes['period_id'] ?? null,
            'rank' => $attributes['rank'] ?? null,
            'status' => RecognitionAward::STATUS_RECOMMENDED,
            'recommended_by' => $actor->id,
            'recommended_at' => now(),
            'reason' => $reason,
            'metadata' => $attributes['metadata'] ?? null,
        ]);

        AuditLogger::record('recognition.recommended', 'gamification.recognition', $award->id, null, [
            'user_id' => $subject->id,
            'type' => $type,
            'reason' => $reason,
        ], $actor->id);

        return $award;
    }

    public function approve(RecognitionAward $award, User $actor): RecognitionAward
    {
        $this->assertCanManage($actor);
        if ($award->status !== RecognitionAward::STATUS_RECOMMENDED) {
            throw ValidationException::withMessages(['award' => 'Only pending recommendations can be approved.']);
        }
        if ((int) $award->recommended_by === (int) $actor->id) {
            throw ValidationException::withMessages(['award' => 'You cannot approve your own recognition recommendation.']);
        }

        $award->update([
            'status' => RecognitionAward::STATUS_APPROVED,
            'approved_by' => $actor->id,
            'approved_at' => now(),
        ]);

        AuditLogger::record('recognition.approved', 'gamification.recognition', $award->id, [
            'status' => RecognitionAward::STATUS_RECOMMENDED,
        ], [
            'status' => RecognitionAward::STATUS_APPROVED,
        ], $actor->id);

        return $award;
    }

    public function reject(RecognitionAward $award, User $actor, string $reason): RecognitionAward
    {
        $this->assertCanManage($actor);
        if ($award->status !== RecognitionAward::STATUS_RECOMMENDED) {
            throw ValidationException::withMessages(['award' => 'Only pending recommendations can be rejected.']);
        }
        if ((int) $award->recommended_by === (int) $actor->id) {
            throw ValidationException::withMessages(['award' => 'You cannot reject your own recognition recommendation.']);
        }

        $award->update([
            'status' => RecognitionAward::STATUS_REJECTED,
            'approved_by' => $actor->id,
            'approved_at' => now(),
            'metadata' => array_merge((array) $award->metadata, ['rejection_reason' => $reason]),
        ]);

        AuditLogger::record('recognition.rejected', 'gamification.recognition', $award->id, [
            'status' => RecognitionAward::STATUS_RECOMMENDED,
        ], [
            'status' => RecognitionAward::STATUS_REJECTED,
            'reason' => $reason,
        ], $actor->id);

        return $award;
    }

    public function award(RecognitionAward $award, User $actor): RecognitionAward
    {
        $this->assertCanManage($actor);
        if ($award->status !== RecognitionAward::STATUS_APPROVED) {
            throw ValidationException::withMessages(['award' => 'Only an approved recommendation can be awarded.']);
        }
        if ((int) $award->recommended_by === (int) $actor->id) {
            throw ValidationException::withMessages(['award' => 'You cannot award your own recognition recommendation.']);
        }

        return DB::transaction(function () use ($award, $actor) {
            $locked = RecognitionAward::query()->whereKey($award->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== RecognitionAward::STATUS_APPROVED) {
                throw ValidationException::withMessages(['award' => 'Only an approved recommendation can be awarded.']);
            }

            $config = $this->recognitionConfig($locked->type);
            $startsAt = $locked->starts_at ?? now();
            $expiresAt = $locked->expires_at ?? $startsAt->copy()->addDays($config['days']);
            $locked->update([
                'status' => RecognitionAward::STATUS_AWARDED,
                'awarded_by' => $actor->id,
                'awarded_at' => now(),
                'starts_at' => $startsAt,
                'expires_at' => $expiresAt,
            ]);

            $frame = AvatarFrame::query()->where('slug', $config['frame'])->firstOrFail();
            $this->frames->grant($locked->user, $frame, [
                'source_type' => 'recognition_award',
                'source_id' => (string) $locked->id,
                'trigger_type' => 'recognition',
                'trigger_reference' => (string) $locked->id,
                'expires_at' => $expiresAt,
                'reason' => $locked->reason,
                'metadata' => ['recognition_type' => $locked->type, 'award_id' => $locked->id],
                'actor' => $actor,
                'allow_restore' => true,
            ]);

            AuditLogger::record('recognition.awarded', 'gamification.recognition', $locked->id, [
                'status' => RecognitionAward::STATUS_APPROVED,
            ], [
                'status' => RecognitionAward::STATUS_AWARDED,
                'expires_at' => $expiresAt->toDateTimeString(),
            ], $actor->id);
            DB::afterCommit(fn () => event(new RecognitionAwarded($locked)));

            return $locked;
        });
    }

    public function revoke(RecognitionAward $award, User $actor, string $reason): RecognitionAward
    {
        $this->assertCanManage($actor);
        if (! in_array($award->status, [RecognitionAward::STATUS_APPROVED, RecognitionAward::STATUS_AWARDED], true)) {
            throw ValidationException::withMessages(['award' => 'Only approved or awarded recognition can be revoked.']);
        }

        $previousStatus = $award->status;
        DB::transaction(function () use ($award, $actor, $reason) {
            $award->update([
                'status' => RecognitionAward::STATUS_REVOKED,
                'revoked_at' => now(),
                'revocation_reason' => $reason,
            ]);

            EmployeeUnlockedFrame::query()
                ->where('user_id', $award->user_id)
                ->where('source_type', 'recognition_award')
                ->where('source_id', (string) $award->id)
                ->active()
                ->get()
                ->each(fn (EmployeeUnlockedFrame $unlock) => $this->frames->revoke($unlock, $actor, $reason));
        });

        AuditLogger::record('recognition.revoked', 'gamification.recognition', $award->id, [
            'status' => $previousStatus,
        ], [
            'status' => RecognitionAward::STATUS_REVOKED,
            'reason' => $reason,
        ], $actor->id);

        return $award;
    }

    public function generateForPeriod(PerformancePeriod $period, ?User $actor = null): Collection
    {
        if ($period->status !== PerformancePeriod::STATUS_PUBLISHED) {
            throw ValidationException::withMessages(['period' => 'Recognition can be generated only from a published period.']);
        }

        $generated = collect();
        $userRankings = $period->rankings()
            ->where('scope_type', PerformanceRanking::SCOPE_USER)
            ->with('user')
            ->orderBy('rank')
            ->get();

        foreach ($userRankings as $ranking) {
            if ($ranking->rank === 1) {
                $type = match ($period->type) {
                    PerformancePeriod::TYPE_MONTHLY => RecognitionAward::TYPE_MONTHLY_CHAMPION,
                    PerformancePeriod::TYPE_QUARTERLY => RecognitionAward::TYPE_QUARTERLY_CHAMPION,
                    PerformancePeriod::TYPE_YEARLY => RecognitionAward::TYPE_EMPLOYEE_OF_YEAR,
                };
                $generated->push($this->automatedAward($period, $ranking, $type, $actor));
            }

            if (in_array($period->type, [PerformancePeriod::TYPE_MONTHLY, PerformancePeriod::TYPE_QUARTERLY, PerformancePeriod::TYPE_YEARLY], true) && $ranking->rank <= 3) {
                $generated->push($this->automatedAward($period, $ranking, RecognitionAward::TYPE_TOP_3, $actor));
            }
        }

        if ($period->type === PerformancePeriod::TYPE_MONTHLY) {
            foreach ($this->risingStars($userRankings) as $ranking) {
                $generated->push($this->automatedAward($period, $ranking, RecognitionAward::TYPE_RISING_STAR, $actor));
            }
        }

        $winningDepartment = $period->rankings()
            ->where('scope_type', PerformanceRanking::SCOPE_DEPARTMENT)
            ->orderBy('rank')
            ->first();
        if ($winningDepartment) {
            foreach ((array) ($winningDepartment->metrics['member_ids'] ?? []) as $userId) {
                $ranking = $userRankings->firstWhere('user_id', (int) $userId);
                if ($ranking) {
                    $generated->push($this->automatedAward($period, $ranking, RecognitionAward::TYPE_TEAM_CHAMPION, $actor));
                }
            }
        }

        return $generated;
    }

    protected function automatedAward(
        PerformancePeriod $period,
        PerformanceRanking $ranking,
        string $type,
        ?User $actor,
    ): RecognitionAward {
        $this->assertType($type);
        $config = $this->recognitionConfig($type);
        $key = "period:{$period->id}:{$type}:user:{$ranking->user_id}:rank:{$ranking->rank}";
        $existing = RecognitionAward::query()->where('award_key', $key)->first();
        if ($existing) {
            return $existing;
        }

        $startsAt = now();
        $award = RecognitionAward::query()->create([
            'award_key' => $key,
            'user_id' => $ranking->user_id,
            'type' => $type,
            'period_id' => $period->id,
            'rank' => $ranking->rank,
            'status' => RecognitionAward::STATUS_AWARDED,
            'approved_by' => $actor?->id,
            'approved_at' => now(),
            'awarded_by' => $actor?->id,
            'awarded_at' => now(),
            'reason' => "Rank #{$ranking->rank} in finalized {$period->period_key} performance rankings.",
            'source_type' => 'performance_period',
            'source_id' => (string) $period->id,
            'starts_at' => $startsAt,
            'expires_at' => $startsAt->copy()->addDays($config['days']),
            'metadata' => ['score' => $ranking->score, 'period_key' => $period->period_key],
        ]);

        $frame = AvatarFrame::query()->where('slug', $config['frame'])->firstOrFail();
        $this->frames->grant($award->user, $frame, [
            'source_type' => 'recognition_award',
            'source_id' => (string) $award->id,
            'trigger_type' => 'recognition',
            'trigger_reference' => (string) $award->id,
            'expires_at' => $award->expires_at,
            'reason' => $award->reason,
            'metadata' => ['recognition_type' => $type, 'award_id' => $award->id],
            'actor' => $actor,
        ]);

        AuditLogger::record('recognition.automated_award', 'gamification.recognition', $award->id, null, [
            'user_id' => $award->user_id,
            'type' => $type,
            'period_id' => $period->id,
            'rank' => $ranking->rank,
        ], $actor?->id);
        DB::afterCommit(fn () => event(new RecognitionAwarded($award)));

        return $award;
    }

    protected function risingStars(Collection $rankings): Collection
    {
        $groups = ['employee' => collect(), 'intern' => collect()];

        foreach ($rankings as $ranking) {
            if ($ranking->previous_rank === null || $ranking->previous_rank <= $ranking->rank) {
                continue;
            }

            $level = $this->criteria->careerLevel($ranking->user);
            $group = $level === 'intern' ? 'intern' : 'employee';
            $groups[$group]->push($ranking);
        }

        return collect(['employee', 'intern'])
            ->map(fn (string $group) => $groups[$group]
                ->sortByDesc(fn (PerformanceRanking $ranking) => $ranking->previous_rank - $ranking->rank)
                ->sortBy('rank')
                ->first())
            ->filter()
            ->values();
    }

    protected function assertCanRecommend(User $actor, User $subject): void
    {
        if ($actor->isAdmin() || $actor->can('recognitions.recommend')) {
            if (! $actor->isAdmin() && (int) $actor->id === (int) $subject->id) {
                throw new AuthorizationException('You cannot recommend yourself for recognition.');
            }
            if (! $actor->isAdmin() && ! $actor->isManager()) {
                throw new AuthorizationException('Only managers may recommend employee recognition.');
            }
            if (! $actor->isAdmin()
                && (int) $subject->manager_id !== (int) $actor->id
                && strtolower((string) $subject->department) !== strtolower((string) $actor->department)) {
                throw new AuthorizationException('You may recommend recognition only for your team.');
            }

            return;
        }

        throw new AuthorizationException('This action requires the recognitions.recommend permission.');
    }

    protected function assertCanManage(User $actor): void
    {
        if (! $actor->isAdmin() && ! $actor->can('recognitions.manage')) {
            throw new AuthorizationException('This action requires the recognitions.manage permission.');
        }
    }

    protected function assertType(string $type): void
    {
        if (! isset(config('gamification.recognition_frames')[$type])) {
            throw ValidationException::withMessages(['type' => 'The selected recognition type is invalid.']);
        }
    }

    protected function recognitionConfig(string $type): array
    {
        $this->assertType($type);

        return config("gamification.recognition_frames.{$type}");
    }
}
