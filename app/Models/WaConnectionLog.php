<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Append-only trail of what the WhatsApp connection did.
 *
 * Deliberately holds no credential, no QR string and no device payload: this
 * table is readable by anyone with whatsapp.view, so it records that a pairing
 * started and that it succeeded, never the material that would let someone else
 * resume the session.
 */
class WaConnectionLog extends Model
{
    public const SOURCE_WEBHOOK = 'webhook';
    public const SOURCE_ACTION = 'action';
    public const SOURCE_ERROR = 'error';

    protected $fillable = [
        'state',
        'source',
        'phone',
        'message',
        'reconnect_attempt',
        'user_id',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public static function record(string $state, string $source = self::SOURCE_WEBHOOK, ?string $message = null, array $extra = []): self
    {
        return static::query()->create([
            'state' => Str::limit($state, 20, ''),
            'source' => $source,
            'phone' => isset($extra['phone']) ? Str::limit((string) $extra['phone'], 20, '') : null,
            'message' => $message === null ? null : Str::limit($message, 300, ''),
            'reconnect_attempt' => isset($extra['reconnect_attempt']) ? (int) $extra['reconnect_attempt'] : null,
            'user_id' => $extra['user_id'] ?? null,
        ]);
    }
}
