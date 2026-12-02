<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WaConversation;
use App\Models\WaInternalNote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Internal notes on a thread.
 *
 * A separate table from wa_messages on purpose: `wa_messages` is the record of
 * what actually crossed to the customer, and it is what the lead timeline and an
 * export read. A colleague's comment belongs where it can never be mistaken for a
 * message — which is also why nothing in this file is ever sent anywhere.
 */
class WaNoteController extends Controller
{
    public function store(Request $request, WaConversation $conversation): JsonResponse
    {
        $this->authorize('update', $conversation);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $body = trim($validated['body']);

        if ($body === '') {
            return response()->json(['success' => false, 'message' => 'Write the note first.'], 422);
        }

        $note = WaInternalNote::query()->create([
            'conversation_id' => $conversation->id,
            'lead_id' => $conversation->lead_id,
            'user_id' => $request->user()->id,
            'body' => Str::limit($body, 2000),
        ]);

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $note->id,
                'body' => $note->body,
                'author' => $request->user()->name,
                'author_id' => $note->user_id,
                'created_at' => optional($note->created_at)->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * Only its author may delete it, unless you hold `whatsapp.manage`: a note is
     * somebody's read of the customer, and erasing a colleague's is a rewrite of
     * history rather than housekeeping.
     */
    public function destroy(Request $request, WaInternalNote $note): JsonResponse
    {
        $user = $request->user();

        if ((int) $note->user_id !== (int) $user->id && ! $user->can('whatsapp.manage')) {
            return response()->json(['success' => false, 'message' => 'Only the person who wrote a note can delete it.'], 403);
        }

        $note->delete();

        return response()->json(['success' => true]);
    }
}
