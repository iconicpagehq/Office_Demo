<?php

namespace App\Services;

use App\Models\ContentMedia;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

final class ContentMediaDeliveryService
{
    public function preview(ContentMedia $media): Response
    {
        return $this->respond($media, 'inline');
    }

    public function download(ContentMedia $media): Response
    {
        return $this->respond($media, 'attachment');
    }

    private function respond(ContentMedia $media, string $disposition): Response
    {
        $disk = $media->storedDisk();
        $path = $media->storagePath();

        if ($disk === null || $path === null) {
            abort(404);
        }

        try {
            $mimeType = strtolower((string) Storage::disk($disk)->mimeType($path));
        } catch (\Throwable) {
            abort(404);
        }

        if ($mimeType === '') {
            $mimeType = 'application/octet-stream';
        }

        $inline = $disposition === 'inline'
            && in_array($mimeType, ContentMedia::RASTER_MIME_TYPES, true);

        $response = Storage::disk($disk)->response(
            $path,
            $this->safeFileName($media->file_name),
            [
                'Content-Type' => $mimeType,
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'private, no-store, max-age=0, must-revalidate',
                'Pragma' => 'no-cache',
                'Expires' => '0',
                'Referrer-Policy' => 'same-origin',
                'X-Robots-Tag' => 'noindex, nofollow, noarchive',
            ],
            $inline ? 'inline' : 'attachment'
        );

        return $response;
    }

    private function safeFileName(?string $fileName): string
    {
        $name = preg_replace('/[\x00-\x1F\x7F]/', '_', basename((string) $fileName)) ?: 'media';
        $name = trim($name);

        return $name === '' ? 'media' : substr($name, 0, 255);
    }
}
