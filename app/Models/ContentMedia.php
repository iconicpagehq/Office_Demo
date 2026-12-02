<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class ContentMedia extends Model
{
    use HasFactory;

    public const RASTER_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/avif',
        'image/bmp',
    ];

    protected $table = 'content_media';

    protected $fillable = [
        'content_post_id',
        'file_name',
        'file_path',
        'file_size',
        'mime_type',
        'media_type',
        'sort_order',
        'caption',
        'uploaded_by',
    ];

    protected $casts = [
        'file_size'  => 'integer',
        'sort_order' => 'integer',
    ];

    public function post(): BelongsTo
    {
        return $this->belongsTo(ContentPost::class, 'content_post_id');
    }

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function isImage(): bool
    {
        return $this->media_type === 'image' || str_starts_with((string) $this->mime_type, 'image/');
    }

    public function isVideo(): bool
    {
        return $this->media_type === 'video' || str_starts_with((string) $this->mime_type, 'video/');
    }

    public function formattedFileSize(): string
    {
        $bytes = (int) $this->file_size;
        if ($bytes >= 1048576) {
            return number_format($bytes / 1048576, 1) . ' MB';
        }
        if ($bytes >= 1024) {
            return number_format($bytes / 1024, 1) . ' KB';
        }
        return $bytes . ' B';
    }

    public function isRasterImage(): bool
    {
        return in_array(strtolower((string) $this->mime_type), self::RASTER_MIME_TYPES, true);
    }

    public function storagePath(): ?string
    {
        $path = str_replace('\\', '/', trim((string) $this->file_path));

        if ($path === ''
            || str_starts_with($path, '/')
            || str_contains($path, "\0")
            || preg_match('#^[a-z][a-z0-9+.-]*://#i', $path)
            || ! str_starts_with($path, 'content_media/')
            || in_array('..', explode('/', $path), true)) {
            return null;
        }

        return $path;
    }

    public function storedDisk(): ?string
    {
        $path = $this->storagePath();
        if ($path === null) {
            return null;
        }

        foreach (['local', 'public'] as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        return null;
    }
}

