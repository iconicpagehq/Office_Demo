<?php

namespace App\Services;

use App\Events\WaInboxUpdated;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\MarketingSuppression;
use App\Models\WaConnectionLog;
use App\Models\WaMessage;
use App\Models\WaSession;
use App\Support\WaOptOut;
use App\Support\WaPhone;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Turns wa-gateway webhook events into CRM state.
 *
 * The payload shape here is the gateway's own slimmed JSON (see
 * wa-gateway/src/session.js slimUpsert) — raw protobufs never cross the wire.
 * Every method is safe to re-run with the same event: upserts key on
 * wa_message_id, receipts only ever promote, and a repeated connection.update is
 * an idempotent write to one row.
 */
class WaEventProcessor
{
    /** Payload keys WhatsApp uses for a message whose text is only a caption. */
    private const MEDIA_TYPES = ['imageMessage', 'videoMessage', 'audioMessage', 'documentMessage', 'stickerMessage'];

    /** Inbound kinds worth showing a salesperson, even with no caption. */
    private const VISIBLE_MEDIA_TYPES = [
        'imageMessage', 'videoMessage', 'audioMessage', 'documentMessage',
        'locationMessage', 'liveLocationMessage', 'contactMessage', 'contactsArrayMessage',
    ];

    public function __construct(
        private readonly AutomationService $automations,
        private readonly WaConversationService $threads,
        private readonly NotificationDispatcher $notifications,
    ) {
    }

    public function handle(string $event, array $data): void
    {
        match ($event) {
            'connection.update' => $this->connectionUpdate($data),
            'messages.upsert' => $this->messagesUpsert($data),
            'messages.update' => $this->receipts($data),
            default => null,
        };
    }

    private function connectionUpdate(array $data): void
    {
        $sessionKey = (string) ($data['session_key'] ?? 'default');
        $session = WaSession::forKey($sessionKey);
        $wasConnected = $session->isConnected();

        $map = [
            'open' => WaSession::STATE_CONNECTED,
            'qr' => WaSession::STATE_PAIRING,
            'connecting' => WaSession::STATE_CONNECTING,
            'close' => WaSession::STATE_DISCONNECTED,
            'logged_out' => WaSession::STATE_LOGGED_OUT,
            // The gateway distinguishes "the socket dropped and I am retrying"
            // from "I gave up", which the CRM has to show differently.
            'reconnecting' => WaSession::STATE_RECONNECTING,
            'error' => WaSession::STATE_ERROR,
        ];

        $connection = (string) ($data['connection'] ?? '');

        if (isset($map[$connection])) {
            $session->state = $map[$connection];
        }

        $extra = [];

        if ($session->state === WaSession::STATE_CONNECTED) {
            $digits = WaPhone::normalize((string) ($data['phone'] ?? ''));

            if ($digits !== null) {
                $extra['phone'] = $digits;
            }

            $profileName = trim((string) ($data['profile_name'] ?? $data['push_name'] ?? ''));

            if ($profileName !== '') {
                $extra['profile_name'] = Str::limit($profileName, 120, '');
            }

            $extra['error'] = null;
        }

        if ($session->state === WaSession::STATE_LOGGED_OUT) {
            $extra['phone'] = null;
            $extra['profile_name'] = null;
        }

        $error = trim((string) ($data['error'] ?? ''));

        if ($error !== '') {
            $extra['error'] = $error;
        }

        $session->noteState($session->state, $extra);

        if ($wasConnected !== $session->isConnected() || $error !== '') {
            WaConnectionLog::record($session->state, $error !== '' && ! $session->isConnected()
                ? WaConnectionLog::SOURCE_ERROR
                : WaConnectionLog::SOURCE_WEBHOOK, $error !== '' ? $error : null, [
                    'phone' => $session->phone,
                    'reconnect_attempt' => isset($data['reconnect_attempt']) ? (int) $data['reconnect_attempt'] : null,
                ]);
        }

        // Losing the number is the one event nobody sees until a customer has
        // been waiting for a reply all morning, so it is announced rather than
        // left as a grey badge on a page nobody had open.
        if ($wasConnected && ! $session->isConnected()) {
            $this->notifications->waDisconnected($session);
        }
    }

    private function messagesUpsert(array $data): void
    {
        $sessionKey = (string) ($data['session_key'] ?? 'default');
        if ($sessionKey === '') {
            $sessionKey = 'default';
        }

        foreach ((array) ($data['messages'] ?? []) as $item) {
            $this->storeUpsertedMessage((array) $item, $sessionKey);
        }
    }

    private function storeUpsertedMessage(array $item, string $sessionKey = 'default'): void
    {
        $id = (string) ($item['id'] ?? '');
        $jid = (string) ($item['remote_jid'] ?? '');

        if ($id === '' || $jid === '' || str_contains($jid, '@g.us')) {
            return; // no handle, or a group chat: the hub is 1:1 only
        }

        // Only a phone-number JID can be matched to a lead. Baileys 7 can hand
        // over a privacy id (`…@lid`) when it has no number for the chat; its
        // digits are not a phone number, so the message is skipped, but loudly:
        // a customer's message vanishing without a trace is the worst outcome.
        if (! str_ends_with($jid, '@s.whatsapp.net')) {
            if (! str_ends_with($jid, '@broadcast') && ! str_ends_with($jid, '@newsletter')) {
                Log::warning('WhatsApp message skipped: chat has no phone number', [
                    'jid' => $jid,
                    'wa_message_id' => $id,
                    'from_me' => (bool) ($item['from_me'] ?? false),
                    'push_name' => $item['push_name'] ?? null,
                ]);
            }

            return;
        }

        $digits = WaPhone::fromJid($jid);

        if ($digits === null) {
            return;
        }

        $text = ($item['text'] ?? null) !== null ? (string) $item['text'] : null;
        $type = (string) ($item['type'] ?? 'conversation');
        $pushName = trim((string) ($item['push_name'] ?? '')) ?: null;

        // WhatsApp re-delivers the same upsert after a reconnect and the gateway
        // replays its queue, so this id arrives more than once. Creating a second
        // row would double every count on the dashboard and show the customer's
        // sentence twice in the thread.
        if (WaMessage::query()->where('wa_message_id', $id)->exists()) {
            return;
        }

        if ($item['from_me']) {
            $this->recordOwnMessage($id, $digits, $jid, $text, $type, $item, $pushName, $sessionKey);

            return;
        }

        // An incoming sticker or a reaction is not a conversation turn. A photo,
        // a voice note or a location absolutely is — that is the message.
        if ($text === null && ! in_array($type, self::VISIBLE_MEDIA_TYPES, true)) {
            return;
        }

        $lead = $this->threads->matchLead($digits);
        $customer = $lead === null ? $this->threads->matchCustomer($digits) : null;
        if ($lead === null && $customer === null) {
            return;
        }
        $waSession = WaSession::forKey($sessionKey);

        $mediaMime = $this->nullableString($item['media_mime'] ?? null, 120);
        $mediaName = $this->mediaName($item, $type);
        $mediaPath = $this->storeInboundMedia($item, $type, $mediaMime, $mediaName);
        if ($mediaPath !== null && $mediaName === null) {
            $mediaName = basename($mediaPath);
        }

        $message = WaMessage::query()->create([
            'session_key' => $sessionKey,
            'owner_user_id' => $waSession->user_id,
            'lead_id' => $lead?->id,
            'direction' => WaMessage::DIRECTION_IN,
            'message_type' => WaMessage::typeFromPayloadKey($type),
            'phone' => $digits,
            'jid' => $jid,
            'sender_name' => $pushName,
            'body' => Str::limit((string) $text, 4000),
            'media_path' => $mediaPath,
            'media_name' => $mediaName,
            'media_mime' => $mediaMime,
            'media_meta' => $this->mediaMeta($item, $type),
            'reply_to_id' => $this->replyToId($item),
            'wa_message_id' => $id,
            'status' => WaMessage::STATUS_RECEIVED,
        ]);

        $conversation = $this->threads->register($message, $pushName);

        if ($customer !== null) {
            $conversation->contact?->forceFill(['customer_id' => $customer->id])->save();
        }

        $this->honourOptOut($message, $digits, $lead);

        // After the opt-out, so a contact who said STOP is not pinged as a lead.
        $this->notifications->waMessageReceived($conversation, $message, $lead === null);
        $this->broadcastWaUpdate('message', $conversation->id, $message->id, $digits);
    }

    private function storeInboundMedia(array $item, string $type, ?string $mime, ?string $name): ?string
    {
        if (! in_array($type, self::MEDIA_TYPES, true)) {
            return null;
        }

        $rawB64 = $item['media_base64'] ?? null;
        if (! is_string($rawB64) || $rawB64 === '') {
            return null;
        }

        $bytes = base64_decode($rawB64, true);
        if ($bytes === false || $bytes === '') {
            return null;
        }

        $maxBytes = max(1024, (int) config('whatsapp.media_max_kb', 16384) * 1024);
        if (strlen($bytes) > $maxBytes) {
            return null;
        }

        $ext = $name ? strtolower(pathinfo($name, PATHINFO_EXTENSION)) : '';
        if ($ext === '') {
            $ext = match (strtolower((string) $mime)) {
                'image/jpeg', 'image/jpg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
                'image/gif' => 'gif',
                'application/pdf' => 'pdf',
                'video/mp4' => 'mp4',
                'audio/ogg', 'audio/ogg; codecs=opus' => 'ogg',
                'audio/mpeg' => 'mp3',
                default => match ($type) {
                    'imageMessage' => 'jpg',
                    'videoMessage' => 'mp4',
                    'audioMessage' => 'ogg',
                    'stickerMessage' => 'webp',
                    default => 'bin',
                },
            };
        }

        $path = 'wa-media/inbound/' . now()->format('Y/m') . '/' . Str::uuid() . '.' . $ext;
        Storage::disk('local')->put($path, $bytes);

        return $path;
    }

    /**
     * The filename WhatsApp reported, when the payload carried one. Documents do;
     * a photo usually does not, and then the bubble needs no name at all.
     */
    private function mediaName(array $item, string $type): ?string
    {
        if (! in_array($type, self::MEDIA_TYPES, true)) {
            return null;
        }

        return $this->nullableString($item['file_name'] ?? null, 180);
    }

    /**
     * What the bubble has to render besides text: where, who, how long, how many
     * pages. Absent keys stay absent rather than being guessed at, so the UI can
     * tell "no duration reported" from "zero seconds".
     */
    private function mediaMeta(array $item, string $type): ?array
    {
        $meta = [];

        foreach (['latitude' => 'float', 'longitude' => 'float', 'location_name' => 'string',
                  'location_address' => 'string', 'contact_number' => 'string', 'contact_name' => 'string',
                  'duration_seconds' => 'int', 'page_count' => 'int'] as $key => $kind) {
            if (! array_key_exists($key, $item) || $item[$key] === null) {
                continue;
            }

            $meta[$key] = match ($kind) {
                'float' => (float) $item[$key],
                'int' => (int) $item[$key],
                default => Str::limit((string) $item[$key], 180, ''),
            };
        }

        return $meta === [] ? null : $meta;
    }

    /**
     * The quoted message, if the payload references one and we hold it.
     *
     * Resolved by wa_message_id rather than by inserting the quoted row: the
     * message being replied to is nearly always already in the log, and a thread
     * with two copies of one message would double its counts.
     */
    private function replyToId(array $item): ?int
    {
        $quoted = (string) ($item['quoted_id'] ?? '');

        if ($quoted === '') {
            return null;
        }

        return WaMessage::query()->where('wa_message_id', $quoted)->value('id');
    }

    private function nullableString(mixed $value, int $limit): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : Str::limit($value, $limit, '');
    }

    /**
     * A contact who types STOP has answered a question no campaign gets to ask
     * again. The webhook replays this event, so the write has to be idempotent:
     * suppression keys on the normalised number and the lead-side notes only land
     * the first time the row is created.
     */
    private function honourOptOut(WaMessage $message, string $digits, ?Lead $lead): void
    {
        if (! WaOptOut::matches($message->body)) {
            return;
        }

        $note = 'Opted out on WhatsApp: "'.WaOptOut::quoted($message->body).'"';

        $message->conversation?->contact?->noteOptOut($note);

        $row = MarketingSuppression::suppressPhone(
            $digits,
            MarketingSuppression::REASON_UNSUBSCRIBED,
            $lead?->id,
            null,
            $note,
        );

        if ($row === null || $lead === null) {
            return;
        }

        // Outside the "new row" branch, because a replay of this webhook must also
        // catch an enrollment created while the suppression write was in flight.
        // Stopping a row that is already stopped costs nothing.
        $stopped = $this->automations->stopRunsAwaiting($lead, MarketingSuppression::CHANNEL_WHATSAPP, $note);

        if (! $row->wasRecentlyCreated) {
            return;
        }

        // user_id is NOT NULL and an inbound reply has no acting user, so the
        // person who would have mailed them is the closest honest attribution.
        $viewerId = $lead->assigned_to ?? $lead->created_by;

        if ($viewerId !== null) {
            LeadActivity::query()->create([
                'lead_id' => $lead->id,
                'user_id' => $viewerId,
                'activity_type' => 'unsubscribed',
                'description' => $note.($stopped === []
                    ? ''
                    : ' — stopped '.count($stopped).' automated sequence(s).'),
                'new_value' => $digits,
            ]);
        }
    }

    /**
     * Messages this account sent, echoed back by WhatsApp (including from the
     * phone app itself). The lead-screen path already has a queued row waiting
     * for its id; anything else starts a fresh out row here.
     */
    private function recordOwnMessage(string $id, string $digits, string $jid, ?string $text, string $type, array $item, ?string $pushName, string $sessionKey = 'default'): void
    {
        $existing = WaMessage::query()->where('wa_message_id', $id)->first();

        if ($existing !== null) {
            return;
        }

        $body = $text !== null ? $text : $this->outboundEchoBody($item, $type);

        // The race the job loses against its own echo: a queued row that WhatsApp
        // has now acknowledged. Claim it rather than double-logging the message.
        $claimed = WaMessage::query()
            ->where('direction', WaMessage::DIRECTION_OUT)
            ->where('status', WaMessage::STATUS_QUEUED)
            ->whereNull('wa_message_id')
            ->where('phone', $digits)
            ->where('body', $body)
            ->latest('id')
            ->first();

        if ($claimed === null && $text === null && in_array($type, self::MEDIA_TYPES, true)) {
            // A file with no caption echoes back with null text, so the body
            // match cannot see it. Only this app uploads files, so a queued row
            // with a stored media path for the same number is unambiguous.
            $claimed = WaMessage::query()
                ->where('direction', WaMessage::DIRECTION_OUT)
                ->where('status', WaMessage::STATUS_QUEUED)
                ->whereNull('wa_message_id')
                ->where('phone', $digits)
                ->whereNotNull('media_path')
                ->latest('id')
                ->first();
        }

        if ($claimed !== null) {
            $claimed->forceFill([
                'wa_message_id' => $id,
                'jid' => $jid,
                'status' => WaMessage::STATUS_SENT,
                'sent_at' => now(),
            ])->save();

            $conversation = $this->threads->register($claimed, $pushName);
            $this->broadcastWaUpdate('message', $conversation->id, $claimed->id, $digits);

            return;
        }

        $lead = $this->threads->matchLead($digits);
        $customer = $lead === null ? $this->threads->matchCustomer($digits) : null;
        if ($lead === null && $customer === null) {
            return;
        }

        $waSession = WaSession::forKey($sessionKey);

        $message = WaMessage::query()->create([
            'session_key' => $sessionKey,
            'owner_user_id' => $waSession->user_id,
            'lead_id' => $lead?->id,
            'direction' => WaMessage::DIRECTION_OUT,
            'message_type' => WaMessage::typeFromPayloadKey($type),
            'phone' => $digits,
            'jid' => $jid,
            'sender_name' => $pushName,
            'body' => Str::limit($body, 4000),
            'media_name' => $this->mediaName($item, $type),
            'media_mime' => $this->nullableString($item['media_mime'] ?? null, 120),
            'media_meta' => $this->mediaMeta($item, $type),
            'reply_to_id' => $this->replyToId($item),
            'wa_message_id' => $id,
            'status' => WaMessage::STATUS_SENT,
            'sent_at' => $this->timestampFrom($item),
        ]);

        $conversation = $this->threads->register($message, $pushName);

        if ($customer !== null) {
            $conversation->contact?->forceFill(['customer_id' => $customer->id])->save();
        }

        $this->broadcastWaUpdate('message', $conversation->id, $message->id, $digits);
    }

    /**
     * What a captionless outbound file says in the thread.
     *
     * An echo of our own PDF arrives with no text at all, and storing an empty
     * body would make the chat list line blank; the filename is what the
     * salesperson recognises.
     */
    private function outboundEchoBody(array $item, string $type): string
    {
        $name = $this->mediaName($item, $type);

        return $name ?? '['.WaMessage::typeFromPayloadKey($type).']';
    }

    private function receipts(array $data): void
    {
        $rank = [
            'SERVER_ACK' => WaMessage::STATUS_SENT,
            'OK' => WaMessage::STATUS_SENT,
            'DELIVERY_ACK' => WaMessage::STATUS_DELIVERED,
            'READ' => WaMessage::STATUS_READ,
            'PEER_READ' => WaMessage::STATUS_READ,
        ];

        foreach ((array) ($data['updates'] ?? []) as $update) {
            $update = (array) $update;
            $id = (string) ($update['id'] ?? '');
            $status = strtoupper((string) ($update['status'] ?? ''));

            if ($id === '') {
                continue;
            }

            $message = WaMessage::query()->where('wa_message_id', $id)->first();

            if ($message === null) {
                continue;
            }

            if ($status === 'FAILED') {
                // Only a row that never made it out can fail; a delivered
                // message going FAILED later is a report, not a rewrite.
                if (in_array($message->status, [WaMessage::STATUS_QUEUED, WaMessage::STATUS_SENT], true)) {
                    $message->forceFill([
                        'status' => WaMessage::STATUS_FAILED,
                        'error' => 'Rejected by WhatsApp.',
                    ])->save();

                    $message->logDeliveryFailure('Rejected by WhatsApp.');
                    $this->notifications->waSendFailed($message);
                    $this->broadcastWaUpdate('receipt', null, $message->id, $message->phone);
                }

                continue;
            }

            if (isset($rank[$status]) && $message->promoteStatus($rank[$status])) {
                // The chat list shows a tick for the last line only, so the
                // snapshot has to move with the receipt.
                $this->threads->refreshSnapshot($message);
                $this->broadcastWaUpdate('receipt', null, $message->id, $message->phone);
            }
        }
    }

    private function broadcastWaUpdate(string $kind, ?int $conversationId, ?int $messageId, ?string $phone): void
    {
        try {
            event(new WaInboxUpdated($kind, $conversationId, $messageId, $phone));
        } catch (\Throwable) {
        }
    }

    private function timestampFrom(array $item): \Illuminate\Support\Carbon
    {
        $ms = (int) ($item['timestamp'] ?? 0);

        return $ms > 0
            ? \Illuminate\Support\Carbon::createFromTimestampMs($ms)
            : now();
    }
}
