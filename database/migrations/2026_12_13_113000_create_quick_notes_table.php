<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quick_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lead_id')->nullable()->constrained()->nullOnDelete();
            $table->text('note');
            $table->dateTime('remind_at')->nullable();
            $table->dateTime('done_at')->nullable();
            $table->dateTime('reminded_5m_at')->nullable();
            $table->dateTime('reminded_due_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'done_at', 'remind_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quick_notes');
    }
};
