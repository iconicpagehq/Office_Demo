<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('content_monthly_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('brand_id')->constrained('brands')->cascadeOnDelete();
            // The customer the plan was sent to; portal access is scoped on this.
            $table->foreignId('client_id')->constrained('customers')->cascadeOnDelete();
            $table->date('month'); // first day of the month
            $table->string('status', 30)->default('sent'); // sent, changes_requested, approved
            $table->timestamp('sent_at')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('client_note')->nullable();
            $table->timestamps();

            $table->unique(['brand_id', 'month']);
            $table->index(['client_id', 'status']);
        });

        Schema::table('content_posts', function (Blueprint $table) {
            $table->foreignId('monthly_plan_id')->nullable()->after('brand_id')
                ->constrained('content_monthly_plans')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('content_posts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('monthly_plan_id');
        });
        Schema::dropIfExists('content_monthly_plans');
    }
};
