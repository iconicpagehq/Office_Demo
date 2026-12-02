<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * The single phone normalisation rule. It must stay byte-for-byte the same as
 * wa-gateway/src/routes.js normalizePhone(): if the two ever disagree, a lead
 * gets mailed at one number and WhatsApped at another.
 */
final class WaPhone
{
    /**
     * @return string|null E.164 digits without `+`, or null when unusable
     */
    public static function normalize(?string $raw): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $raw) ?? '';

        if (str_starts_with($digits, '00')) {
            $digits = substr($digits, 2);
        } elseif (str_starts_with($digits, '0')) {
            $digits = substr($digits, 1);
        }

        if (strlen($digits) === 10) {
            $digits = config('whatsapp.default_cc', '91').$digits;
        }

        return (strlen($digits) >= 7 && strlen($digits) <= 15) ? $digits : null;
    }

    /**
     * The digit forms a lead could be stored in for this number: full E.164
     * plus, for a cc-prefixed Indian number, the bare 10 digits. Compared
     * against the DB with every non-digit stripped, so "+91 98765-43210"
     * matches "919876543210".
     *
     * @return list<string>
     */
    public static function matchVariants(string $digits): array
    {
        $variants = [$digits];

        $cc = (string) config('whatsapp.default_cc', '91');

        if (str_starts_with($digits, $cc) && strlen($digits) === strlen($cc) + 10) {
            $variants[] = substr($digits, strlen($cc));
        }

        return $variants;
    }

    /**
     * The digits of a JID like 919876543210:12@s.whatsapp.net.
     */
    public static function fromJid(?string $jid): ?string
    {
        if (! $jid) {
            return null;
        }

        return self::normalize(explode('@', explode(':', $jid)[0])[0]);
    }

    /**
     * Digits-only comparison of a phone column, built from nested REPLACE so
     * it runs on MySQL, MariaDB and the sqlite test DB alike (REGEXP_REPLACE
     * does not). Handles the separators a CRM phone field realistically holds.
     */
    public static function digitsSql(string $column): string
    {
        $expr = DB::getQueryGrammar()->wrap($column);

        foreach (['+', ' ', '-', '(', ')', '.'] as $needle) {
            $expr = "REPLACE({$expr}, '{$needle}', '')";
        }

        return $expr;
    }
}
