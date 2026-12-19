<?php

namespace App\Events;

use App\Models\TeamMessage;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TeamMessageSent implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public function __construct(public TeamMessage $message)
    {
        $this->message->loadMissing([
            'sender:id,name,email,avatar,designation',
            'task:id,title,status,priority,due_date',
        ]);
    }

    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('team-chat.user.' . $this->message->receiver_id),
            new PrivateChannel('team-chat.user.' . $this->message->sender_id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'team.message.sent';
    }

    public function broadcastWith(): array
    {
        $m = $this->message;

        return [
            'id' => $m->id,
            'conversation_id' => $m->conversation_id,
            'sender_id' => $m->sender_id,
            'receiver_id' => $m->receiver_id,
            'task_id' => $m->task_id,
            'message_type' => $m->message_type,
            'body' => $m->body,
            'metadata' => $m->metadata,
            'read_at' => $m->read_at?->toIso8601String(),
            'created_at' => $m->created_at?->toIso8601String(),
            'sender' => $m->sender ? [
                'id' => $m->sender->id,
                'name' => $m->sender->name,
                'avatar_url' => $m->sender->avatar_url ?? null,
                'designation' => $m->sender->designation ?? null,
            ] : null,
            'task' => $m->task ? [
                'id' => $m->task->id,
                'title' => $m->task->title,
                'status' => $m->task->status,
                'priority' => $m->task->priority,
                'due_date' => $m->task->due_date?->toDateString(),
            ] : null,
        ];
    }
}
