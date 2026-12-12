<?php

namespace App\Jobs;

use App\Models\WaMessage;
use App\Services\NotificationDispatcher;
use App\Services\WaConversationService;
use App\Services\WhatsappGatewayService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Delivers one queued WhatsApp message through the gateway.
 *
 * Only the message id travels through the queue, and a row already marked
 * sent is skipped — a retry after a partial delivery must not put a second
 * bubble in front of the same person.
 */
class SendWhatsappMessage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    /** A 16MB upload is slower than a text send, but must stay under retry_after. */
    public int $timeout = 60;

    public array $backoff = [15, 60];

    public function __construct(public int $waMessageId)
    {
    }

    public function handle(WhatsappGatewayService $gateway): void
    {
        $message = WaMessage::find($this->waMessageId);

        if ($message === null) {
            return;
        }

        if ($message->status !== WaMessage::STATUS_QUEUED) {
            // sent/delivered/read: already out. failed: give up, do not
            // re-fire a message the user will have been told about.
            return;
        }

        // Row truth, not queue payload: a restart loses the worker's own counter,
        // and "was this attempt 1 or 4?" is the first thing a stuck send needs.
        $message->increment('attempts');

        $sessionKey = \App\Models\WaSession::resolveSessionKeyForUser($message->sent_by);

        $result = $message->hasMedia()
            ? $gateway->sendMedia(
                $message->phone,
                Storage::disk('local')->path((string) $message->media_path),
                (string) ($message->media_name ?: 'attachment'),
                (string) ($message->media_mime ?: 'application/octet-stream'),
                (string) $message->body,
                $sessionKey,
            )
            : $gateway->send($message->phone, $message->body, $sessionKey);

        $message->forceFill([
            'wa_message_id' => $result['wa_message_id'],
            'jid' => $result['jid'],
            'status' => WaMessage::STATUS_SENT,
            'sent_at' => now(),
            'error' => null,
        ])->save();

        // Delivered/read only ever come from a receipt, but the chat list is
        // showing this row, so its tick has to catch up with "the server took it".
        app(WaConversationService::class)->refreshSnapshot($message);
    }

    public function failed(?Throwable $exception): void
    {
        $message = WaMessage::find($this->waMessageId);

        if ($message === null || $message->status !== WaMessage::STATUS_QUEUED) {
            return;
        }

        $error = Str::limit($exception?->getMessage() ?: 'WhatsApp send failed.', 480);

        $message->forceFill([
            'status' => WaMessage::STATUS_FAILED,
            'error' => $error,
        ])->save();

        $message->logDeliveryFailure($error);

        // The person who pressed send is the only one who can act on this, and
        // a failed row buried at the bottom of a thread is found by accident.
        app(NotificationDispatcher::class)->waSendFailed($message);

        app(WaConversationService::class)->refreshSnapshot($message);
    }

    /**
     * Send immediately inside the current request so interactive CRM messages
     * never stall waiting for a background queue worker.
     */
    public static function dispatchNowSafely(int $waMessageId): ?WaMessage
    {
        try {
            static::dispatchSync($waMessageId);
        } catch (Throwable $exception) {
            (new static($waMessageId))->failed($exception);
        }

        return WaMessage::find($waMessageId);
    }
}
