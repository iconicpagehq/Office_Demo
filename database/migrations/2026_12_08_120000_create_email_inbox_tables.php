<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('email_mailboxes')) {
            Schema::create('email_mailboxes', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('email');
                $table->string('provider', 40)->default('gmail');
                $table->string('imap_host');
                $table->unsignedSmallInteger('imap_port')->default(993);
                $table->string('encryption', 16)->default('ssl');
                $table->text('password_encrypted');
                $table->string('label', 80)->nullable();
                $table->string('color', 24)->default('#002e79');
                $table->string('status', 24)->default('connected');
                $table->text('last_error')->nullable();
                $table->timestamp('last_synced_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'email']);
                $table->index(['user_id', 'status']);
            });
        }

        if (! Schema::hasTable('email_messages')) {
            Schema::create('email_messages', function (Blueprint $table) {
                $table->id();
                $table->foreignId('mailbox_id')->constrained('email_mailboxes')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('uid', 120);
                $table->string('message_id', 255)->nullable();
                $table->string('from_name')->nullable();
                $table->string('from_email')->nullable();
                $table->string('to_email')->nullable();
                $table->string('subject', 500)->nullable();
                $table->text('snippet')->nullable();
                $table->longText('body_text')->nullable();
                $table->longText('body_html')->nullable();
                $table->timestamp('sent_at')->nullable();
                $table->boolean('is_read')->default(false);
                $table->boolean('is_starred')->default(false);
                $table->string('ai_category', 30)->default('updates');
                $table->string('ai_summary', 500)->nullable();
                $table->unsignedTinyInteger('ai_priority')->default(2);
                $table->timestamps();

                $table->unique(['mailbox_id', 'uid']);
                $table->index(['user_id', 'sent_at']);
                $table->index(['user_id', 'ai_category']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('email_messages');
        Schema::dropIfExists('email_mailboxes');
    }
};
