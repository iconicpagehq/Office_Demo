<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lead_sheets')) {
            Schema::create('lead_sheets', function (Blueprint $table) {
                $table->id();
                $table->string('name');
                $table->string('category', 80)->default('General');
                $table->string('color', 30)->default('navy');
                $table->text('description')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('lead_sheet_user')) {
            Schema::create('lead_sheet_user', function (Blueprint $table) {
                $table->id();
                $table->foreignId('lead_sheet_id')->constrained('lead_sheets')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->timestamps();

                $table->unique(['lead_sheet_id', 'user_id']);
            });
        }

        Schema::table('leads', function (Blueprint $table) {
            if (! Schema::hasColumn('leads', 'lead_sheet_id')) {
                $table->foreignId('lead_sheet_id')
                    ->nullable()
                    ->after('source')
                    ->constrained('lead_sheets')
                    ->nullOnDelete();
                $table->index('lead_sheet_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('leads', function (Blueprint $table) {
            if (Schema::hasColumn('leads', 'lead_sheet_id')) {
                $table->dropConstrainedForeignId('lead_sheet_id');
            }
        });

        Schema::dropIfExists('lead_sheet_user');
        Schema::dropIfExists('lead_sheets');
    }
};
