<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wa_conversations', function (Blueprint $table) {
            if (! Schema::hasColumn('wa_conversations', 'session_key')) {
                $table->string('session_key', 64)->default('default')->after('id');
            }
            if (! Schema::hasColumn('wa_conversations', 'owner_user_id')) {
                $table->foreignId('owner_user_id')->nullable()->after('session_key')->constrained('users')->nullOnDelete();
            }
        });

        Schema::table('wa_messages', function (Blueprint $table) {
            if (! Schema::hasColumn('wa_messages', 'session_key')) {
                $table->string('session_key', 64)->default('default')->after('id');
            }
            if (! Schema::hasColumn('wa_messages', 'owner_user_id')) {
                $table->foreignId('owner_user_id')->nullable()->after('session_key')->constrained('users')->nullOnDelete();
            }
        });

        // Backfill existing conversations from their assignee_id or created_by
        DB::statement('UPDATE wa_conversations SET owner_user_id = COALESCE(assignee_id, created_by) WHERE owner_user_id IS NULL');
        // SQLite (tests) has no CONCAT().
        $key = DB::getDriverName() === 'sqlite' ? "'user_' || owner_user_id" : "CONCAT('user_', owner_user_id)";
        DB::statement("UPDATE wa_conversations SET session_key = {$key} WHERE owner_user_id IS NOT NULL AND session_key = 'default'");

        DB::statement('UPDATE wa_messages SET owner_user_id = sent_by WHERE owner_user_id IS NULL AND sent_by IS NOT NULL');
        // Correlated subqueries, not UPDATE ... JOIN, so SQLite (tests) accepts it too.
        DB::statement('
            UPDATE wa_messages SET
                owner_user_id = COALESCE(owner_user_id, (SELECT c.owner_user_id FROM wa_conversations c WHERE c.id = wa_messages.conversation_id)),
                session_key = (SELECT c.session_key FROM wa_conversations c WHERE c.id = wa_messages.conversation_id)
            WHERE EXISTS (SELECT 1 FROM wa_conversations c WHERE c.id = wa_messages.conversation_id)
        ');

        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->dropUnique('wa_conversations_phone_unique');
            $table->unique(['session_key', 'phone'], 'wa_conversations_session_phone_unique');
            $table->index('owner_user_id');
        });

        Schema::table('wa_messages', function (Blueprint $table) {
            $table->index('session_key');
            $table->index('owner_user_id');
        });
    }

    public function down(): void
    {
        Schema::table('wa_conversations', function (Blueprint $table) {
            $table->dropUnique('wa_conversations_session_phone_unique');
            $table->dropIndex(['owner_user_id']);
            $table->unique('phone', 'wa_conversations_phone_unique');
            $table->dropConstrainedForeignId('owner_user_id');
            $table->dropColumn('session_key');
        });

        Schema::table('wa_messages', function (Blueprint $table) {
            $table->dropIndex(['session_key']);
            $table->dropIndex(['owner_user_id']);
            $table->dropConstrainedForeignId('owner_user_id');
            $table->dropColumn('session_key');
        });
    }
};
