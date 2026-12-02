<?php

namespace Tests\Feature\Gamification;

use App\Gamification\Frames\Models\AvatarFrame;
use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use App\Gamification\Frames\Services\FrameDisplayResolver;
use App\Gamification\Frames\Services\FrameEquipmentService;
use App\Gamification\Frames\Services\FrameUnlockEngine;
use App\Models\Task;
use App\Models\User;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * React owns the framed-avatar markup, so the guarantee moves from "the page renders the
 * component" to "the payload the component draws is complete, safe and cheap to fetch".
 *
 * Two things can silently break in that split: a field the client styles from that the API
 * never sanitises, and a directory that resolves one avatar per row instead of one batch.
 */
class AvatarSurfaceTest extends TestCase
{
    use RefreshDatabase;

    /** The seeded frame the fixtures wear — a preset no default markup could emit. */
    private const FRAME_SLUG = 'career-senior-specialist';

    private const FRAME_PRESET = 'career';

    private User $admin;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'is_active' => true]
        );

        $this->seed(RolePermissionSeeder::class);
        $this->seed(GamificationSeeder::class);

        $this->admin = User::factory()->admin()->create(['name' => 'Owner']);
        $this->employee = $this->framedEmployee('Wears Gold');
    }

    private function framedEmployee(string $name): User
    {
        $user = User::factory()->create([
            'name' => $name,
            'designation' => 'senior specialist',
            'department' => 'Development',
        ]);

        $frame = AvatarFrame::query()->where('slug', self::FRAME_SLUG)->firstOrFail();
        app(FrameUnlockEngine::class)->grant($user, $frame, [
            'source_type' => 'manual_admin',
            'trigger_type' => 'manual_admin',
            'trigger_reference' => (string) $this->admin->id,
            'reason' => 'Directory fixture.',
            'actor' => $this->admin,
        ]);
        app(FrameEquipmentService::class)->equip($user, $frame);

        return $user->refresh();
    }

    private function plainEmployee(string $name): User
    {
        $user = User::factory()->create(['name' => $name, 'department' => 'Development']);
        app(FrameUnlockEngine::class)->ensureDefaultFrame($user);

        return $user;
    }

    /**
     * @return array<string, mixed>
     */
    private function identities(string $ids): array
    {
        return $this->actingAs($this->admin)
            ->getJson('/api/gamification/identities?ids='.$ids)
            ->assertOk()
            ->json('data.identities');
    }

    public function test_the_batch_needs_a_signed_in_staff_and_no_module_permission(): void
    {
        $this->getJson('/api/gamification/identities?ids='.$this->employee->id)->assertUnauthorized();

        $viewer = User::factory()->create(['department' => 'Development']);
        $this->assertFalse($viewer->can('avatar_frames.view'));

        // Visibility is a property of the frame, not of the viewer's permissions: a public
        // frame has to reach a colleague, or equipping one changes nobody's directory.
        $this->actingAs($viewer)->getJson('/api/gamification/identities?ids='.$this->employee->id)
            ->assertOk()
            ->assertJsonPath('data.identities.'.$this->employee->id.'.preset', self::FRAME_PRESET);

        $frame = AvatarFrame::query()->where('slug', self::FRAME_SLUG)->firstOrFail();
        $frame->update(['visibility' => 'owner_only']);
        app(FrameDisplayResolver::class)->forget($this->employee);

        $this->assertSame(self::FRAME_PRESET, $this->identities((string) $this->employee->id)[$this->employee->id]['preset']);
        $this->assertSame(
            'iron',
            $this->actingAs($viewer)->getJson('/api/gamification/identities?ids='.$this->employee->id)
                ->assertOk()
                ->json('data.identities.'.$this->employee->id.'.preset')
        );
    }

    public function test_a_colleagues_worn_frame_reaches_the_directory(): void
    {
        $payload = $this->identities((string) $this->employee->id)[$this->employee->id];

        $this->assertSame('Wears Gold', $payload['name']);
        $this->assertSame(self::FRAME_PRESET, $payload['preset']);
        $this->assertSame('gold', $payload['rarity']);
        $this->assertSame('Gold', $payload['rarityLabel']);
        $this->assertSame('WG', $payload['initials']);
        $this->assertStringContainsString('Wears Gold', $payload['label']);
        $this->assertArrayHasKey('avatarUrl', $payload);
    }

    public function test_the_payload_carries_every_field_the_component_reads(): void
    {
        $payload = $this->identities((string) $this->employee->id)[$this->employee->id];

        // AvatarFrame.jsx draws from exactly these keys; a rename on either side breaks the
        // disc silently rather than loudly.
        $this->assertEqualsCanonicalizing(
            ['frameId', 'slug', 'preset', 'rarity', 'rarityLabel', 'colors', 'effects', 'assetUrl', 'name', 'initials', 'avatarUrl', 'overlay', 'label'],
            array_keys($payload)
        );
        $this->assertEqualsCanonicalizing(['primary', 'secondary', 'glow'], array_keys($payload['colors']));
        foreach ($payload['colors'] as $color) {
            $this->assertMatchesRegularExpression('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $color);
        }
    }

    public function test_an_employee_with_no_frame_of_their_own_still_gets_a_plain_disc(): void
    {
        $plain = $this->plainEmployee('Plain Pranav');

        $payload = $this->identities((string) $plain->id)[$plain->id];
        $this->assertSame('iron', $payload['preset']);
        $this->assertSame('iron', $payload['rarity']);

        // An id nobody has cannot invent a frame — the client keeps the row, minus the ring.
        $this->assertArrayNotHasKey(999999, $this->identities($plain->id.',999999'));
    }

    public function test_admin_authored_visual_values_cannot_reach_a_style_attribute(): void
    {
        $frame = AvatarFrame::query()->where('slug', self::FRAME_SLUG)->firstOrFail();
        $frame->update([
            'color_config' => [
                'primary' => 'url(#x); body{color:red}',
                'secondary' => '#002e79',
            ],
            'effect_config' => ['glow', 'javascript:alert(1)'],
            'asset_path' => 'javascript:alert(document.cookie)',
        ]);
        app(FrameDisplayResolver::class)->forget($this->employee);

        $payload = $this->identities((string) $this->employee->id)[$this->employee->id];

        // A rejected colour falls back to the frame's own rarity, not to a hard-coded iron.
        $gold = config('gamification.rarity_colors.gold');
        $this->assertSame($gold, $payload['colors']['primary'], 'An unusable colour was passed through.');
        $this->assertSame('#002e79', $payload['colors']['secondary']);
        $this->assertSame(['glow'], $payload['effects'], 'An effect outside the allowlist survived.');
        $this->assertNull($payload['assetUrl'], 'Unsafe artwork reached the client.');

        $frame->update(['asset_path' => 'frames/career.png']);
        app(FrameDisplayResolver::class)->forget($this->employee);
        $url = $this->identities((string) $this->employee->id)[$this->employee->id]['assetUrl'];
        $this->assertStringEndsWith('/storage/frames/career.png', $url);
        // What storeAs('public') returns has to survive the trip, or uploaded artwork never shows.
        $this->assertStringNotContainsString('/storage/storage/', $url);

        $frame->update(['asset_path' => '../../etc/passwd']);
        app(FrameDisplayResolver::class)->forget($this->employee);
        $this->assertNull($this->identities((string) $this->employee->id)[$this->employee->id]['assetUrl']);
    }

    public function test_a_revoked_or_disabled_frame_falls_back_instead_of_leaking(): void
    {
        $frame = AvatarFrame::query()->where('slug', self::FRAME_SLUG)->firstOrFail();
        $frame->update(['is_active' => false]);
        app(FrameDisplayResolver::class)->forget($this->employee);

        $payload = $this->identities((string) $this->employee->id)[$this->employee->id];
        $this->assertSame('iron', $payload['preset']);
        $this->assertSame('iron', $payload['rarity']);
        $this->assertNotSame($frame->id, $payload['frameId']);

        // The ownership row survives the visibility switch.
        $this->assertSame(1, EmployeeUnlockedFrame::query()->where('avatar_frame_id', $frame->id)->count());
    }

    public function test_a_temporary_recognition_arrives_as_an_overlay_tag(): void
    {
        $service = app(\App\Gamification\Recognition\Services\RecognitionAwardService::class);

        // The recommender is barred from approving or awarding their own nomination.
        $approver = User::factory()->admin()->create(['name' => 'Second Admin']);

        $award = $service->recommend($this->admin, $this->employee, 'monthly_champion', 'Carried the release weekend.');
        $award = $service->approve($award, $approver);
        $service->award($award, $approver);
        app(FrameDisplayResolver::class)->forget($this->employee);

        $payload = $this->identities((string) $this->employee->id)[$this->employee->id];

        $this->assertIsArray($payload['overlay']);
        $this->assertSame('recognition-monthly-champion', $payload['overlay']['slug']);
        $this->assertStringContainsString('Monthly Champion', $payload['label']);
    }

    public function test_no_ids_is_a_valid_answer(): void
    {
        $this->assertSame([], $this->identities(''));
        $this->assertSame([], $this->identities('0,,abc'));
    }

    public function test_duplicated_and_messy_ids_resolve_once_each(): void
    {
        $extra = $this->plainEmployee('Second Person');

        $payload = $this->identities(' '.$this->employee->id.' , '.$extra->id.','.$this->employee->id);

        $this->assertCount(2, $payload);
        $this->assertSame('Wears Gold', $payload[$this->employee->id]['name']);
        $this->assertSame('Second Person', $payload[$extra->id]['name']);
    }

    /**
     * §16 of the plan: a directory must not grow a query per row. The SPA makes exactly one
     * call per screen, so the batch width is what has to stay flat.
     */
    public function test_the_batch_does_not_grow_with_the_size_of_the_page(): void
    {
        $pair = array_merge([$this->employee->id], User::factory()->count(2)->create(['department' => 'Development'])->pluck('id')->all());
        $crowd = User::factory()->count(9)->create(['department' => 'Finance'])->pluck('id')->all();

        $smallQueries = $this->queryCount(implode(',', $pair));
        $largeQueries = $this->queryCount(implode(',', array_merge($crowd, $pair)));

        $this->assertCount(3, $this->identities(implode(',', $pair)));
        $this->assertCount(12, $this->identities(implode(',', array_merge($crowd, $pair))));
        $this->assertSame($smallQueries, $largeQueries, 'The identity batch grows a query for each extra person.');
        $this->assertLessThanOrEqual(6, $largeQueries, 'The batch stopped being a batch: '.$largeQueries.' queries.');
    }

    private function queryCount(string $ids): int
    {
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->identities($ids);
        $used = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $used;
    }

    public function test_the_people_the_directories_list_are_the_people_the_batch_answers(): void
    {
        Task::query()->create([
            'title' => 'Audit the onboarding emails',
            'assigned_to' => $this->employee->id,
            'assigned_by' => $this->admin->id,
            'status' => 'pending',
            'priority' => 'high',
        ]);

        // The task pool, the user directory and the team board all hand the same ids back to
        // /api/gamification/identities, so every one of them has to get a frame.
        foreach (['/api/admin/users', '/api/tasks', '/api/team'] as $uri) {
            $ids = $this->actingAs($this->isTeamUri($uri) ? $this->managerOf($this->employee) : $this->admin)
                ->getJson($uri)
                ->assertOk()
                ->json();

            $people = $this->collectUserIds($ids);
            if ($people === []) {
                continue;
            }

            $payload = $this->identities(implode(',', $people));
            foreach ($people as $id) {
                $this->assertArrayHasKey($id, $payload, $uri.' listed a person the batch cannot draw.');
            }
        }
    }

    /**
     * The stylesheet the disc depends on ships with the SPA bundle, not per page render.
     * Losing the import would leave every avatar as an unstyled span.
     */
    public function test_the_component_ships_its_styles_once_with_the_app(): void
    {
        $entry = file_get_contents(base_path('../frontend/src/main.jsx'));
        $this->assertStringContainsString("import './styles.css'", $entry);

        $styles = file_get_contents(base_path('../frontend/src/styles.css'));
        $this->assertStringContainsString("@import './gamification.css'", $styles);

        $css = file_get_contents(base_path('../frontend/src/gamification.css'));
        $this->assertStringContainsString('.af-disc {', $css);
        $this->assertSame(1, substr_count($css, 'prefers-reduced-motion'), 'The reduced-motion guard is declared more than once.');
    }

    private function isTeamUri(string $uri): bool
    {
        return $uri === '/api/team';
    }

    private function managerOf(User $user): User
    {
        $manager = User::factory()->withRbacRole('manager')->create(['name' => 'Team Lead', 'department' => 'Development']);
        $user->update(['manager_id' => $manager->id]);

        return $manager->refresh();
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @return array<int, int>
     */
    private function collectUserIds(?array $json): array
    {
        $found = [];
        array_walk_recursive($json, function ($value, $key) use (&$found) {
            if ($key === 'id' && is_numeric($value)) {
                $found[] = (int) $value;
            }
        });

        return array_values(array_unique($found));
    }
}
