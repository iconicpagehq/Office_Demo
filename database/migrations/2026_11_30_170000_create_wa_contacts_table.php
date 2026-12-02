<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('wa_contacts')) {
            return;
        }

        // The person behind a number, as distinct from the lead row they may or
        // may not match. WhatsApp gives us a JID, a push name and an opt-out we
        // have to remember even when no lead exists yet — and a contact who
        // types STOP must stay silenced even after their lead is deleted.
        Schema::create('wa_contacts', function (Blueprint $table) {
            $table->id();

            // Normalised E.164 digits (WaPhone rules), the join key everything
            // else in this module uses. Unique: one human, one row.
            $table->string('phone', 20)->unique();
            $table->string('jid', 64)->nullable();

            // What WhatsApp last announced. Volatile, so kept beside the
            // name the CRM chose for them.
            $table->string('push_name', 120)->nullable();
            $table->string('saved_name', 120)->nullable();

            $table->string('company', 160)->nullable();
            $table->string('email', 160)->nullable();
            $table->json('tags_hint')->nullable();

            // Mirrors marketing_suppressions for this channel. Kept here so the
            // contacts list can show "opted out" without a join, and so an
            // opt-out survives the lead it came from being removed.
            $table->timestamp('opted_out_at')->nullable();
            $table->string('opt_out_reason', 180)->nullable();

            // The CRM records this number is known to. Set null, never cascade:
            // losing a lead must not erase the messages that number sent us.
            $table->foreignId('lead_id')->nullable()->constrained('leads')->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained('customers')->nullOnDelete();

            $table->timestamp('first_seen_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->index(['lead_id'], 'wa_contacts_lead');
            $table->index(['customer_id'], 'wa_contacts_customer');
            $table->index(['last_seen_at'], 'wa_contacts_recent');
            $table->index(['opted_out_at'], 'wa_contacts_optout');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wa_contacts');
    }
};
