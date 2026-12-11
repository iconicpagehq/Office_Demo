<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * One 1:1 WhatsApp thread, and the unit of work in the shared inbox.
 *
 * The thread is keyed on the normalised number rather than the lead, because a
 * person who messages the office number is a conversation whether or not
 * somebody has created a lead for them yet — and the inbox has to show that
 * person the moment they write.
 */
class WaConversation extends Model
{
    public const STATUS_OPEN = 'open';
    public const STATUS_PENDING = 'pending';
    public const STATUS_RESOLVED = 'resolved';
    public const STATUS_CLOSED = 'closed';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_PENDING, self::STATUS_RESOLVED, self::STATUS_CLOSED];

    public const PRIORITY_LOW = 'low';
    public const PRIORITY_NORMAL = 'normal';
    public const PRIORITY_HIGH = 'high';
    public const PRIORITY_URGENT = 'urgent';

    public const PRIORITIES = [self::PRIORITY_LOW, self::PRIORITY_NORMAL, self::PRIORITY_HIGH, self::PRIORITY_URGENT];

    protected $fillable = [
        'phone',
        'jid',
        'contact_id',
        'lead_id',
        'assignee_id',
        'status',
        'priority',
        'unread_count',
        'session_key',
        'owner_user_id',
        'last_read_at',
        'last_message_id',
        'last_message_body',
        'last_message_direction',
        'last_message_status',
        'last_message_at',
        'first_inbound_at',
        'first_outbound_at',
        'pinned_at',
        'muted_at',
        'archived_at',
        'draft',
        'created_by',
    ];

    protected $casts = [
        'last_message_at' => 'datetime',
        'last_read_at' => 'datetime',
        'first_inbound_at' => 'datetime',
        'first_outbound_at' => 'datetime',
        'pinned_at' => 'datetime',
        'muted_at' => 'datetime',
        'archived_at' => 'datetime',
    ];

    public function contact(): BelongsTo
    {
        return $this->belongsTo(WaContact::class, 'contact_id');
    }

    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assignee_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(WaMessage::class, 'conversation_id');
    }

    public function notes(): HasMany
    {
        return $this->hasMany(WaInternalNote::class, 'conversation_id')->latest('id');
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(WaChatTag::class, 'wa_conversation_tag', 'conversation_id', 'tag_id')
            ->withPivot('assigned_by')
            ->withTimestamps();
    }

    public function followups(): HasMany
    {
        return $this->hasMany(LeadFollowup::class, 'wa_conversation_id');
    }

    /** The name to show: what the CRM calls them, else what WhatsApp announced. */
    public function displayName(): string
    {
        return (string) ($this->contact?->saved_name
            ?: $this->contact?->push_name
            ?: $this->lead?->name
            ?: $this->phone);
    }

    public function isOpen(): bool
    {
        return $this->status === self::STATUS_OPEN && $this->archived_at === null;
    }

    public function needsReply(): bool
    {
        // The last thing said was theirs and nobody has answered since. Used by
        // the dashboard's "awaiting reply" figure, so it has to be derived from
        // the thread rather than a flag someone might forget to clear.
        return $this->last_message_direction === WaMessage::DIRECTION_IN
            && $this->status !== self::STATUS_CLOSED;
    }

    public function markRead(): void
    {
        if ($this->unread_count === 0 && $this->last_read_at !== null) {
            return;
        }

        $this->forceFill(['unread_count' => 0, 'last_read_at' => now()])->save();
    }

    /**
     * Keep the chat list's snapshot in step with the thread it summarises.
     *
     * Written on every message because the list is the hot query: joining the
     * newest message per conversation across a few thousand threads is what
     * makes an inbox slow, and the snapshot is one row update instead.
     */
    public function applyLastMessage(WaMessage $message): void
    {
        $body = trim((string) $message->body);

        if ($body === '') {
            // A captionless file has no text at all, so the chat list shows the
            // filename and falls back to the kind of thing that arrived.
            $body = trim((string) $message->media_name) !== ''
                ? (string) $message->media_name
                : '['.$message->message_type.']';
        }

        $this->forceFill([
            'last_message_id' => $message->id,
            'last_message_body' => Str::limit($body, 280),
            'last_message_direction' => $message->direction,
            'last_message_status' => $message->status,
            'last_message_at' => $message->sent_at ?: $message->created_at,
        ])->save();

        if ($message->direction === WaMessage::DIRECTION_IN && $this->first_inbound_at === null) {
            $this->forceFill(['first_inbound_at' => $message->created_at])->save();
        }

        if ($message->direction === WaMessage::DIRECTION_OUT && $this->first_outbound_at === null) {
            $this->forceFill(['first_outbound_at' => $message->created_at])->save();
        }
    }

    /** A new inbound line counts as unread until a human opens the thread. */
    public function countUnread(): void
    {
        $this->unread_count = (int) $this->unread_count + 1;
        $this->save();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('archived_at');
    }

    public function scopeUnassigned(Builder $query): Builder
    {
        return $query->whereNull('assignee_id');
    }

    /**
     * The threads this user may open.
     *
     * `whatsapp.manage` is the only way to see somebody else's assigned chat: a
     * thread is handed over by name, and reading a colleague's negotiation
     * uninvited is not what a shared inbox means. What everybody does see is the
     * unassigned pool — that queue is the reason the inbox is shared — plus any
     * thread attached to a lead their own data scope already covers.
     *
     * The policy asks for this scope too, so a list and a detail view can never
     * disagree about who may read what.
     */
    public function scopeVisibleTo(Builder $query, ?User $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }

        $userSessionKey = 'user_'.$user->id;

        // Strict per-user WhatsApp isolation: every person (employee, manager, admin)
        // only sees chats belonging to their own WhatsApp account, never someone else's.
        return $query->where(function (Builder $w) use ($user, $userSessionKey): void {
            $w->where('owner_user_id', $user->id)
                ->orWhere('session_key', $userSessionKey)
                ->orWhere(function (Builder $legacy) use ($user): void {
                    $legacy->whereNull('owner_user_id')
                        ->where(function (Builder $own) use ($user): void {
                            $own->where('created_by', $user->id)
                                ->orWhere('assignee_id', $user->id);
                        });
                });
        });
    }
}
