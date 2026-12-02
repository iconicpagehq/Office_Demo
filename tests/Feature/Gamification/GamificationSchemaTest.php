<?php

namespace Tests\Feature\Gamification;

use Database\Seeders\GamificationSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * The gamification schema lands on databases that are already partly built, so a
 * repeated run has to be a no-op rather than a crash on the first existing table.
 */
class GamificationSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const TABLES = [
        'avatar_frames',
        'employee_unlocked_frames',
        'frame_unlock_events',
        'achievements',
        'employee_achievements',
        'performance_periods',
        'performance_rankings',
        'recognition_awards',
    ];

    public function test_the_schema_survives_being_applied_again(): void
    {
        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table.' was missing after the first run.');
        }

        $migration = require base_path('database/migrations/2026_11_27_010000_create_gamification_tables.php');
        $migration->up();

        foreach (self::TABLES as $table) {
            $this->assertTrue(Schema::hasTable($table), $table.' disappeared when the migration repeated.');
        }

        $this->assertTrue(Schema::hasColumn('users', 'equipped_avatar_frame_id'));
        $this->assertTrue(Schema::hasColumn('users', 'frame_auto_upgrade'));
    }

    public function test_the_seeders_are_idempotent_and_leave_an_admin_behind(): void
    {
        // The role seeder refuses to invent users, so the admin has to exist first.
        \App\Models\User::query()->create([
            'name' => 'Iconic Admin',
            'email' => RolePermissionSeeder::ADMIN_EMAILS[0],
            'password' => bcrypt('password'),
            'is_active' => true,
        ]);

        $this->seed(RolePermissionSeeder::class);
        $this->seed(GamificationSeeder::class);
        $before = ['frames' => \App\Gamification\Frames\Models\AvatarFrame::count(), 'badges' => \App\Gamification\Achievements\Models\Achievement::count()];

        $this->seed(RolePermissionSeeder::class);
        $this->seed(GamificationSeeder::class);

        $this->assertSame($before['frames'], \App\Gamification\Frames\Models\AvatarFrame::count());
        $this->assertSame($before['badges'], \App\Gamification\Achievements\Models\Achievement::count());
        $this->assertGreaterThan(0, $before['frames']);
        $this->assertTrue(
            \App\Models\User::query()->where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->exists()
        );
    }
}
