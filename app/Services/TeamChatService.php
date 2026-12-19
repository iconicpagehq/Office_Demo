<?php

namespace App\Services;

use App\Events\TeamMessageSent;
use App\Models\Task;
use App\Models\TeamConversation;
use App\Models\TeamMessage;
use App\Models\User;

class TeamChatService
{
    public function findOrCreateConversation(int $userA, int $userB): TeamConversation
    {
        $one = min($userA, $userB);
        $two = max($userA, $userB);

        return TeamConversation::firstOrCreate([
            'user_one_id' => $one,
            'user_two_id' => $two,
        ]);
    }

    public function sendMessage(
        User $sender,
        User $receiver,
        string $body,
        ?Task $task = null,
        string $type = 'text',
        array $metadata = []
    ): TeamMessage {
        $conversation = $this->findOrCreateConversation($sender->id, $receiver->id);
        $now = now();

        $message = TeamMessage::create([
            'conversation_id' => $conversation->id,
            'sender_id' => $sender->id,
            'receiver_id' => $receiver->id,
            'task_id' => $task?->id,
            'message_type' => $type,
            'body' => $body,
            'metadata' => $metadata !== [] ? $metadata : null,
        ]);

        $conversation->forceFill(['last_message_at' => $now])->save();

        try {
            broadcast(new TeamMessageSent($message));
        } catch (\Throwable) {
            // Non-blocking if WebSocket/Reverb server is offline.
        }

        return $message;
    }

    public function sendTaskAssignedMessage(Task $task, User $assigner, User $assignee, ?string $notes = null): ?TeamMessage
    {
        if ($assigner->id === $assignee->id) {
            return null;
        }

        $task->loadMissing('project:id,title');

        $body = "Assigned you a task: {$task->title}";
        if ($notes !== null && trim($notes) !== '') {
            $body .= "\n" . trim($notes);
        }

        return $this->sendMessage($assigner, $assignee, $body, $task, 'task_assigned', [
            'task_id' => $task->id,
            'task_title' => $task->title,
            'priority' => $task->priority,
            'status' => $task->status,
            'due_date' => $task->due_date?->toDateString(),
            'project_title' => $task->project?->title,
            'assigned_by_name' => $assigner->name,
        ]);
    }
}
