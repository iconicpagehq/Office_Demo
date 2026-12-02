<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WaMessage;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * The bytes behind a stored WhatsApp attachment.
 *
 * A message anchors to a lead (uploaded from the lead screen), to an invoice
 * (the generated PDF) or to the inbox thread it arrived in, so access is decided
 * by that anchor's policy — these files are never public URLs. A message with no
 * anchor at all stays unreadable rather than falling open.
 */
class WaMessageMediaController extends Controller
{
    public function show(Request $request, WaMessage $message)
    {
        if (! $message->hasMedia()) {
            abort(404);
        }

        if ($message->lead_id !== null) {
            $this->authorize('view', $message->lead);
        } elseif ($message->invoice_id !== null) {
            $this->authorize('view', $message->invoice);
        } elseif ($message->conversation_id !== null) {
            // The case an inbound photo used to have no answer for: a number that
            // matches no lead still has a thread, and whoever may read that thread
            // may open the file inside it.
            $this->authorize('view', $message->conversation);
        } else {
            // A message with no anchor has nobody who is allowed to read it.
            abort(404);
        }

        $disk = Storage::disk('local');

        if (! $disk->exists((string) $message->media_path)) {
            abort(404, 'That file is no longer on this server.');
        }

        // Only images preview inline. Everything else leaves as an attachment so
        // a stored file can never render inside this app's own origin.
        if ($request->boolean('download') || ! $message->isImage()) {
            return $disk->download((string) $message->media_path, (string) $message->media_name);
        }

        return $disk->response((string) $message->media_path, (string) $message->media_name);
    }
}
