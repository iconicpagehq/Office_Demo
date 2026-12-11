<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The gateway's session, mirrored. One row, id 1, written by the webhook and
 * read by the pairing page when the gateway itself is unreachable.
 */
class WaSession extends Model
{
    public const STATE_CONNECTED = 'connected';
    public const STATE_PAIRING = 'pairing';
    public const STATE_CONNECTING = 'connecting';
    public const STATE_DISCONNECTED = 'disconnected';
    public const STATE_LOGGED_OUT = 'logged_out';

    /**
     * The connection manager's six states. `reconnecting` and `error` are CRM
     * side judgements — the gateway reports a closed socket, and whether that is
     * "will retry" or "give up" depends on how it got there.
     */
    public const STATE_RECONNECTING = 'reconnecting';
    public const STATE_ERROR = 'error';

    protected $fillable = [
        'user_id',
        'session_key',
        'state',
        'phone',
        'profile_name',
        'last_connected_at',
        'last_disconnected_at',
        'last_error',
        'last_qr_at',
    ];

    protected $casts = [
        'last_connected_at' => 'datetime',
        'last_disconnected_at' => 'datetime',
        'last_qr_at' => 'datetime',
    ];

    public static function singleton(): self
    {
        return static::query()->where('session_key', 'default')->first()
            ?? static::query()->find(1)
            ?? static::query()->forceCreate([
                'id' => 1,
                'session_key' => 'default',
                'state' => self::STATE_DISCONNECTED,
            ]);
    }

    public static function forUser(?int $userId): self
    {
        if (! $userId) {
            return static::singleton();
        }

        $key = 'user_'.$userId;

        return static::query()->where('session_key', $key)->first()
            ?? static::query()->create([
                'user_id' => $userId,
                'session_key' => $key,
                'state' => self::STATE_DISCONNECTED,
            ]);
    }

    public static function forKey(string $sessionKey): self
    {
        $clean = trim($sessionKey) !== '' ? trim($sessionKey) : 'default';

        if ($clean === 'default') {
            return static::singleton();
        }

        $userId = null;
        if (str_starts_with($clean, 'user_') && ctype_digit(substr($clean, 5))) {
            $userId = (int) substr($clean, 5);
        }

        return static::query()->where('session_key', $clean)->first()
            ?? static::query()->create([
                'user_id' => $userId,
                'session_key' => $clean,
                'state' => self::STATE_DISCONNECTED,
            ]);
    }

    public static function resolveSessionKeyForUser(?int $userId): string
    {
        if ($userId) {
            $personal = static::query()
                ->where('user_id', $userId)
                ->where('state', self::STATE_CONNECTED)
                ->first();
            if ($personal) {
                return (string) $personal->session_key;
            }
        }

        return 'default';
    }

    public function isConnected(): bool
    {
        return $this->state === self::STATE_CONNECTED;
    }

    /**
     * The word a screen shows for a state.
     *
     * Kept here rather than in the SPA so the pairing page, the hub header and the
     * connection log cannot name the same state three different things — "Reconnecting"
     * in one column and "Retrying" in another reads like two different failures.
     */
    public static function stateLabel(?string $state): string
    {
        return match ($state) {
            self::STATE_CONNECTED => 'Connected',
            self::STATE_PAIRING => 'Waiting for scan',
            self::STATE_CONNECTING => 'Connecting',
            self::STATE_RECONNECTING => 'Reconnecting',
            self::STATE_LOGGED_OUT => 'Removed from phone',
            self::STATE_ERROR => 'Connection failed',
            default => 'Disconnected',
        };
    }

    /**
     * Record a state change, and only move the timestamps that actually changed.
     *
     * Both marks are transitions, not heartbeats: stamping last_connected_at on
     * every webhook would make a number that dropped five minutes ago look
     * stable, and last_disconnected_at would keep advancing while the gateway
     * simply sits offline.
     */
    public function noteState(string $state, array $extra = []): void
    {
        $was = (string) ($this->getOriginal('state') ?: $this->state);

        $this->state = $state;

        if ($state === self::STATE_CONNECTED && $was !== self::STATE_CONNECTED) {
            $this->last_connected_at = now();
        }

        if (in_array($state, [self::STATE_DISCONNECTED, self::STATE_LOGGED_OUT], true) && $was !== $state) {
            $this->last_disconnected_at = now();
        }

        // array_key_exists, not isset: a null phone is the logout case asking the
        // row to be cleared, and isset() would read that as "nothing to do".
        if (array_key_exists('phone', $extra)) {
            $this->phone = $extra['phone'];
        }

        if (array_key_exists('profile_name', $extra)) {
            $this->profile_name = $extra['profile_name'];
        }

        if (array_key_exists('error', $extra)) {
            $this->last_error = $extra['error'] === null
                ? null
                : \Illuminate\Support\Str::limit((string) $extra['error'], 300, '');
        }

        $this->save();
    }
}
