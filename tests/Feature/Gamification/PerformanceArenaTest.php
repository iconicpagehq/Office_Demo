<?php

namespace Tests\Feature\Gamification;

use App\Gamification\Achievements\Models\Achievement;
use App\Gamification\Achievements\Models\EmployeeAchievement;
use App\Gamification\Rankings\Models\PerformancePeriod;
use App\Gamification\Rankings\Models\PerformanceRanking;
use App\Gamification\Rankings\Services\PerformanceMetricsService;
use App\Gamification\Recognition\Models\RecognitionAward;
use App\Models\Task;
use App\Models\User;
use Carbon\Carbon;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The Arena is the public face of the ranking engine, so the guarantee it has to hold is
 * the one the plan is built on: a rank shown here comes from a published snapshot and
 * cannot move underneath the person who earned it.
 *
 * React draws the board, the podium and "my standing" from /api/arena, so that payload is
 * the contract being tested.
 */
class PerformanceArenaTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin', 'is_active' => true]
        );

        $this->seed(RolePermissionSeeder::class);
        $this->seed(GamificationSeeder::class);

        $this->employee = User::factory()->create([
            'name' => 'Self Viewer',
            'designation' => 'specialist',
            'department' => 'Development',
        ]);
    }

    public function test_the_arena_needs_a_signed_in_staff_but_no_module_permission(): void
    {
        $this->getJson('/api/arena')->assertUnauthorized();
        $this->getJson('/api/arena/hall-of-fame')->assertUnauthorized();
        $this->assertFalse($this->employee->can('performance_periods.view'));

        $this->actingAs($this->employee)->getJson('/api/arena')->assertOk();
    }

    public function test_an_unpublished_period_is_not_a_leaderboard(): void
    {
        $champion = User::factory()->create(['name' => 'Not Yet Public']);
        $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-09', PerformancePeriod::STATUS_FINALIZED);
        $this->rank($champion, '2026-09', 1, 91.5);

        $response = $this->actingAs($this->employee)->getJson('/api/arena')->assertOk();
        $this->assertNull($response->json('data.period'));
        $this->assertSame([], $response->json('data.rankings'));

        $this->publish('2026-09');

        $published = $this->actingAs($this->employee)->getJson('/api/arena')->assertOk();
        $this->assertSame('2026-09', $published->json('data.period.period_key'));
        $this->assertSame('Not Yet Public', $published->json('data.rankings.0.user.name'));
    }

    public function test_the_board_opens_the_newest_published_snapshot_but_lets_you_go_back(): void
    {
        $older = User::factory()->create(['name' => 'September Champion']);
        $newer = User::factory()->create(['name' => 'October Champion']);

        $old = $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-09', PerformancePeriod::STATUS_PUBLISHED);
        $this->rank($older, '2026-09', 1, 70.0);
        $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-10', PerformancePeriod::STATUS_PUBLISHED);
        $this->rank($newer, '2026-10', 1, 65.0);

        $this->actingAs($this->employee)->getJson('/api/arena')
            ->assertOk()
            ->assertJsonPath('data.rankings.0.user.name', 'October Champion')
            ->assertJsonPath('data.periodOptions.0.period_key', '2026-10');

        $this->actingAs($this->employee)->getJson('/api/arena?period='.$old->id)
            ->assertOk()
            ->assertJsonPath('data.rankings.0.user.name', 'September Champion');

        // A draft period is not offered as a choice, so it cannot be asked for either.
        $draft = $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-11', PerformancePeriod::STATUS_DRAFT);
        $this->actingAs($this->employee)->getJson('/api/arena?period='.$draft->id)
            ->assertOk()
            ->assertJsonPath('data.rankings.0.user.name', 'October Champion');

        $this->assertNotContains('2026-11', array_column($this->arena()->json('data.periodOptions'), 'period_key'));
    }

    public function test_the_top_three_come_back_in_rank_order_for_the_podium(): void
    {
        $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-09', PerformancePeriod::STATUS_PUBLISHED);
        foreach (['Gold Gita', 'Silver Sam', 'Bronze Beena', 'Fourth Feroz'] as $index => $name) {
            $user = User::factory()->create(['name' => $name]);
            $this->rank($user, '2026-09', $index + 1, 90 - ($index * 5));
        }

        $rankings = $this->arena()->json('data.rankings');

        $this->assertCount(4, $rankings);
        $this->assertSame([1, 2, 3, 4], array_column($rankings, 'rank'));
        $this->assertSame('Gold Gita', $rankings[0]['user']['name']);
        // A whole-number score arrives as `75`, not `75.0` — the JSON encoder drops the
        // zero fraction, so read the number rather than its PHP type.
        $this->assertSame(75.0, (float) $rankings[3]['score']);
        // The framed avatar the podium tiles draw comes with the row, so the client never
        // has to ask per person.
        $this->assertIsArray($rankings[0]['frame']);
    }

    public function test_rank_movement_and_score_come_from_the_snapshot_not_live_tasks(): void
    {
        $mover = User::factory()->create(['name' => 'Climbing Chirag']);
        $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-09', PerformancePeriod::STATUS_PUBLISHED);
        $this->rank($mover, '2026-09', 2, 88.0, previous: 5);

        $before = $this->arena()->json('data.rankings.0');
        $this->assertSame(5, $before['previousRank']);
        $this->assertSame(2, $before['rank']);

        // Nine more verified completions inside the same window must not move a published rank.
        for ($i = 0; $i < 9; $i++) {
            Task::query()->create([
                'title' => 'Late work '.$i,
                'assigned_to' => $mover->id,
                'assigned_by' => $this->employee->id,
                'status' => 'completed',
                'priority' => 'medium',
                'completed_at' => Carbon::parse('2026-09-15')->addDays($i),
                'due_date' => Carbon::parse('2026-09-28')->toDateString(),
            ]);
        }

        $this->assertGreaterThan(0, app(PerformanceMetricsService::class)->verifiedTaskMetrics($mover->refresh(), ...$this->window('2026-09'))['verified_task_count']);
        $this->assertSame($before, $this->arena()->json('data.rankings.0'));
    }

    public function test_the_team_filter_narrows_the_board(): void
    {
        $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-09', PerformancePeriod::STATUS_PUBLISHED);
        $dev = User::factory()->create(['name' => 'Dev Dutta', 'department' => 'Development']);
        $design = User::factory()->create(['name' => 'Design Divya', 'department' => 'Design']);
        $this->rank($dev, '2026-09', 1, 80.0);
        $this->rank($design, '2026-09', 2, 70.0);

        $filtered = $this->actingAs($this->employee)->getJson('/api/arena?department=Design')->assertOk();
        $this->assertSame('Design', $filtered->json('data.department'));
        $this->assertSame(['Design Divya'], array_column($filtered->json('data.rankings.*.user'), 'name'));

        // An invented department cannot widen or empty the board.
        $this->actingAs($this->employee)->getJson('/api/arena?department=Marketing')->assertOk()
            ->assertJsonCount(2, 'data.rankings');
    }

    public function test_a_longer_board_does_not_cost_more_queries(): void
    {
        $small = $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-09', PerformancePeriod::STATUS_PUBLISHED);
        for ($i = 0; $i < 3; $i++) {
            $this->rank(User::factory()->create(['department' => 'Development']), '2026-09', $i + 1, 90 - $i);
        }

        $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-10', PerformancePeriod::STATUS_PUBLISHED);
        for ($i = 0; $i < 12; $i++) {
            $this->rank(User::factory()->create(['department' => 'Development']), '2026-10', $i + 1, 90 - $i);
        }

        // Spatie loads the role/permission graph once per request cycle, which is a constant
        // cost but not a zero one — warm it before comparing board sizes.
        $this->arena();
        $this->arena(['period' => $small->id]);

        // Four times the rows, the same number of queries: avatars resolve in one batch and
        // badges in one grouped query.
        $this->assertSame($this->queryCount($small), $this->queryCount(PerformancePeriod::query()->where('period_key', '2026-10')->firstOrFail()));
    }

    public function test_earned_badges_travel_with_the_rank(): void
    {
        $achievement = Achievement::query()->where('is_active', true)->firstOrFail();
        $champion = User::factory()->create(['name' => 'Badged Bhavna']);
        $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-09', PerformancePeriod::STATUS_PUBLISHED);
        $this->rank($champion, '2026-09', 1, 95.0);

        EmployeeAchievement::query()->create([
            'user_id' => $champion->id,
            'achievement_id' => $achievement->id,
            'unlock_key' => 'test:arena:'.$champion->id.':'.$achievement->id,
            'source_type' => 'test',
            'unlocked_at' => now(),
        ]);

        $row = $this->arena()->json('data.rankings.0');
        $this->assertSame('Badged Bhavna', $row['user']['name']);
        $this->assertSame($achievement->name, $row['badges'][0]['name']);
        $this->assertSame($achievement->rarity, $row['badges'][0]['rarity']);
    }

    public function test_my_standing_keeps_the_published_rank_and_the_open_window_apart(): void
    {
        $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-09', PerformancePeriod::STATUS_PUBLISHED);
        $this->rank(User::factory()->create(['name' => 'Ahead Anil']), '2026-09', 1, 90.5);
        $this->rank(User::factory()->create(['name' => 'Ahead Bina']), '2026-09', 2, 72.5);
        $this->rank($this->employee, '2026-09', 3, 61.25);

        $response = $this->arena();
        $this->assertSame(3, $response->json('data.me.rank'));
        $this->assertSame(61.25, $response->json('data.me.score'));
        $this->assertSame([false, false, true], array_column($response->json('data.rankings'), 'isMe'));

        // The open window is a score only: no rank may be implied before a snapshot exists.
        $this->assertArrayNotHasKey('rank', $response->json('data.provisional'));
        $this->assertIsArray($response->json('data.provisional'));
    }

    public function test_an_unranked_viewer_is_told_why_instead_of_being_shown_a_zero(): void
    {
        $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-09', PerformancePeriod::STATUS_PUBLISHED);
        $this->rank(User::factory()->create(['name' => 'Someone Else']), '2026-09', 1, 77.5);

        $response = $this->arena();
        $this->assertNull($response->json('data.me.rank'));
        $this->assertStringContainsString('verified task', (string) $response->json('data.me.note'));
    }

    public function test_the_payload_reports_the_snapshot_rules_and_the_recognition_feed(): void
    {
        $period = $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-09', PerformancePeriod::STATUS_PUBLISHED);
        $first = User::factory()->create(['name' => 'Alpha One']);
        $this->rank($first, '2026-09', 1, 77.5);
        $this->rank($this->employee, '2026-09', 2, 60.0);
        $this->team('2026-09', 'Development', 1, 120.0);

        RecognitionAward::query()->create([
            'award_key' => 'recognition:arena:2026-09:'.$first->id,
            'user_id' => $first->id,
            'type' => RecognitionAward::TYPE_MONTHLY_CHAMPION,
            'period_id' => $period->id,
            'status' => RecognitionAward::STATUS_AWARDED,
            'reason' => 'Published as the monthly champion.',
            'awarded_at' => now(),
            'expires_at' => now()->addDays(31),
        ]);

        $response = $this->arena();
        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.type', 'monthly')
            ->assertJsonPath('data.period.period_key', '2026-09')
            ->assertJsonPath('data.period.rules_version', 3)
            ->assertJsonPath('data.rankings.0.user.name', 'Alpha One')
            ->assertJsonPath('data.rankings.0.score', 77.5)
            ->assertJsonPath('data.rankings.0.verified', 3)
            ->assertJsonPath('data.teams.0.scope', 'Development')
            ->assertJsonPath('data.feed.0.type', RecognitionAward::TYPE_MONTHLY_CHAMPION)
            ->assertJsonPath('data.me.rank', 2);

        $feed = $response->json('data.feed.0');
        $this->assertSame('Alpha One', $feed['user']['name']);
        $this->assertIsArray($feed['frame']);
    }

    public function test_the_hall_of_fame_only_honours_published_champions(): void
    {
        $this->actingAs($this->employee)->getJson('/api/arena/hall-of-fame')
            ->assertOk()
            ->assertJsonPath('data.periods', [])
            ->assertJsonPath('data.mostWins', []);

        $drafted = User::factory()->create(['name' => 'Draft Only Dev']);
        $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-08', PerformancePeriod::STATUS_FINALIZED);
        $this->rank($drafted, '2026-08', 1, 99.0);

        $published = User::factory()->create(['name' => 'Published Priya', 'department' => 'Design']);
        $this->period(PerformancePeriod::TYPE_MONTHLY, '2026-09', PerformancePeriod::STATUS_PUBLISHED);
        $this->rank($published, '2026-09', 1, 84.0);
        $this->team('2026-09', 'Design', 1, 120.0);

        $response = $this->actingAs($this->employee)->getJson('/api/arena/hall-of-fame')->assertOk();

        $this->assertSame(['2026-09'], array_column($response->json('data.periods'), 'periodKey'));
        $this->assertSame('Published Priya', $response->json('data.periods.0.champion.name'));
        $this->assertSame(84.0, (float) $response->json('data.periods.0.champion.score'));
        $this->assertSame('Design', $response->json('data.periods.0.team'));
        $this->assertIsArray($response->json('data.periods.0.champion.frame'));
        $this->assertSame('Published Priya', $response->json('data.mostWins.0.name'));
    }

    /**
     * @param  array<string, mixed>  $query
     */
    private function arena(array $query = []): TestResponse
    {
        return $this->actingAs($this->employee)
            ->getJson('/api/arena?'.http_build_query($query))
            ->assertOk();
    }

    private function queryCount(PerformancePeriod $period): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->arena(['period' => $period->id]);
        $used = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $used;
    }

    private function period(string $type, string $key, string $status): PerformancePeriod
    {
        $ends = Carbon::parse($key.'-01')->endOfMonth();

        return PerformancePeriod::query()->create([
            'type' => $type,
            'period_key' => $key,
            'starts_at' => $ends->copy()->startOfMonth(),
            'ends_at' => $ends,
            'status' => $status,
            'rules_version' => 3,
            'minimum_verified_tasks' => 1,
            'finalized_at' => $status === PerformancePeriod::STATUS_DRAFT ? null : $ends->copy()->addDays(2),
            'published_at' => $status === PerformancePeriod::STATUS_PUBLISHED ? $ends->copy()->addDays(3) : null,
        ]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    private function window(string $key): array
    {
        $ends = Carbon::parse($key.'-01')->endOfMonth();

        return [$ends->copy()->startOfMonth(), $ends];
    }

    private function publish(string $key): void
    {
        PerformancePeriod::query()->where('period_key', $key)->update([
            'status' => PerformancePeriod::STATUS_PUBLISHED,
            'published_at' => now(),
        ]);
    }

    private function rank(User $user, string $key, int $rank, float $score, ?int $previous = null): PerformanceRanking
    {
        $period = PerformancePeriod::query()->where('period_key', $key)->firstOrFail();

        return PerformanceRanking::query()->create([
            'period_id' => $period->id,
            'scope_type' => PerformanceRanking::SCOPE_USER,
            'scope_key' => (string) $user->id,
            'user_id' => $user->id,
            'metrics' => [
                'verified_task_count' => $rank * 3,
                'on_time_completion_rate' => 92.0,
                'quality_approval_count' => $rank,
            ],
            'score' => $score,
            'rank' => $rank,
            'previous_rank' => $previous,
            'has_data' => true,
            'ranking_key' => "period:{$period->id}:user:{$user->id}",
        ]);
    }

    private function team(string $key, string $department, int $rank, float $score): PerformanceRanking
    {
        $period = PerformancePeriod::query()->where('period_key', $key)->firstOrFail();

        return PerformanceRanking::query()->create([
            'period_id' => $period->id,
            'scope_type' => PerformanceRanking::SCOPE_DEPARTMENT,
            'scope_key' => $department,
            'metrics' => ['member_count' => 4, 'verified_task_count' => 21],
            'score' => $score,
            'rank' => $rank,
            'has_data' => true,
            'ranking_key' => "period:{$period->id}:department:{$department}",
        ]);
    }
}
