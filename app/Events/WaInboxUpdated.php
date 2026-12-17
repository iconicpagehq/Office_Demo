<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class WaInboxUpdated implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(
        public readonly string $kind = 'message',
        public readonly ?int $conversationId = null,
        public readonly ?int $messageId = null,
        public readonly ?string $phone = null,
    ) {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel('wa.inbox')];
    }

    public function broadcastAs(): string
    {
        return 'wa.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'kind' => $this->kind,
            'conversation_id' => $this->conversationId,
            'message_id' => $this->messageId,
            'phone' => $this->phone,
        ];
    }
}
