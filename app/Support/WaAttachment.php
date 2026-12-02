<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;

/**
 * The one set of rules for a file that is about to be parked on the private disk
 * and handed to WhatsApp.
 *
 * Both send paths — the lead modal and the inbox composer — need identical
 * behaviour, and an attachment rule written twice is one rule that quietly stops
 * applying to the second screen.
 */
class WaAttachment
{
    /**
     * @return list<string>
     */
    public static function allowedExtensions(): array
    {
        return array_values(array_filter(array_map(
            static fn (string $ext) => strtolower(trim($ext)),
            explode(',', (string) config('whatsapp.media_mimes')),
        )));
    }

    public static function extensionOf(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    /**
     * A client filename is display text, never a path: separators and control
     * characters come out before it reaches storage or a download header.
     */
    public static function safeName(string $original): string
    {
        $name = str_replace(['/', '\\', "\0", "\n", "\r"], '', trim($original));
        $name = preg_replace('/\s+/', ' ', $name) ?? '';

        return substr($name === '' ? 'attachment' : $name, 0, 180);
    }

    public static function isAllowed(string $name): bool
    {
        return in_array(self::extensionOf($name), self::allowedExtensions(), true);
    }

    public static function maxKb(): int
    {
        return (int) config('whatsapp.media_max_kb');
    }

    /**
     * Store the bytes and return what a `wa_messages` row needs.
     *
     * Random prefix, readable tail: two files called report.xlsx must not
     * overwrite each other, and the download still names itself properly.
     *
     * @return array{path: string, name: string, mime: string, size: int}
     */
    public static function store(UploadedFile $file, string $folder): array
    {
        $name = self::safeName($file->getClientOriginalName());
        $path = $file->storeAs($folder, Str::random(20).'-'.$name, 'local');

        return [
            'path' => (string) $path,
            'name' => $name,
            'mime' => (string) ($file->getMimeType() ?: 'application/octet-stream'),
            'size' => (int) $file->getSize(),
        ];
    }

    /**
     * Whether the stored bytes are still where the row says they are. A file that
     * has gone is not an error to hide: the bubble has to say so.
     */
    public static function exists(?string $path): bool
    {
        return $path !== null && $path !== '' && Storage::disk('local')->exists($path);
    }
}
