<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('xp_rules')) {
            Schema::create('xp_rules', function (Blueprint $table) {
                $table->id();
                $table->string('slug', 80)->unique();
                $table->string('name', 120);
                $table->text('description')->nullable();
                $table->string('event_type', 60)->index();
                $table->unsignedInteger('points')->default(10);
                $table->unsignedInteger('daily_cap')->nullable();
                $table->unsignedInteger('rules_version')->default(1);
                $table->boolean('is_active')->default(true);
                $table->timestamp('starts_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('xp_levels')) {
            Schema::create('xp_levels', function (Blueprint $table) {
                $table->id();
                $table->string('slug', 60)->unique();
                $table->string('label', 80);
                $table->unsignedInteger('min_points')->unique();
                $table->string('badge_color', 20)->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedInteger('sort_order')->default(0);
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('xp_transactions')) {
            Schema::create('xp_transactions', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('xp_rule_id')->nullable()->constrained('xp_rules')->nullOnDelete();
                $table->integer('points');
                $table->string('source_type', 60);
                $table->string('source_id', 100);
                $table->string('source_key', 180)->unique();
                $table->string('period_key', 30)->nullable()->index();
                $table->string('reason', 255)->nullable();
                $table->foreignId('awarded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->unsignedBigInteger('reverses_transaction_id')->nullable()->unique();
                $table->json('metadata')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['user_id', 'created_at']);
                $table->index(['source_type', 'source_id']);
            });
        }

        if (! Schema::hasTable('profile_ring_equipment_history')) {
            Schema::create('profile_ring_equipment_history', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('avatar_frame_id')->nullable()->constrained('avatar_frames')->nullOnDelete();
                $table->string('action', 30);
                $table->string('source', 30)->default('employee');
                $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['user_id', 'created_at']);
            });
        }

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'profile_show_xp')) {
                $table->boolean('profile_show_xp')->default(true);
            }
            if (! Schema::hasColumn('users', 'xp_notifications_enabled')) {
                $table->boolean('xp_notifications_enabled')->default(true);
            }
            if (! Schema::hasColumn('users', 'reduce_motion')) {
                $table->boolean('reduce_motion')->default(false);
            }
        });

        $now = now();
        $defaultRules = [
            ['slug' => 'task_completed', 'name' => 'Verified Task Completed', 'description' => 'Awarded when an assigned task is verified complete.', 'event_type' => 'task_completed', 'points' => 25, 'daily_cap' => 250, 'sort_order' => 1],
            ['slug' => 'task_on_time', 'name' => 'On-Time Delivery Bonus', 'description' => 'Bonus XP when a verified task is completed on or before its due date.', 'event_type' => 'task_on_time', 'points' => 15, 'daily_cap' => 150, 'sort_order' => 2],
            ['slug' => 'review_approved', 'name' => 'Quality Review Approved', 'description' => 'Awarded when a reviewed task passes approval.', 'event_type' => 'review_approved', 'points' => 20, 'daily_cap' => 200, 'sort_order' => 3],
            ['slug' => 'achievement_unlocked', 'name' => 'Achievement Unlocked', 'description' => 'Awarded when an achievement badge is earned.', 'event_type' => 'achievement_unlocked', 'points' => 50, 'daily_cap' => null, 'sort_order' => 4],
            ['slug' => 'recognition_awarded', 'name' => 'Recognition Award', 'description' => 'Awarded for finalized Champion, Top 3, Rising Star, or Team Champion recognition.', 'event_type' => 'recognition_awarded', 'points' => 100, 'daily_cap' => null, 'sort_order' => 5],
        ];
        foreach ($defaultRules as $rule) {
            DB::table('xp_rules')->updateOrInsert(
                ['slug' => $rule['slug']],
                array_merge($rule, ['rules_version' => 1, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now])
            );
        }

        $defaultLevels = [
            ['slug' => 'starter', 'label' => 'Starter', 'min_points' => 0, 'badge_color' => '#8B95A5', 'sort_order' => 1],
            ['slug' => 'contributor', 'label' => 'Contributor', 'min_points' => 100, 'badge_color' => '#CD7F32', 'sort_order' => 2],
            ['slug' => 'achiever', 'label' => 'Achiever', 'min_points' => 300, 'badge_color' => '#C0C0C0', 'sort_order' => 3],
            ['slug' => 'specialist', 'label' => 'Specialist', 'min_points' => 700, 'badge_color' => '#E5B84C', 'sort_order' => 4],
            ['slug' => 'expert', 'label' => 'Expert', 'min_points' => 1500, 'badge_color' => '#65D8FF', 'sort_order' => 5],
            ['slug' => 'master', 'label' => 'Master', 'min_points' => 3000, 'badge_color' => '#B77BFF', 'sort_order' => 6],
        ];
        foreach ($defaultLevels as $lvl) {
            DB::table('xp_levels')->updateOrInsert(
                ['slug' => $lvl['slug']],
                array_merge($lvl, ['is_active' => true, 'created_at' => $now, 'updated_at' => $now])
            );
        }

        if (Schema::hasTable('permissions')) {
            foreach (['xp_rules.view', 'xp_rules.edit', 'xp_adjust'] as $perm) {
                DB::table('permissions')->updateOrInsert(
                    ['name' => $perm, 'guard_name' => 'web'],
                    ['created_at' => $now, 'updated_at' => $now]
                );
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('profile_ring_equipment_history');
        Schema::dropIfExists('xp_transactions');
        Schema::dropIfExists('xp_levels');
        Schema::dropIfExists('xp_rules');
    }
};
