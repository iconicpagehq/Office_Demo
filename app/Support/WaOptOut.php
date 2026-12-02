<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Decides whether an inbound text is an opt-out request.
 *
 * Whole-message match, punctuation-insensitive: "STOP" and "stop?" count, "stop
 * by the office later" does not. A contact who means it types the word; a
 * substring rule would silently silence customers who never asked to be silenced
 * and nobody would notice until the follow-ups stopped arriving.
 *
 * Lives next to the phone normaliser rather than in the automation engine
 * because an opt-out is a fact about the contact — it has to hold on a box that
 * runs no sequences at all.
 */
class WaOptOut
{
    /**
     * @return list<string>
     */
    public static function keywords(): array
    {
        return array_values(array_filter(array_map(
            static fn (mixed $keyword): string => Str::lower(trim((string) $keyword)),
            (array) config('whatsapp.opt_out_keywords', []),
        ), static fn (string $keyword): bool => $keyword !== ''));
    }

    public static function matches(?string $text): bool
    {
        $keywords = self::keywords();

        if ($keywords === []) {
            return false;
        }

        $needle = self::clean($text);

        return $needle !== '' && in_array($needle, $keywords, true);
    }

    /**
     * The message as the suppression note will read it, so a manager releasing a
     * row can see what the contact actually typed.
     */
    public static function quoted(?string $text): string
    {
        $clean = self::clean($text);

        return $clean === '' ? '(empty)' : Str::limit($clean, 60);
    }

    private static function clean(?string $text): string
    {
        return Str::lower(trim(trim((string) $text), " \t\n\r\0\x0B!?.,;:*_~\"'"));
    }
}
