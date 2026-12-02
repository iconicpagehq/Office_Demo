<?php

namespace App\Support;

use App\Models\WaMessage;
use Illuminate\Support\Str;

/**
 * The JSON shape of one chat bubble.
 *
 * Shared because two endpoints hand a bubble to the SPA: opening a thread, and
 * the send that has to appear in the same list the instant it is queued. If the
 * two shapes drift, the composer's own message renders differently from the one
 * that arrives on the next poll — which reads as the app losing the message.
 */
class WaPresentation
{
    /**
     * @return array<string, mixed>
     */
    public static function message(WaMessage $message): array
    {
        return [
            'id' => $message->id,
            'direction' => $message->direction,
            'type' => $message->message_type ?: WaMessage::TYPE_TEXT,
            'body' => $message->body,
            'status' => $message->status,
            'error' => $message->error,
            'sender' => $message->direction === WaMessage::DIRECTION_IN
                ? $message->sender_name
                : $message->sender?->name,
            'sender_id' => $message->sent_by,
            'phone' => $message->phone,
            'media' => $message->hasMedia() ? [
                'name' => $message->media_name,
                'mime' => $message->media_mime,
                'size' => $message->media_size,
                // The authenticated endpoint, never a storage path: a private
                // disk URL would be either public or unreadable.
                'url' => '/api/wa/messages/'.$message->id.'/media',
                'missing' => ! WaAttachment::exists($message->media_path),
            ] : null,
            'meta' => $message->media_meta,
            'reply_to' => self::replyContext($message),
            // Whether pressing Retry could possibly do something: an outbound row
            // that failed, whose bytes are still on this disk. Permission is the
            // thread's `can.send`, so the bubble never claims more than it knows.
            'can_retry' => $message->direction === WaMessage::DIRECTION_OUT
                && $message->status === WaMessage::STATUS_FAILED
                && (! $message->hasMedia() || WaAttachment::exists($message->media_path)),
            'at' => ($message->sent_at ?: $message->created_at)?->toIso8601String(),
        ];
    }

    /**
     * The line a reply quotes. Read from the loaded relation when the caller
     * eager-loaded it, and one query when it did not — a bubble sent from the
     * composer has no eager load and still has to show what it answers.
     *
     * @return array{id: int, body: string, direction: string, type: string}|null
     */
    private static function replyContext(WaMessage $message): ?array
    {
        if ($message->reply_to_id === null) {
            return null;
        }

        $quoted = $message->relationLoaded('replyTo')
            ? $message->replyTo
            : $message->replyTo()->first();

        if ($quoted === null) {
            return null;
        }

        return [
            'id' => $quoted->id,
            'body' => Str::limit((string) $quoted->body, 120),
            'direction' => $quoted->direction,
            'type' => $quoted->message_type ?: WaMessage::TYPE_TEXT,
        ];
    }
}
