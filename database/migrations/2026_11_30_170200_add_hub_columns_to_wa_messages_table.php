<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wa_messages')) {
            return;
        }

        if (! Schema::hasColumn('wa_messages', 'conversation_id')) {
            Schema::table('wa_messages', function (Blueprint $table) {
                // The thread this line belongs to. Nullable because every row
                // written before the hub existed stays exactly where it is and
                // is folded in on the next webhook touch.
                $table->foreignId('conversation_id')->nullable()
                    ->after('id')
                    ->constrained('wa_conversations')
                    ->nullOnDelete();

                // text | image | video | audio | document | sticker | location |
                // contact | reaction | unknown — the bubble style the composer
                // has to draw, which body text alone cannot tell us.
                $table->string('message_type', 20)->default('text')->after('direction');

                // The display name WhatsApp carried with the message, kept per
                // row because a person can rename themselves mid-thread.
                $table->string('sender_name', 120)->nullable()->after('jid');

                // Everything a bubble needs that is not bytes: lat/lng and place
                // name, the shared contact's number, a document's page count, a
                // voice note's duration. A column each would be ten nulls.
                $table->json('media_meta')->nullable()->after('media_size');

                // Reply context. No constraint: the quoted row may be deleted
                // and the reply must still render, just without its preview.
                $table->unsignedBigInteger('reply_to_id')->nullable()->after('media_meta');

                // Retries are a salesperson's click, so the log has to show how
                // many times the office tried before it worked.
                $table->unsignedTinyInteger('attempts')->default(0)->after('error');

                $table->index(['conversation_id', 'id'], 'wa_messages_thread');
                $table->index(['message_type'], 'wa_messages_type');
            });
        }

        $this->makeWhatsAppIdUnique();
    }

    /**
     * Duplicate-event protection has to be a constraint, not a lookup: the
     * gateway retries a webhook it did not see acknowledged, and two inserts on
     * one WhatsApp id would double every count on the dashboard.
     *
     * Rows already duplicated are the same message stored twice, so the later
     * copy is removed before the index goes on. Without that the ALTER fails and
     * the guarantee is silently missing on a live database.
     */
    private function makeWhatsAppIdUnique(): void
    {
        $duplicates = DB::table('wa_messages')
            ->selectRaw('wa_message_id, MIN(id) as keep_id, COUNT(*) as c')
            ->whereNotNull('wa_message_id')
            ->groupBy('wa_message_id')
            ->having('c', '>', 1)
            ->get();

        foreach ($duplicates as $row) {
            DB::table('wa_messages')
                ->where('wa_message_id', $row->wa_message_id)
                ->where('id', '!=', $row->keep_id)
                ->delete();
        }

        $indexes = collect(Schema::getIndexes('wa_messages'))->pluck('name')->all();

        // SQLite keeps the inline name (wa_messages_wa_id_unique), MySQL the
        // created one, so both are dropped by whatever name the engine used.
        foreach (['wa_messages_wa_id', 'wa_messages_wa_message_id_unique'] as $name) {
            if (in_array($name, $indexes, true)) {
                Schema::table('wa_messages', fn (Blueprint $t) => $t->dropIndex($name));
                break;
            }
        }

        $alreadyUnique = collect(Schema::getIndexes('wa_messages'))
            ->contains(fn (array $index) => ($index['unique'] ?? false)
                && array_map('strtolower', (array) ($index['columns'] ?? [])) === ['wa_message_id']);

        if (! $alreadyUnique) {
            Schema::table('wa_messages', function (Blueprint $table) {
                $table->unique(['wa_message_id'], 'wa_messages_wa_id_unique');
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('wa_messages')) {
            return;
        }

        $indexes = collect(Schema::getIndexes('wa_messages'))->pluck('name')->all();

        if (in_array('wa_messages_wa_id_unique', $indexes, true)) {
            Schema::table('wa_messages', fn (Blueprint $t) => $t->dropUnique('wa_messages_wa_id_unique'));
        }

        if (in_array('wa_messages_thread', $indexes, true)) {
            Schema::table('wa_messages', fn (Blueprint $t) => $t->dropIndex('wa_messages_thread'));
        }

        if (in_array('wa_messages_type', $indexes, true)) {
            Schema::table('wa_messages', fn (Blueprint $t) => $t->dropIndex('wa_messages_type'));
        }

        Schema::table('wa_messages', function (Blueprint $table) {
            foreach (['message_type', 'sender_name', 'media_meta', 'reply_to_id', 'attempts'] as $column) {
                if (Schema::hasColumn('wa_messages', $column)) {
                    $table->dropColumn($column);
                }
            }
        });

        if (Schema::hasColumn('wa_messages', 'conversation_id')) {
            Schema::table('wa_messages', function (Blueprint $table) {
                $table->dropConstrainedForeignId('conversation_id');
            });
        }

        Schema::table('wa_messages', function (Blueprint $table) {
            $table->index(['wa_message_id'], 'wa_messages_wa_id');
        });
    }
};
