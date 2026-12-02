<?php

namespace Tests\Feature\Gamification;

use App\Gamification\Frames\Models\AvatarFrame;
use App\Gamification\Frames\Models\EmployeeUnlockedFrame;
use App\Gamification\Frames\Services\FrameUnlockEngine;
use App\Models\User;
use Database\Seeders\GamificationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The collection screen is the only place an employee can change what other people see
 * next to their name, so it gets checked end to end: what is listed, what a click is
 * allowed to do, and what a click must never do.
 *
 * The page is React now, so every assertion runs against the payload that page draws —
 * the same guarantees the Blade screen used to make, one layer closer to the engine.
 */
class FrameCollectionTest extends TestCase
{
    use RefreshDatabase;

    private User $employee;

    protected function setUp(): void
    {
        parent::setUp();

        User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin']
        );

        $this->seed(RolePermissionSeeder::class);
        $this->seed(GamificationSeeder::class);

        $this->employee = User::factory()->create([
            'designation' => 'senior specialist',
            'department' => 'Development',
        ]);

        app(FrameUnlockEngine::class)->ensureDefaultFrame($this->employee);
    }

    public function test_the_collection_is_only_for_signed_in_staff(): void
    {
        $this->getJson('/api/profile/frames')->assertUnauthorized();
        $this->postJson('/api/profile/frames/revert')->assertUnauthorized();
    }

    public function test_the_payload_lists_every_active_frame_with_iron_equipped(): void
    {
        $response = $this->actingAs($this->employee)
            ->getJson('/api/profile/frames')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.stats.equipped', 'Iron')
            ->assertJsonPath('data.current.slug', 'iron')
            ->assertJsonPath('data.autoUpgrade', false);

        $listed = collect($this->flatFrames($response))->pluck('slug')->all();
        $active = AvatarFrame::query()->where('is_active', true)->pluck('slug')->all();

        $this->assertEqualsCanonicalizing($active, $listed);
        $this->assertSame('equipped', collect($this->flatFrames($response))->firstWhere('slug', 'iron')['status']);
        $this->assertContains('locked', collect($this->flatFrames($response))->pluck('status')->all());
    }

    public function test_a_locked_frame_reports_how_far_the_employee_is(): void
    {
        $response = $this->actingAs($this->employee)->getJson('/api/profile/frames')->assertOk();

        // Zero verified tasks: the Diamond frame is out of reach, and the card has to say
        // so with a progress cue rather than an unexplained grey tile.
        $diamond = collect($this->flatFrames($response))->firstWhere('slug', 'diamond');

        $this->assertSame('locked', $diamond['status']);
        $this->assertSame(['eligible', 'current', 'target', 'percentage', 'label', 'error'], array_keys($diamond['progress']));
        $this->assertSame(0, $diamond['progress']['percentage']);
        $this->assertFalse($diamond['progress']['eligible']);
        $this->assertNotSame('', trim((string) $diamond['progress']['label']));
        $this->assertIsArray($diamond['preview']);
        $this->assertSame('#', substr($diamond['preview']['colors']['primary'], 0, 1));
    }

    public function test_an_earned_frame_can_be_claimed_and_equipped_in_one_action(): void
    {
        // The career frames unlock from the designation, not from tasks.
        $frame = AvatarFrame::query()->where('slug', 'career-senior-specialist')->firstOrFail();

        $this->assertSame(0, EmployeeUnlockedFrame::query()->where('avatar_frame_id', $frame->id)->count());

        $this->actingAs($this->employee)
            ->postJson('/api/profile/frames/'.$frame->id)
            ->assertOk()
            ->assertJsonPath('current.slug', $frame->slug)
            ->assertJsonPath('message', $frame->name.' frame equipped.');

        $this->assertSame($frame->id, $this->employee->refresh()->equipped_avatar_frame_id);
        $this->assertSame(1, EmployeeUnlockedFrame::query()->where('avatar_frame_id', $frame->id)->count());
    }

    public function test_an_unearned_frame_cannot_be_equipped_by_posting_its_id(): void
    {
        $frame = AvatarFrame::query()->where('slug', 'diamond')->firstOrFail();

        $this->actingAs($this->employee)
            ->postJson('/api/profile/frames/'.$frame->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors('frame');

        $this->assertNotSame($frame->id, $this->employee->refresh()->equipped_avatar_frame_id);
        $this->assertSame(0, EmployeeUnlockedFrame::query()->where('avatar_frame_id', $frame->id)->count());
    }

    public function test_claiming_the_same_frame_twice_still_grants_it_once(): void
    {
        $frame = AvatarFrame::query()->where('slug', 'career-senior-specialist')->firstOrFail();

        $this->actingAs($this->employee)->postJson('/api/profile/frames/'.$frame->id)->assertOk();
        $this->actingAs($this->employee)->postJson('/api/profile/frames/'.$frame->id)->assertOk();

        $this->assertSame(1, EmployeeUnlockedFrame::query()->where('avatar_frame_id', $frame->id)->count());
    }

    public function test_a_disabled_frame_cannot_be_equipped_but_ownership_survives(): void
    {
        $frame = AvatarFrame::query()->where('slug', 'career-senior-specialist')->firstOrFail();
        $this->actingAs($this->employee)->postJson('/api/profile/frames/'.$frame->id)->assertOk();

        // Disabling a frame is a visibility switch, not a confiscation: the ownership row
        // survives, the frame can no longer be equipped, and the avatar falls back to the
        // default instead of rendering a frame nobody is meant to see.
        $frame->update(['is_active' => false]);

        $this->actingAs($this->employee)
            ->postJson('/api/profile/frames/'.$frame->id)
            ->assertStatus(422)
            ->assertJsonValidationErrors('frame');

        $this->assertSame(1, EmployeeUnlockedFrame::query()->where('avatar_frame_id', $frame->id)->count());
        $this->assertNull(
            app(\App\Gamification\Frames\Services\FrameDisplayResolver::class)
                ->resolve($this->employee->refresh(), $this->employee)['equipped_unlock']
        );

        $this->actingAs($this->employee)
            ->getJson('/api/profile/frames')
            ->assertOk()
            ->assertJsonPath('data.current.slug', 'iron');
    }

    public function test_reverting_puts_the_default_frame_back_on(): void
    {
        $gold = AvatarFrame::query()->where('slug', 'career-senior-specialist')->firstOrFail();
        $this->actingAs($this->employee)->postJson('/api/profile/frames/'.$gold->id)->assertOk();

        $iron = AvatarFrame::query()->where('is_default', true)->firstOrFail();

        $this->actingAs($this->employee)
            ->postJson('/api/profile/frames/revert')
            ->assertOk()
            ->assertJsonPath('current.slug', $iron->slug);

        $this->assertSame($iron->id, $this->employee->refresh()->equipped_avatar_frame_id);
    }

    public function test_auto_upgrade_is_opt_in_and_written_to_the_audit_trail(): void
    {
        $this->assertFalse((bool) $this->employee->refresh()->frame_auto_upgrade);

        $this->actingAs($this->employee)
            ->postJson('/api/profile/frames/auto-upgrade')
            ->assertStatus(422)
            ->assertJsonValidationErrors('enabled');

        $this->actingAs($this->employee)
            ->postJson('/api/profile/frames/auto-upgrade', ['enabled' => true])
            ->assertOk();

        $this->assertTrue((bool) $this->employee->refresh()->frame_auto_upgrade);
        $this->actingAs($this->employee)->getJson('/api/profile/frames')->assertJsonPath('data.autoUpgrade', true);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'frame.auto_upgrade',
            'module' => 'gamification.frames',
            'user_id' => $this->employee->id,
        ]);

        $this->actingAs($this->employee)->postJson('/api/profile/frames/auto-upgrade', ['enabled' => false])->assertOk();
        $this->assertFalse((bool) $this->employee->refresh()->frame_auto_upgrade);
    }

    /**
     * The shell used to paint the worn frame server-side. It now reads it off the boot
     * payload, which keeps the sidebar honest without an extra request per page.
     */
    public function test_the_boot_payload_carries_the_worn_frame(): void
    {
        $frame = AvatarFrame::query()->where('slug', 'career-senior-specialist')->firstOrFail();
        $this->actingAs($this->employee)->postJson('/api/profile/frames/'.$frame->id)->assertOk();

        $this->actingAs($this->employee)
            ->getJson('/api/bootstrap')
            ->assertOk()
            ->assertJsonPath('data.user.frame.slug', $frame->slug)
            ->assertJsonPath('data.user.frame.preset', 'career')
            ->assertJsonPath('data.user.frame.rarityLabel', 'Gold');
    }

    /**
     * This used to call route('gamification.collection'), which never existed, so the first
     * real unlock outside a test transaction would have thrown while building a database
     * notification.
     */
    public function test_the_unlock_notification_links_to_a_route_that_actually_resolves(): void
    {
        $frame = AvatarFrame::query()->where('slug', 'career-senior-specialist')->firstOrFail();

        $unlock = app(FrameUnlockEngine::class)->grant($this->employee, $frame, [
            'source_type' => 'manual_admin',
            'trigger_type' => 'manual_admin',
            'trigger_reference' => '1',
            'reason' => 'Promotion verified.',
            'actor' => $this->employee,
        ]);

        $payload = (new \App\Gamification\Notifications\FrameUnlockedNotification($unlock))->toArray($this->employee);

        $this->assertSame(route('profile.frames.index', ['preview' => $frame->id]), $payload['url']);
        $this->assertSame(route('profile.frames.index'), collect($payload['actions'])->firstWhere('label', 'View Collection')['url']);
        $this->assertSame(
            route('profile.frames.equip', $frame),
            collect($payload['actions'])->firstWhere('label', 'Equip Now')['url'] ?? null
        );
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function flatFrames(\Illuminate\Testing\TestResponse $response): array
    {
        return collect($response->json('data.groups'))->flatMap(fn (array $group) => $group['frames'])->all();
    }
}
