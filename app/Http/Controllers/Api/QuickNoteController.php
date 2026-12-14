<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\QuickNote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class QuickNoteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $notes = QuickNote::query()
            ->with('lead:id,name,phone')
            ->where('user_id', $request->user()->id)
            ->orderByRaw('done_at IS NOT NULL')
            ->orderByRaw('remind_at IS NULL')
            ->orderBy('remind_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (QuickNote $n) => $this->serialize($n));

        return response()->json([
            'success' => true,
            'data' => [
                'notes' => $notes,
                'open_count' => $notes->whereNull('done_at')->count(),
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'lead_id' => ['nullable', 'integer', 'exists:leads,id'],
            'note' => ['required', 'string', 'max:2000'],
            'remind_at' => ['nullable', 'date'],
        ]);

        $lead = ! empty($validated['lead_id']) ? Lead::find($validated['lead_id']) : null;
        if ($lead !== null) {
            $this->authorize('view', $lead);
        }

        $note = QuickNote::create([
            'user_id' => $request->user()->id,
            'lead_id' => $lead?->id,
            'note' => trim($validated['note']),
            'remind_at' => $validated['remind_at'] ?? null,
        ]);

        if ($lead !== null) {
            LeadActivity::create([
                'lead_id' => $lead->id,
                'user_id' => $request->user()->id,
                'activity_type' => 'note',
                'description' => 'Quick note: '.Str::limit($note->note, 140),
                'old_value' => null,
                'new_value' => $note->remind_at ? $note->remind_at->format('d M, h:i a') : null,
            ]);
        }

        $note->load('lead:id,name,phone');

        return response()->json([
            'success' => true,
            'message' => 'Quick note saved.',
            'data' => $this->serialize($note),
        ], 201);
    }

    public function toggleDone(Request $request, QuickNote $quickNote): JsonResponse
    {
        abort_unless((int) $quickNote->user_id === (int) $request->user()->id, 403);

        $quickNote->forceFill([
            'done_at' => $quickNote->done_at ? null : now(),
        ])->save();

        $quickNote->load('lead:id,name,phone');

        return response()->json([
            'success' => true,
            'data' => $this->serialize($quickNote),
        ]);
    }

    public function snooze(Request $request, QuickNote $quickNote): JsonResponse
    {
        abort_unless((int) $quickNote->user_id === (int) $request->user()->id, 403);

        $base = $quickNote->remind_at && $quickNote->remind_at->isFuture()
            ? $quickNote->remind_at
            : now();

        $quickNote->forceFill([
            'remind_at' => $base->copy()->addHour(),
            'done_at' => null,
            'reminded_5m_at' => null,
            'reminded_due_at' => null,
        ])->save();

        $quickNote->load('lead:id,name,phone');

        return response()->json([
            'success' => true,
            'message' => 'Snoozed by 1 hour.',
            'data' => $this->serialize($quickNote),
        ]);
    }

    public function destroy(Request $request, QuickNote $quickNote): JsonResponse
    {
        abort_unless((int) $quickNote->user_id === (int) $request->user()->id, 403);

        $quickNote->delete();

        return response()->json(['success' => true, 'message' => 'Note deleted.']);
    }

    public function alerts(Request $request): JsonResponse
    {
        $now = now();
        $soon = $now->copy()->addMinutes(5);

        $dueNotes = QuickNote::query()
            ->with('lead:id,name,phone')
            ->where('user_id', $request->user()->id)
            ->whereNull('done_at')
            ->whereNotNull('remind_at')
            ->where('remind_at', '<=', $soon)
            ->orderBy('remind_at')
            ->get();

        $alerts = [];

        foreach ($dueNotes as $n) {
            if ($n->remind_at->lte($now) && $n->reminded_due_at === null) {
                $n->forceFill(['reminded_due_at' => $now, 'reminded_5m_at' => $n->reminded_5m_at ?? $now])->save();
                $alerts[] = ['kind' => 'due', 'note' => $this->serialize($n)];
            } elseif ($n->remind_at->gt($now) && $n->reminded_5m_at === null) {
                $n->forceFill(['reminded_5m_at' => $now])->save();
                $alerts[] = ['kind' => 'soon', 'note' => $this->serialize($n)];
            }
        }

        return response()->json(['success' => true, 'data' => $alerts]);
    }

    private function serialize(QuickNote $note): array
    {
        return [
            'id' => $note->id,
            'lead_id' => $note->lead_id,
            'lead' => $note->lead ? [
                'id' => $note->lead->id,
                'name' => $note->lead->name,
                'phone' => $note->lead->phone,
            ] : null,
            'note' => $note->note,
            'remind_at' => optional($note->remind_at)->toIso8601String(),
            'done_at' => optional($note->done_at)->toIso8601String(),
            'created_at' => optional($note->created_at)->toIso8601String(),
        ];
    }
}
