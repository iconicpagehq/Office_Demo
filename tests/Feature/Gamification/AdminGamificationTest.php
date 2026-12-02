<?php

namespace Tests\Feature\Gamification;

use App\Gamification\Frames\Models\AvatarFrame;
use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use App\Gamification\Frames\Services\FrameDisplayResolver;
use App\Gamification\Frames\Services\FrameEquipmentService;
use App\Gamification\Frames\Services\FrameUnlockEngine;
use App\Gamification\Rankings\Models\PerformancePeriod;
use App\Gamification\Rankings\Models\PerformanceRanking;
use App\Gamification\Rankings\Services\PerformancePeriodFinalizer;
use App\Gamification\Recognition\Models\RecognitionAward;
use App\Gamification\Recognition\Services\RecognitionAwardService;
use App\Models\User;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The admin half of gamification: a frame row changes every employee's avatar and a
 * published period is what awards are issued from, so the guard rails matter more than
 * the happy path.
 *
 * React drives these screens through /api/admin/gamification, which reuses the same
 * controllers — so a permission, validation or audit rule that slips here is visible to
 * an admin the moment they click.
 */
class AdminGamificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $secondAdmin;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            [
                'name' => 'Admin',
                'password' => bcrypt('password'),
                'role' => 'admin',
                'is_active' => true,
            ]
        );
        $this->admin->forceFill(['is_active' => true])->save();

        $this->seed(RolePermissionSeeder::class);
        $this->seed(GamificationSeeder::class);

        // A second admin, because the recognition service refuses self-approval.
        $this->secondAdmin = User::factory()->admin()->create(['name' => 'Second Admin']);

        $this->employee = User::factory()->create([
            'designation' => 'senior specialist',
            'department' => 'Development',
        ]);
    }

    /** What the employee's own collection says about one frame. */
    private function frameStatusInCollection(string $slug): ?string
    {
        $groups = $this->actingAs($this->employee)->getJson('/api/profile/frames')->assertOk()->json('data.groups');

        return collect($groups)->flatMap(fn (array $group) => $group['frames'])->firstWhere('slug', $slug)['status'] ?? null;
    }

    public function test_an_employee_cannot_reach_any_admin_gamification_endpoint(): void
    {
        foreach ([
            '/api/admin/gamification/frames',
            '/api/admin/gamification/frames/options',
            '/api/admin/gamification/periods',
            '/api/admin/gamification/recognitions',
        ] as $uri) {
            $this->actingAs($this->employee)->getJson($uri)->assertForbidden();
        }

        $frame = AvatarFrame::query()->where('slug', 'iron')->firstOrFail();
        $this->actingAs($this->employee)->postJson('/api/admin/gamification/frames/'.$frame->id.'/toggle')->assertForbidden();
        $this->assertTrue((bool) $frame->refresh()->is_active);
    }

    public function test_the_frames_endpoint_lists_the_seeded_catalogue_with_owner_counts(): void
    {
        $grants = ['career-senior-specialist' => 'Verified promotion.', 'bronze' => 'Early adopter bonus.'];

        foreach ($grants as $slug => $reason) {
            app(FrameUnlockEngine::class)->grant(
                $this->employee,
                AvatarFrame::query()->where('slug', $slug)->firstOrFail(),
                [
                    'source_type' => 'manual_admin',
                    'trigger_type' => 'manual_admin',
                    'trigger_reference' => (string) $this->admin->id,
                    'reason' => $reason,
                    'actor' => $this->admin,
                ]
            );
        }

        $response = $this->actingAs($this->admin)->getJson('/api/admin/gamification/frames')->assertOk();

        $career = collect($response->json('data.frames'))->firstWhere('slug', 'career-senior-specialist');
        $this->assertSame(1, $career['activeOwnersCount']);
        $this->assertSame('career', $career['preview']['preset']);
        // The header tile counts people, not rows: an employee who owns three frames is one owner.
        $this->assertSame(
            EmployeeUnlockedFrame::query()->whereNull('revoked_at')->distinct('user_id')->count('user_id'),
            $response->json('data.totals.owners')
        );
        $this->assertGreaterThan(
            $response->json('data.totals.owners'),
            EmployeeUnlockedFrame::query()->whereNull('revoked_at')->count(),
            'Every fixture owns a single frame, so the equality above would pass for a row count too.'
        );

        // The search box filters server-side, and a slug match counts as much as a name.
        $this->actingAs($this->admin)->getJson('/api/admin/gamification/frames?q=monthly-champion')
            ->assertOk()
            ->assertJsonPath('data.frames.0.slug', 'recognition-monthly-champion')
            ->assertJsonCount(1, 'data.frames');
    }

    public function test_the_options_endpoint_only_offers_values_the_engine_accepts(): void
    {
        $data = $this->actingAs($this->admin)->getJson('/api/admin/gamification/frames/options')
            ->assertOk()
            ->json('data');

        // Rarity, category and visibility arrive as slug => label maps because the form
        // posts the key and displays the label; effects are a plain allowlist.
        $this->assertSame('Platinum', $data['rarities']['platinum'] ?? null);
        $this->assertArrayHasKey('recognition', $data['categories']);
        $this->assertArrayHasKey('owner_only', $data['visibilities']);
        $this->assertEqualsCanonicalizing(
            array_values((array) config('gamification.effects', [])),
            $data['effects']
        );
        $this->assertArrayHasKey('career', $data['presets']);
        $this->assertSame('#E5B84C', $data['rarityColors']['gold'] ?? null);
        $this->assertContains('verified_task_count', $data['criteriaTypes']);
    }

    public function test_an_admin_can_create_a_frame_and_the_criteria_are_stored_as_structured_rules(): void
    {
        $payload = [
            'name' => 'Quarterly Ops MVP',
            'slug' => 'quarterly-ops-mvp',
            'description' => "Hand-picked for the quarter's operations MVP.",
            'rarity' => 'platinum',
            'category' => 'event',
            'visual_preset' => 'event',
            'color_primary' => '#1E90FF',
            'color_secondary' => '#002e79',
            'color_glow' => '#1E90FF',
            'effects' => ['glow', 'shimmer'],
            'unlock_type' => 'criteria',
            'unlock_conditions' => json_encode(['all' => [
                ['type' => 'verified_task_count', 'count' => 25],
                ['type' => 'on_time_completion_rate', 'min' => 90],
            ]]),
            'rules_version' => 1,
            'visibility' => 'public',
            'is_permanent' => '1',
            'is_active' => '1',
            'sort_order' => 150,
        ];

        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/frames', $payload)
            ->assertOk()
            ->assertJsonPath('frame.slug', 'quarterly-ops-mvp');

        $frame = AvatarFrame::query()->where('slug', 'quarterly-ops-mvp')->firstOrFail();
        $this->assertSame('platinum', $frame->rarity);
        $this->assertSame(['glow', 'shimmer'], $frame->effect_config);
        $this->assertSame(2, count($frame->unlock_conditions['all']));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'frame.created',
            'module' => 'gamification.frames',
            'record_id' => $frame->id,
            'user_id' => $this->admin->id,
        ]);
    }

    public function test_a_frame_is_rejected_when_the_criteria_or_colours_are_not_usable(): void
    {
        $base = [
            'name' => 'Broken',
            'slug' => 'broken-frame',
            'rarity' => 'gold',
            'category' => 'event',
            'visual_preset' => 'event',
            'unlock_type' => 'criteria',
            'rules_version' => 1,
            'visibility' => 'public',
            'unlock_conditions' => json_encode(['type' => 'verified_task_count', 'count' => 5]),
        ];

        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/frames', $base + ['color_primary' => 'url(#x); body{color:red}'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('color_primary');

        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/frames', array_merge($base, [
                'slug' => 'broken-frame-2',
                'unlock_conditions' => json_encode(['type' => 'star_sign']),
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('unlock_conditions');

        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/frames', array_merge($base, [
                'slug' => 'broken-frame-3',
                'unlock_conditions' => 'not json at all',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('unlock_conditions');

        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/frames', array_merge($base, [
                'slug' => 'broken-frame-4',
                'unlock_conditions' => json_encode(['all' => [
                    ['type' => 'verified_task_count', 'count' => 0],
                ]]),
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('unlock_conditions');

        $this->assertSame(0, AvatarFrame::query()->where('slug', 'like', 'broken-frame%')->count());
    }

    public function test_a_frame_somebody_owns_can_be_disabled_but_never_deleted(): void
    {
        $frame = AvatarFrame::query()->where('slug', 'career-senior-specialist')->firstOrFail();
        app(FrameUnlockEngine::class)->grant($this->employee, $frame, [
            'source_type' => 'manual_admin',
            'trigger_type' => 'manual_admin',
            'trigger_reference' => (string) $this->admin->id,
            'reason' => 'Verified promotion.',
            'actor' => $this->admin,
        ]);
        app(FrameEquipmentService::class)->equip($this->employee, $frame);
        $this->assertSame($frame->slug, app(FrameDisplayResolver::class)->resolve($this->employee)['frame']->slug);

        $this->actingAs($this->admin)
            ->deleteJson('/api/admin/gamification/frames/'.$frame->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors('frame');
        $this->assertDatabaseHas('avatar_frames', ['id' => $frame->id]);

        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/frames/'.$frame->id.'/toggle')
            ->assertOk()
            ->assertJsonPath('frame.isActive', false);
        $this->assertFalse((bool) $frame->refresh()->is_active);

        // The employee keeps the history, but the frame stops rendering on their avatar.
        // A fresh model on purpose: the request that serves a directory hydrates one, while
        // $this->employee still holds the frame row this test loaded before the toggle.
        $display = app(FrameDisplayResolver::class)->resolve(User::query()->find($this->employee->id));
        $this->assertSame('iron', $display['frame']->slug);
        $this->assertNotSame($frame->id, (int) ($display['equipped_unlock']->avatar_frame_id ?? 0));
        $this->assertTrue(
            EmployeeUnlockedFrame::query()->where('avatar_frame_id', $frame->id)->whereNull('revoked_at')->exists(),
            'Disabling a frame must not confiscate it from the person who earned it.'
        );

        $this->actingAs($this->admin)->getJson('/api/admin/gamification/frames/'.$frame->id)
            ->assertOk()
            ->assertJsonPath('data.frame.isActive', false)
            ->assertJsonPath('data.unlocks.0.user.id', $this->employee->id);
    }

    public function test_awarding_a_frame_requires_a_reason_and_records_who_did_it(): void
    {
        $frame = AvatarFrame::query()->where('slug', 'platinum')->firstOrFail();

        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/frames/'.$frame->id.'/award', ['user_id' => $this->employee->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');
        $this->assertFalse((bool) EmployeeUnlockedFrame::query()
            ->where('avatar_frame_id', $frame->id)
            ->where('user_id', $this->employee->id)
            ->exists());

        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/frames/'.$frame->id.'/award', [
                'user_id' => $this->employee->id,
                'reason' => 'Founding contributor, awarded by the ops lead.',
            ])
            ->assertOk();

        $unlock = EmployeeUnlockedFrame::query()
            ->where('avatar_frame_id', $frame->id)
            ->where('user_id', $this->employee->id)
            ->firstOrFail();
        $this->assertSame($this->employee->id, (int) $unlock->user_id);
        $this->assertSame('Founding contributor, awarded by the ops lead.', $unlock->grant_reason);
        $this->assertSame((string) $this->admin->id, $unlock->source_id);
        $this->assertDatabaseHas('frame_unlock_events', [
            'user_id' => $this->employee->id,
            'avatar_frame_id' => $frame->id,
            'trigger_type' => 'manual_admin',
            'status' => 'unlocked',
        ]);

        // The award is what the employee's own collection now reports as ready to wear.
        $this->assertSame('unlocked', $this->frameStatusInCollection('platinum'));
    }

    public function test_revoking_ownership_needs_a_reason_and_leaves_an_audit_trail(): void
    {
        $frame = AvatarFrame::query()->where('slug', 'iron')->firstOrFail();
        app(FrameUnlockEngine::class)->ensureDefaultFrame($this->employee);
        $unlock = EmployeeUnlockedFrame::query()
            ->where('user_id', $this->employee->id)
            ->where('avatar_frame_id', $frame->id)
            ->firstOrFail();

        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/frame-unlocks/'.$unlock->id.'/revoke', ['reason' => 'ab'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/frame-unlocks/'.$unlock->id.'/revoke', ['reason' => 'Awarded in error during migration.'])
            ->assertOk();

        $unlock->refresh();
        $this->assertNotNull($unlock->revoked_at);
        $this->assertSame('Awarded in error during migration.', $unlock->revocation_reason);
        $this->assertSame($this->admin->id, (int) $unlock->revoked_by);
    }

    public function test_the_period_screen_offers_a_dry_run_before_it_writes_anything(): void
    {
        $period = app(PerformancePeriodFinalizer::class)
            ->periodFor(PerformancePeriod::TYPE_MONTHLY, now()->subMonthsNoOverflow(2)->format('Y-m-01'));

        $response = $this->actingAs($this->admin)->getJson('/api/admin/gamification/periods')->assertOk();
        $this->assertContains($period->period_key, array_column($response->json('data.periods'), 'periodKey'));

        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/periods/'.$period->id.'/finalize', ['dry_run' => '1'])
            ->assertOk()
            ->assertJsonPath('dry_run', true);

        $this->assertSame(PerformancePeriod::STATUS_DRAFT, $period->refresh()->status);
        $this->assertSame(0, $period->rankings()->count());
    }

    public function test_publishing_a_period_makes_its_snapshot_the_source_for_the_leaderboard(): void
    {
        $period = PerformancePeriod::query()->create([
            'type' => PerformancePeriod::TYPE_MONTHLY,
            'period_key' => '2026-01-M',
            'starts_at' => '2026-01-01 00:00:00',
            'ends_at' => '2026-01-31 23:59:59',
            'status' => PerformancePeriod::STATUS_FINALIZED,
            'rules_version' => 1,
            'minimum_verified_tasks' => 1,
            'finalized_at' => now(),
            'finalized_by' => $this->admin->id,
        ]);

        PerformanceRanking::query()->create([
            'period_id' => $period->id,
            'scope_type' => PerformanceRanking::SCOPE_USER,
            'scope_key' => (string) $this->employee->id,
            'user_id' => $this->employee->id,
            'metrics' => ['verified_task_count' => 12, 'performance_score' => 88.5],
            'score' => 88.5,
            'rank' => 1,
            'ranking_key' => "2026-01-M:user:{$this->employee->id}",
        ]);

        $shown = $this->actingAs($this->admin)->getJson('/api/admin/gamification/periods/'.$period->id)
            ->assertOk()
            ->assertJsonPath('data.period.status', PerformancePeriod::STATUS_FINALIZED)
            ->assertJsonPath('data.rankings.0.user.id', $this->employee->id)
            ->assertJsonPath('data.rankings.0.verified', 12);

        // Publishing is a state switch on the same snapshot: the rows do not move.
        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/periods/'.$period->id.'/publish')
            ->assertOk();

        $this->assertSame(PerformancePeriod::STATUS_PUBLISHED, $period->refresh()->status);
        $this->assertNotNull($period->published_at);
        $this->assertSame(
            $shown->json('data.rankings.0.score'),
            $this->actingAs($this->admin)->getJson('/api/admin/gamification/periods/'.$period->id)->json('data.rankings.0.score')
        );

        // The Arena only ever reads the published side of that switch.
        $this->actingAs($this->employee)->getJson('/api/arena?period='.$period->id)
            ->assertOk()
            ->assertJsonPath('data.rankings.0.user.name', $this->employee->name);
    }

    public function test_recognition_cannot_be_self_approved_but_awards_a_expiring_frame_otherwise(): void
    {
        $service = app(RecognitionAwardService::class);
        $award = $service->recommend($this->admin, $this->employee, 'monthly_champion', 'Carried the migration weekend solo.');

        // Recommender and approver are the same person here, which is exactly what is banned.
        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/recognitions/'.$award->id.'/approve')
            ->assertStatus(422)
            ->assertJsonValidationErrors('award');
        $this->assertSame(RecognitionAward::STATUS_RECOMMENDED, $award->refresh()->status);

        $this->actingAs($this->secondAdmin)
            ->postJson('/api/admin/gamification/recognitions/'.$award->id.'/approve')
            ->assertOk()
            ->assertJsonPath('award.status', RecognitionAward::STATUS_APPROVED);
        $this->assertSame(RecognitionAward::STATUS_APPROVED, $award->refresh()->status);

        $this->actingAs($this->secondAdmin)
            ->postJson('/api/admin/gamification/recognitions/'.$award->id.'/award')
            ->assertOk()
            ->assertJsonPath('award.status', RecognitionAward::STATUS_AWARDED);

        $this->assertSame(RecognitionAward::STATUS_AWARDED, $award->refresh()->status);
        $this->assertTrue($award->expires_at->gt(now()));

        $slug = config('gamification.recognition_frames.monthly_champion.frame');
        $frame = AvatarFrame::query()->where('slug', $slug)->firstOrFail();
        $unlock = EmployeeUnlockedFrame::query()
            ->where('user_id', $this->employee->id)
            ->where('avatar_frame_id', $frame->id)
            ->firstOrFail();

        $this->assertFalse((bool) $unlock->is_permanent);
        $this->assertSame((string) $award->id, $unlock->source_id);

        $detail = $this->actingAs($this->secondAdmin)
            ->getJson('/api/admin/gamification/recognitions/'.$award->id)
            ->assertOk()
            ->assertJsonPath('data.award.type', 'monthly_champion');

        $this->assertSame($frame->name, $detail->json('data.frames.0.frame.name'));
        $this->assertSame($unlock->id, $detail->json('data.frames.0.id'));
        $this->assertNotEmpty($detail->json('data.audits'));

        // Equipping stays the employee's choice; the award only makes the frame claimable.
        $this->assertSame('unlocked', $this->frameStatusInCollection($slug));
    }

    public function test_revoking_recognition_takes_the_temporary_frame_with_it(): void
    {
        $service = app(RecognitionAwardService::class);
        $award = $service->recommend($this->admin, $this->employee, 'rising_star', 'Fastest turnaround in the team.');
        $service->approve($award, $this->secondAdmin);
        $service->award($award, $this->secondAdmin);

        $this->actingAs($this->secondAdmin)
            ->postJson('/api/admin/gamification/recognitions/'.$award->id.'/revoke', ['reason' => 'Ranking snapshot was later corrected.'])
            ->assertOk()
            ->assertJsonPath('award.status', RecognitionAward::STATUS_REVOKED);

        $this->assertSame(RecognitionAward::STATUS_REVOKED, $award->refresh()->status);

        $frame = AvatarFrame::query()
            ->where('slug', config('gamification.recognition_frames.rising_star.frame'))
            ->firstOrFail();

        $this->assertNotNull(
            EmployeeUnlockedFrame::query()
                ->where('user_id', $this->employee->id)
                ->where('avatar_frame_id', $frame->id)
                ->firstOrFail()
                ->refresh()
                ->revoked_at
        );
    }

    public function test_a_recommendation_needs_a_subject_and_a_type_the_engine_knows(): void
    {
        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/recognitions', [
                'user_id' => $this->employee->id,
                'type' => 'golden_hamster',
                'reason' => 'Kept the office plants alive all quarter.',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('type');

        $this->actingAs($this->admin)
            ->postJson('/api/admin/gamification/recognitions', [
                'user_id' => $this->employee->id,
                'type' => 'rising_star',
                'reason' => 'no',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('reason');

        $this->assertSame(0, RecognitionAward::query()->count());
    }
}
