<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One message in either direction. Out rows are created queued by the lead
 * screen and driven to sent by the job; status then moves on webhook receipts
 * keyed by wa_message_id. In rows are written by the webhook processor.
 */
class WaMessage extends Model
{
    public const DIRECTION_IN = 'in';
    public const DIRECTION_OUT = 'out';

    public const STATUS_QUEUED = 'queued';
    public const STATUS_SENT = 'sent';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_READ = 'read';
    public const STATUS_FAILED = 'failed';
    public const STATUS_RECEIVED = 'received';

    public const TYPE_TEXT = 'text';
    public const TYPE_IMAGE = 'image';
    public const TYPE_VIDEO = 'video';
    public const TYPE_AUDIO = 'audio';
    public const TYPE_DOCUMENT = 'document';
    public const TYPE_STICKER = 'sticker';
    public const TYPE_LOCATION = 'location';
    public const TYPE_CONTACT = 'contact';
    public const TYPE_REACTION = 'reaction';
    public const TYPE_UNKNOWN = 'unknown';

    /**
     * Which bubble the composer draws. `media_meta` carries whatever extra the
     * kind needs, so a location and a voice note can both exist without a
     * column each.
     */
    public const TYPES = [
        self::TYPE_TEXT, self::TYPE_IMAGE, self::TYPE_VIDEO, self::TYPE_AUDIO,
        self::TYPE_DOCUMENT, self::TYPE_STICKER, self::TYPE_LOCATION,
        self::TYPE_CONTACT, self::TYPE_REACTION, self::TYPE_UNKNOWN,
    ];

    /** Payload key WhatsApp uses → the kind we store. */
    private const TYPE_MAP = [
        'conversation' => self::TYPE_TEXT,
        'extendedTextMessage' => self::TYPE_TEXT,
        'imageMessage' => self::TYPE_IMAGE,
        'videoMessage' => self::TYPE_VIDEO,
        'audioMessage' => self::TYPE_AUDIO,
        'stickerMessage' => self::TYPE_STICKER,
        'documentMessage' => self::TYPE_DOCUMENT,
        'locationMessage' => self::TYPE_LOCATION,
        'liveLocationMessage' => self::TYPE_LOCATION,
        'contactMessage' => self::TYPE_CONTACT,
        'contactsArrayMessage' => self::TYPE_CONTACT,
        'reactionMessage' => self::TYPE_REACTION,
    ];

    /** Promotion order for out messages; a webhook must never downgrade. */
    private const RANK = [
        self::STATUS_QUEUED => 0,
        self::STATUS_SENT => 1,
        self::STATUS_DELIVERED => 2,
        self::STATUS_READ => 3,
    ];

    protected $fillable = [
        'session_key',
        'owner_user_id',
        'conversation_id',
        'lead_id',
        'invoice_id',
        'direction',
        'message_type',
        'phone',
        'jid',
        'sender_name',
        'body',
        'media_path',
        'media_name',
        'media_mime',
        'media_size',
        'media_meta',
        'reply_to_id',
        'wa_message_id',
        'status',
        'error',
        'attempts',
        'sent_by',
        'sent_at',
    ];

    protected $casts = [
        'sent_at' => 'datetime',
        'media_meta' => 'array',
        'attempts' => 'integer',
    ];

    /**
     * Translate a Baileys message key into a stored type. Unknown kinds are
     * kept as `unknown` with their text caption rather than dropped: a vote, a
     * view-once or a future message type still happened, and the thread has to
     * show that something arrived.
     */
    public static function typeFromPayloadKey(?string $key): string
    {
        return self::TYPE_MAP[(string) $key] ?? self::TYPE_UNKNOWN;
    }

    /**
     * What the gateway will do with a file, inferred the same way it does:
     * image/video/audio travel as media, anything else as a document. Only our
     * own outbound rows need this — an inbound type comes from the payload key.
     */
    public static function typeForMedia(?string $mime): string
    {
        $mime = strtolower(trim((string) $mime));

        foreach (['image/' => self::TYPE_IMAGE, 'video/' => self::TYPE_VIDEO, 'audio/' => self::TYPE_AUDIO] as $prefix => $type) {
            if (str_starts_with($mime, $prefix)) {
                return $type;
            }
        }

        return self::TYPE_DOCUMENT;
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(WaConversation::class);
    }

    public function replyTo(): BelongsTo
    {
        return $this->belongsTo(self::class, 'reply_to_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** Set when the message is an invoice PDF sent to the invoice's customer. */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sent_by');
    }

    public function hasMedia(): bool
    {
        return $this->media_path !== null && $this->media_path !== '';
    }

    public function isImage(): bool
    {
        return str_starts_with((string) $this->media_mime, 'image/');
    }

    /**
     * @return bool whether the status actually moved
     */
    public function promoteStatus(string $status): bool
    {
        if ($this->direction !== self::DIRECTION_OUT || $this->status === self::STATUS_FAILED) {
            return false;
        }

        $current = self::RANK[$this->status] ?? 0;
        $next = self::RANK[$status] ?? 0;

        if ($next <= $current) {
            return false;
        }

        $this->status = $status;
        $this->saveQuietly();

        return true;
    }

    /**
     * The send request already put a "WhatsApp sent" entry on the lead
     * timeline, so an undeliverable message has to correct it there rather
     * than only inside the modal thread.
     */
    public function logDeliveryFailure(string $reason): void
    {
        if ($this->lead_id === null || $this->sent_by === null) {
            return;
        }

        LeadActivity::create([
            'lead_id' => $this->lead_id,
            'user_id' => $this->sent_by,
            'activity_type' => 'whatsapp_failed',
            'description' => 'Could not deliver: '.Str::limit($reason, 200),
            'old_value' => null,
            'new_value' => $this->phone,
        ]);
    }
}
