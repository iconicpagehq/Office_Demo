<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('projects')) {
            Schema::table('projects', function (Blueprint $table) {
                if (! Schema::hasColumn('projects', 'start_date')) {
                    $table->date('start_date')->nullable()->after('color');
                }
                if (! Schema::hasColumn('projects', 'deal_value')) {
                    $table->decimal('deal_value', 12, 2)->default(0)->after('due_date');
                }
                if (! Schema::hasColumn('projects', 'delivered_at')) {
                    $table->timestamp('delivered_at')->nullable()->after('deal_value');
                }
            });
        }

        if (! Schema::hasTable('project_payments')) {
            Schema::create('project_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $table->decimal('amount', 12, 2);
                $table->date('payment_date');
                $table->string('payment_type', 40)->default('milestone');
                $table->string('label', 150)->nullable();
                $table->string('payment_method', 40)->nullable();
                $table->text('notes')->nullable();
                $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['project_id', 'payment_date']);
            });
        }

        if (! Schema::hasTable('project_milestones')) {
            Schema::create('project_milestones', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $table->string('title', 180);
                $table->date('due_date')->nullable();
                $table->decimal('amount', 12, 2)->nullable();
                $table->string('status', 30)->default('pending');
                $table->timestamp('completed_at')->nullable();
                $table->text('notes')->nullable();
                $table->unsignedInteger('sort_order')->default(0);
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['project_id', 'status']);
            });
        }

        if (! Schema::hasTable('project_deliverables')) {
            Schema::create('project_deliverables', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $table->string('title', 180);
                $table->text('description')->nullable();
                $table->string('status', 30)->default('pending');
                $table->string('proof_url', 500)->nullable();
                $table->date('due_date')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['project_id', 'status']);
            });
        }

        if (! Schema::hasTable('project_members')) {
            Schema::create('project_members', function (Blueprint $table) {
                $table->id();
                $table->foreignId('project_id')->constrained('projects')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('role', 30)->default('member');
                $table->timestamps();

                $table->unique(['project_id', 'user_id']);
            });
        }

        if (Schema::hasTable('invoices') && ! Schema::hasColumn('invoices', 'project_id')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->foreignId('project_id')->nullable()->after('customer_id')->constrained('projects')->nullOnDelete();
                $table->index('project_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'project_id')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropForeign(['project_id']);
                $table->dropIndex(['project_id']);
                $table->dropColumn('project_id');
            });
        }

        Schema::dropIfExists('project_members');
        Schema::dropIfExists('project_deliverables');
        Schema::dropIfExists('project_milestones');
        Schema::dropIfExists('project_payments');

        if (Schema::hasTable('projects')) {
            Schema::table('projects', function (Blueprint $table) {
                $cols = array_filter(['start_date', 'deal_value', 'delivered_at'], fn ($c) => Schema::hasColumn('projects', $c));
                if ($cols !== []) {
                    $table->dropColumn($cols);
                }
            });
        }
    }
};
