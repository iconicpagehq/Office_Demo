<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suppression becomes per-channel.
 *
 * `marketing_suppressions` was unique on the email address alone, which was
 * correct while it was the only opt-out that existed. Once a contact can say
 * STOP on WhatsApp, one row per address cannot express "do not message this
 * number" without also silencing their invoices, and an email bounce must not
 * block the office number either. The address stays the key for mail; digits
 * become the key for WhatsApp.
 */
return new class extends Migration
{
    private const UNIQUE_EMAIL = 'marketing_suppressions_email_unique';

    public function up(): void
    {
        if (! Schema::hasTable('marketing_suppressions')) {
            return;
        }

        if (! Schema::hasColumn('marketing_suppressions', 'channel')) {
            Schema::table('marketing_suppressions', function (Blueprint $table) {
                // Default keeps every existing row an email opt-out, so the
                // campaign path behaves identically before anything new writes.
                $table->string('channel', 12)->default('email');
                $table->string('phone', 20)->nullable();
            });
        }

        if (Schema::hasColumn('marketing_suppressions', 'email')) {
            Schema::table('marketing_suppressions', function (Blueprint $table) {
                $table->string('email', 255)->nullable()->change();
            });
        }

        // SQLite keeps the legacy `marketing_suppressions_email_unique` name from
        // the inline ->unique(); MySQL reports the same. Dropping it before adding
        // the composite means neither engine can hold two rows for one address.
        Schema::table('marketing_suppressions', function (Blueprint $table) {
            $indexes = collect(Schema::getIndexes('marketing_suppressions'))
                ->pluck('name')
                ->all();

            if (in_array(self::UNIQUE_EMAIL, $indexes, true)) {
                $table->dropUnique(self::UNIQUE_EMAIL);
            }
        });

        Schema::table('marketing_suppressions', function (Blueprint $table) {
            $table->unique(['channel', 'email'], 'marketing_suppressions_channel_email_unique');

            // NULLs are distinct in both engines, so email rows — which never
            // carry a number — do not collide with each other here.
            $table->unique('phone', 'marketing_suppressions_phone_unique');

            $table->index('channel');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('marketing_suppressions')) {
            return;
        }

        Schema::table('marketing_suppressions', function (Blueprint $table) {
            $table->dropUnique('marketing_suppressions_channel_email_unique');
            $table->dropUnique('marketing_suppressions_phone_unique');
        });

        Schema::table('marketing_suppressions', function (Blueprint $table) {
            $table->string('email', 255)->nullable(false)->change();
            $table->unique('email', self::UNIQUE_EMAIL);
        });

        Schema::table('marketing_suppressions', function (Blueprint $table) {
            $table->dropColumn(['channel', 'phone']);
        });
    }
};
