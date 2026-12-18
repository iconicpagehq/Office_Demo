<?php

namespace App\Http\Controllers;

use App\Gamification\Frames\Models\FrameEquipmentHistory;
use App\Gamification\Points\Models\XpRule;
use App\Gamification\Points\Models\XpTransaction;
use App\Gamification\Points\Services\XpLedgerService;
use Illuminate\Http\Request;

class ProfileXpController extends Controller
{
    public function index(Request $request, XpLedgerService $ledger)
    {
        $user = $request->user();
        $summary = $ledger->summary($user);

        $history = XpTransaction::where('user_id', $user->id)
            ->with(['rule:id,slug,name,event_type', 'awarder:id,name'])
            ->latest('id')
            ->paginate(15);

        $rules = XpRule::where('is_active', true)
            ->orderBy('sort_order')
            ->get(['id', 'slug', 'name', 'description', 'event_type', 'points', 'daily_cap']);

        $equipmentHistory = FrameEquipmentHistory::where('user_id', $user->id)
            ->with('frame:id,name,rarity,asset_path')
            ->latest('id')
            ->limit(20)
            ->get()
            ->map(fn ($h) => [
                'id' => $h->id,
                'action' => $h->action,
                'source' => $h->source,
                'frame' => $h->frame ? [
                    'id' => $h->frame->id,
                    'name' => $h->frame->name,
                    'rarity' => $h->frame->rarity,
                ] : null,
                'created_at' => $h->created_at?->toIso8601String(),
            ]);

        return response()->json([
            'success' => true,
            'data' => [
                'summary' => $summary,
                'history' => [
                    'items' => $history->getCollection()->map(fn (XpTransaction $t) => [
                        'id' => $t->id,
                        'points' => $t->points,
                        'source_type' => $t->source_type,
                        'source_id' => $t->source_id,
                        'reason' => $t->reason ?: ($t->rule?->name ?? 'XP Event'),
                        'awarder' => $t->awarder?->name,
                        'period_key' => $t->period_key,
                        'created_at' => $t->created_at?->toIso8601String(),
                    ])->values(),
                    'pagination' => [
                        'current_page' => $history->currentPage(),
                        'last_page' => $history->lastPage(),
                        'total' => $history->total(),
                    ],
                ],
                'rules' => $rules,
                'options' => [
                    'profile_show_xp' => (bool) ($user->profile_show_xp ?? true),
                    'xp_notifications_enabled' => (bool) ($user->xp_notifications_enabled ?? true),
                    'reduce_motion' => (bool) ($user->reduce_motion ?? false),
                    'frame_auto_upgrade' => (bool) ($user->frame_auto_upgrade ?? false),
                ],
                'equipment_history' => $equipmentHistory,
            ],
        ]);
    }

    public function updateOptions(Request $request)
    {
        $validated = $request->validate([
            'profile_show_xp' => ['sometimes', 'boolean'],
            'xp_notifications_enabled' => ['sometimes', 'boolean'],
            'reduce_motion' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();
        $user->forceFill($validated)->save();

        return response()->json([
            'success' => true,
            'message' => 'Profile XP & display options updated.',
            'data' => [
                'options' => [
                    'profile_show_xp' => (bool) $user->profile_show_xp,
                    'xp_notifications_enabled' => (bool) $user->xp_notifications_enabled,
                    'reduce_motion' => (bool) $user->reduce_motion,
                    'frame_auto_upgrade' => (bool) $user->frame_auto_upgrade,
                ],
            ],
        ]);
    }
}
