<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('wa_messages') || Schema::hasColumn('wa_messages', 'invoice_id')) {
            return;
        }

        // An invoice goes to a customer, not a lead, so the row needs its own
        // anchor. lead_id stays nullable: the two never overlap for one send.
        Schema::table('wa_messages', function (Blueprint $table) {
            $table->foreignId('invoice_id')->nullable()
                ->after('lead_id')
                ->constrained('invoices')
                ->nullOnDelete();

            $table->index(['invoice_id', 'created_at'], 'wa_messages_invoice');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('wa_messages') || ! Schema::hasColumn('wa_messages', 'invoice_id')) {
            return;
        }

        Schema::table('wa_messages', function (Blueprint $table) {
            $table->dropIndex('wa_messages_invoice');
            $table->dropConstrainedForeignId('invoice_id');
        });
    }
};
