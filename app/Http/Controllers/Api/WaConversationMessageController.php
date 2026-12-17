<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Services\WhatsappOutboundService;
use App\Support\WaAttachment;
use App\Support\WaPresentation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The composer's three actions: write, attach, try again.
 *
 * All of them are queue-first. The response returns the row as stored, so the
 * bubble appears in the thread before WhatsApp has answered, and the receipts the
 * webhook pushes move its tick. Nothing here waits on the network, which is the
 * only way this screen can stay usable while the gateway is offline.
 */
class WaConversationMessageController extends Controller
{
    public function __construct(private readonly WhatsappOutboundService $outbound)
    {
    }

    public function store(Request $request, WaConversation $conversation): JsonResponse
    {
        $this->authorize('send', $conversation);

        $validated = $request->validate([
            'body' => ['required_without:template_id', 'nullable', 'string', 'max:'.config('whatsapp.max_body_length', 4096)],
            'template_id' => ['nullable', 'integer', 'exists:wa_templates,id'],
            'reply_to_id' => ['nullable', 'integer', 'exists:wa_messages,id'],
        ]);

        $body = trim((string) ($validated['body'] ?? ''));
        $template = ! empty($validated['template_id']) ? WaTemplate::query()->active()->find($validated['template_id']) : null;

        if ($template !== null) {
            $rendered = $this->outbound->renderTemplate($template, $conversation, $request->user()->id);

            if ($rendered['unresolved'] !== []) {
                return response()->json([
                    'success' => false,
                    'message' => 'This saved message still has blanks: '.implode(', ', $rendered['unresolved']).'.',
                    'unresolved' => $rendered['unresolved'],
                ], 422);
            }

            $body = $rendered['body'];
        }

        if ($body === '') {
            return response()->json(['success' => false, 'message' => 'Write something first.'], 422);
        }

        $message = $this->outbound->queueConversationMessage(
            $conversation,
            $body,
            $request->user()->id,
            $this->replyIdWithin($conversation, $validated['reply_to_id'] ?? null),
            'inbox',
        );

        if ($message === null) {
            return response()->json(['success' => false, 'message' => 'That number is not usable for WhatsApp.'], 422);
        }

        // The draft is what the composer was holding; it is now on its way out.
        if ($conversation->draft !== null) {
            $conversation->forceFill(['draft' => null])->save();
        }

        return response()->json([
            'success' => true,
            'message' => 'Queued.',
            'data' => $this->present($message),
        ], 201);
    }

    public function storeMedia(Request $request, WaConversation $conversation): JsonResponse
    {
        $this->authorize('send', $conversation);

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:'.WaAttachment::maxKb()],
            'caption' => ['nullable', 'string', 'max:1024'],
            'reply_to_id' => ['nullable', 'integer', 'exists:wa_messages,id'],
        ]);

        $file = $request->file('file');
        $name = WaAttachment::safeName($file->getClientOriginalName());

        // Extension, not sniffed mimetype: finfo reports a real .xlsx as plain zip,
        // so a mimetype allow-list would reject the files people need most.
        if (! WaAttachment::isAllowed($name)) {
            return response()->json([
                'success' => false,
                'message' => 'That file type is not allowed for WhatsApp. Supported: images, videos, audio, PDFs, documents, spreadsheets, and ZIP.',
            ], 422);
        }

        $message = $this->outbound->queueConversationMedia(
            $conversation,
            $file,
            trim((string) ($validated['caption'] ?? '')),
            $request->user()->id,
            $this->replyIdWithin($conversation, $validated['reply_to_id'] ?? null),
            'inbox',
        );

        return response()->json([
            'success' => true,
            'message' => 'Queued.',
            'data' => $this->present($message),
        ], 201);
    }

    /**
     * Try a message that never left, with the same text to the same number.
     *
     * A row that is not `failed` cannot be retried — the answer to that is not a
     * second send, it is the receipt that has not arrived yet.
     */
    public function retry(Request $request, WaMessage $message): JsonResponse
    {
        $conversation = $message->conversation_id !== null
            ? WaConversation::query()->find($message->conversation_id)
            : null;

        if ($conversation === null) {
            return response()->json(['success' => false, 'message' => 'That message has no thread to retry from.'], 422);
        }

        $this->authorize('send', $conversation);

        if ($message->direction !== WaMessage::DIRECTION_OUT || (int) $message->conversation_id !== (int) $conversation->id) {
            return response()->json(['success' => false, 'message' => 'That message is not a send in this conversation.'], 422);
        }

        $retried = $this->outbound->retry($message, $request->user()->id);

        if ($retried === null) {
            return response()->json([
                'success' => false,
                'message' => $message->hasMedia() && ! WaAttachment::exists($message->media_path)
                    ? 'The file for that message is no longer on this server. Attach it again.'
                    : 'Only a message that failed can be retried.',
            ], 422);
        }

        return response()->json(['success' => true, 'message' => 'Queued again.', 'data' => $this->present($retried)]);
    }

    /**
     * A quote has to be a line from this thread, or the reply context points at
     * somebody else's conversation.
     */
    private function replyIdWithin(WaConversation $conversation, mixed $replyToId): ?int
    {
        if ($replyToId === null || $replyToId === '') {
            return null;
        }

        return WaMessage::query()
            ->where('id', (int) $replyToId)
            ->where('conversation_id', $conversation->id)
            ->value('id');
    }

    /**
     * @return array<string, mixed>
     */
    private function present(?WaMessage $message): array
    {
        if ($message === null) {
            return ['message' => null];
        }

        $message->loadMissing(['replyTo:id,body,direction,message_type', 'sender:id,name']);

        return ['message' => WaPresentation::message($message)];
    }
}
