<?php

namespace App\Http\Controllers;

use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadNote;
use App\Services\GeminiAssistantService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class LeadNoteController extends Controller
{
    public function __construct(private readonly GeminiAssistantService $assistant)
    {
    }

    /**
     * Rewrite a draft note into clear professional English with Gemini.
     */
    public function rewrite(Request $request, Lead $lead)
    {
        $this->authorize('addNote', $lead);

        $request->validate([
            'note' => 'required|string|max:5000',
        ]);

        try {
            $rewritten = $this->assistant->note($request->input('note'));
        } catch (RuntimeException $e) {
            Log::warning('Lead note AI rewrite failed', [
                'lead_id' => $lead->id,
                'user_id' => Auth::id(),
                'reason' => $e->getMessage(),
            ]);

            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json(['note' => $rewritten]);
    }

    /**
     * Store a newly created note.
     */
    public function store(Request $request, Lead $lead)
    {
        $this->authorize('addNote', $lead);
        $user = Auth::user();

        $request->validate([
            'note' => 'required|string|max:5000',
            'is_internal' => 'nullable|boolean',
        ]);

        $isInternal = $request->boolean('is_internal', false);

        $note = LeadNote::create([
            'lead_id' => $lead->id,
            'user_id' => $user->id,
            'note' => $request->note,
            'is_internal' => $isInternal,
        ]);

        // Log activity
        LeadActivity::create([
            'lead_id' => $lead->id,
            'user_id' => $user->id,
            'activity_type' => 'note_added',
            'description' => $isInternal ? 'Internal note added' : 'Note added',
            'old_value' => null,
            'new_value' => substr($request->note, 0, 100),
        ]);

        // Auto-update lead status based on activities (only for public notes)
        if (!$isInternal) {
            $lead->refresh();
            $lead->autoUpdateStatus($user->id);
        }

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Note added successfully.',
                'note' => $note->load('user'),
            ]);
        }

        return redirect()->route('leads.show', $lead)
            ->with('success', 'Note added successfully.');
    }

    /**
     * Remove the specified note.
     */
    public function destroy(Request $request, Lead $lead, LeadNote $note)
    {
        $this->authorize('deleteNote', $lead);
        $user = Auth::user();

        // Verify note belongs to lead
        if ($note->lead_id !== $lead->id) {
            abort(404);
        }

        $note->delete();

        // Log activity
        LeadActivity::create([
            'lead_id' => $lead->id,
            'user_id' => $user->id,
            'activity_type' => 'note_deleted',
            'description' => 'Note deleted',
            'old_value' => null,
            'new_value' => null,
        ]);

        if ($request->ajax() || $request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => 'Note deleted successfully.',
            ]);
        }

        return redirect()->route('leads.show', $lead)
            ->with('success', 'Note deleted successfully.');
    }
}
