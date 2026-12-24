<?php

namespace App\Services\Assistant;

/**
 * Last line of defence for free text (titles, notes) on its way to Gemini. Each
 * tool already picks its fields; this catches an email address or phone number
 * somebody typed into one of them.
 */
final class Redactor
{
    public static function clean(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(self::clean(...), $value);
        }

        if (! is_string($value)) {
            return $value;
        }

        $value = preg_replace('/[\w.+-]+@[\w-]+\.[\w.-]+/u', '[email]', $value) ?? '';

        // Ten or more digits in a row (spaces allowed). Hyphenated values such as
        // dates and invoice numbers are left alone.
        return preg_replace('/(?<![\w\-])\+?\d(?: ?\d){9,}(?![\w\-])/', '[number]', $value) ?? '';
    }
}
