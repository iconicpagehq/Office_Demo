<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Quiet hours per channel.
 *
 * A step that falls inside a closed window is deferred to the next opening,
 * never dropped: an automation that silently loses a step stops the sequence
 * for that contact without leaving a trace, which is the one failure mode a
 * rule engine must not have.
 */
final class AutomationWindow
{
    public static function isOpen(string $channel, ?Carbon $at = null): bool
    {
        $bounds = self::bounds($channel);

        if ($bounds === null) {
            return true;
        }

        [$closedFrom, $closedTo] = $bounds;
        $minute = self::minuteOfDay($at ?? self::now());

        // A window that wraps midnight (22:00 → 07:00) is closed at either end
        // of the day, not between them.
        if ($closedFrom < $closedTo) {
            return ! ($minute >= $closedFrom && $minute < $closedTo);
        }

        return ! ($minute >= $closedFrom || $minute < $closedTo);
    }

    /**
     * The first moment the channel may send at or after `$at`.
     */
    public static function nextOpening(string $channel, ?Carbon $at = null): Carbon
    {
        $at ??= self::now();

        if (self::isOpen($channel, $at)) {
            return $at->copy();
        }

        $bounds = self::bounds($channel) ?? [0, 0];
        $opensAt = $bounds[1];
        $today = $at->copy()->setTime(intdiv($opensAt, 60), $opensAt % 60, 0);

        return $opensAt > self::minuteOfDay($at)
            ? $today
            : $today->addDay();
    }

    /**
     * @return array{0: int, 1: int}|null  [closedFrom, closedTo] minutes from midnight, or null when unbounded
     */
    private static function bounds(string $channel): ?array
    {
        $from = self::parseMinutes((string) config("automation.quiet_hours.{$channel}.from", ''));
        $to = self::parseMinutes((string) config("automation.quiet_hours.{$channel}.to", ''));

        if ($from === null || $to === null || $from === $to) {
            return null;
        }

        return [$from, $to];
    }

    /**
     * "22:00" → 1320. Anything unparseable means "no window configured".
     */
    private static function parseMinutes(string $value): ?int
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})$/', trim($value), $m)) {
            return null;
        }

        $hour = (int) $m[1];
        $minute = (int) $m[2];

        if ($hour > 23 || $minute > 59) {
            return null;
        }

        return $hour * 60 + $minute;
    }

    private static function minuteOfDay(Carbon $at): int
    {
        return ((int) $at->format('H')) * 60 + (int) $at->format('i');
    }

    public static function now(): Carbon
    {
        $tz = (string) config('automation.timezone', config('app.timezone'));

        try {
            return Carbon::now($tz);
        } catch (\Exception) {
            // An unusable AUTOMATION_TZ must not stop sends; app.timezone will.
            return Carbon::now();
        }
    }
}
