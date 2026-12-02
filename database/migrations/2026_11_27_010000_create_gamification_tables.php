<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A half-applied run used to leave the dev database un-migratable: the tables
     * that existed made every later `create` throw. Each statement is now safe to
     * repeat, so `migrate` can finish instead of needing manual surgery.
     */
    private function create(string $table, callable $definition): void
    {
        if (! Schema::hasTable($table)) {
            Schema::create($table, $definition);
        }
    }

    public function up(): void
    {
        $this->create('avatar_frames', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->string('rarity', 20);
            $table->string('category', 30);
            $table->string('asset_path')->nullable();
            $table->string('visual_preset', 50)->default('ring');
            $table->json('color_config')->nullable();
            $table->json('effect_config')->nullable();
            $table->string('unlock_type', 50)->default('manual');
            $table->json('unlock_conditions')->nullable();
            $table->unsignedInteger('rules_version')->default(1);
            $table->boolean('is_permanent')->default(true);
            $table->boolean('is_default')->default(false);
            $table->unsignedSmallInteger('duration_days')->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->string('visibility', 20)->default('public');
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
            $table->index(['rarity', 'category']);
            $table->index(['starts_at', 'expires_at']);
        });

        $this->create('employee_unlocked_frames', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('avatar_frame_id')->constrained('avatar_frames')->restrictOnDelete();
            $table->string('unlock_key')->unique();
            $table->string('permanent_key')->nullable()->unique();
            $table->string('unlock_source', 50)->nullable();
            $table->string('source_type', 100)->nullable();
            $table->string('source_id', 100)->nullable();
            $table->string('period_key', 50)->nullable();
            $table->boolean('is_permanent')->default(true);
            $table->timestamp('unlocked_at')->useCurrent();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('revoked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('revocation_reason')->nullable();
            $table->text('grant_reason')->nullable();
            $table->unsignedInteger('rules_version')->default(1);
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'revoked_at', 'expires_at'], 'unlocked_frames_user_status_index');
            $table->index(['avatar_frame_id', 'user_id'], 'unlocked_frames_frame_user_index');
            $table->index('period_key');
        });

        $this->create('frame_unlock_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('avatar_frame_id')->constrained('avatar_frames')->cascadeOnDelete();
            $table->string('trigger_type', 50);
            $table->string('trigger_reference', 191);
            $table->string('evaluation_key')->unique();
            $table->unsignedInteger('rules_version')->default(1);
            $table->string('status', 30);
            $table->json('progress_snapshot')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('processed_at')->useCurrent();
            $table->timestamps();

            $table->index(['user_id', 'avatar_frame_id'], 'frame_events_user_frame_index');
            $table->index(['trigger_type', 'trigger_reference'], 'frame_events_trigger_index');
            $table->index(['status', 'processed_at'], 'frame_events_status_index');
        });

        $this->create('achievements', function (Blueprint $table) {
            $table->id();
            $table->string('slug')->unique();
            $table->string('name');
            $table->text('description');
            $table->string('category', 30);
            $table->string('rarity', 20);
            $table->string('icon_path')->nullable();
            $table->json('criteria');
            $table->unsignedInteger('rules_version')->default(1);
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index(['is_active', 'sort_order']);
        });

        $this->create('employee_achievements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('achievement_id')->constrained('achievements')->cascadeOnDelete();
            $table->string('unlock_key')->unique();
            $table->string('source_type', 100)->nullable();
            $table->string('source_id', 100)->nullable();
            $table->timestamp('unlocked_at')->useCurrent();
            $table->timestamp('revoked_at')->nullable();
            $table->text('revocation_reason')->nullable();
            $table->unsignedInteger('rules_version')->default(1);
            $table->timestamps();

            $table->unique(['user_id', 'achievement_id'], 'employee_achievements_user_achievement_unique');
            $table->index(['user_id', 'revoked_at'], 'employee_achievements_user_status_index');
        });

        $this->create('performance_periods', function (Blueprint $table) {
            $table->id();
            $table->string('type', 20);
            $table->string('period_key', 20)->unique();
            // MariaDB rejects a bare NOT NULL timestamp here by inheriting a
            // '0000-00-00' default, so both window bounds state their default.
            $table->timestamp('starts_at')->useCurrent();
            $table->timestamp('ends_at')->useCurrent();
            $table->string('status', 20)->default('draft');
            $table->unsignedInteger('rules_version')->default(1);
            $table->unsignedInteger('minimum_verified_tasks')->default(1);
            $table->timestamp('finalized_at')->nullable();
            $table->foreignId('finalized_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['type', 'status', 'starts_at'], 'performance_periods_type_status_index');
        });

        $this->create('performance_rankings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_id')->constrained('performance_periods')->cascadeOnDelete();
            $table->string('scope_type', 20);
            $table->string('scope_key', 100);
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('metrics');
            $table->decimal('score', 8, 2);
            $table->unsignedInteger('rank');
            $table->unsignedInteger('previous_rank')->nullable();
            $table->boolean('has_data')->default(true);
            $table->string('ranking_key')->unique();
            $table->timestamps();

            $table->index(['period_id', 'scope_type', 'rank'], 'performance_rankings_period_scope_index');
            $table->index(['user_id', 'period_id'], 'performance_rankings_user_period_index');
        });

        $this->create('recognition_awards', function (Blueprint $table) {
            $table->id();
            $table->string('award_key')->unique();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 50);
            $table->foreignId('period_id')->nullable()->constrained('performance_periods')->nullOnDelete();
            $table->unsignedInteger('rank')->nullable();
            $table->string('status', 20)->default('recommended');
            $table->foreignId('recommended_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recommended_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('awarded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('awarded_at')->nullable();
            $table->text('reason');
            $table->string('source_type', 100)->nullable();
            $table->string('source_id', 100)->nullable();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->text('revocation_reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status', 'expires_at'], 'recognition_awards_user_status_index');
            $table->index(['period_id', 'type'], 'recognition_awards_period_type_index');
        });

        Schema::table('users', function (Blueprint $table) {
            if (! Schema::hasColumn('users', 'equipped_avatar_frame_id')) {
                $table->foreignId('equipped_avatar_frame_id')
                    ->nullable()
                    ->after('avatar')
                    ->constrained('avatar_frames')
                    ->nullOnDelete();
            }

            if (! Schema::hasColumn('users', 'frame_auto_upgrade')) {
                $table->boolean('frame_auto_upgrade')->default(false)->after('equipped_avatar_frame_id');
            }
        });
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'equipped_avatar_frame_id')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropConstrainedForeignId('equipped_avatar_frame_id');
            });
        }

        if (Schema::hasColumn('users', 'frame_auto_upgrade')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('frame_auto_upgrade');
            });
        }

        Schema::dropIfExists('recognition_awards');
        Schema::dropIfExists('performance_rankings');
        Schema::dropIfExists('performance_periods');
        Schema::dropIfExists('employee_achievements');
        Schema::dropIfExists('achievements');
        Schema::dropIfExists('frame_unlock_events');
        Schema::dropIfExists('employee_unlocked_frames');
        Schema::dropIfExists('avatar_frames');
    }
};
