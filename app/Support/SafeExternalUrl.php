<?php

namespace App\Support;

final class SafeExternalUrl
{
    public static function from(?string $value): ?string
    {
        $url = trim((string) $value);

        if ($url === '' || preg_match('/[\x00-\x20\x7F]/', $url)) {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts) || empty($parts['host'])) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return filter_var($url, FILTER_VALIDATE_URL) ?: null;
    }
}
