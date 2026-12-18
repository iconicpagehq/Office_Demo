<?php

namespace App\Http\Controllers\Admin;

use App\Gamification\Points\Models\XpLevel;
use App\Gamification\Points\Models\XpRule;
use App\Gamification\Points\Models\XpTransaction;
use App\Gamification\Points\Services\XpLedgerService;
use App\Http\Controllers\Admin\Concerns\AuthorizesByPermission;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Rbac\AuditLogger;
use Illuminate\Http\Request;

class XpController extends Controller
{
    use AuthorizesByPermission;

    public function index(Request $request)
    {
        $this->authorizePermission('xp_rules.view');

        $rules = XpRule::orderBy('sort_order')->get();
        $levels = XpLevel::orderBy('min_points')->get();

        $transactions = XpTransaction::with(['user:id,name,email,department', 'rule:id,name', 'awarder:id,name'])
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', $request->integer('user_id')))
            ->latest('id')
            ->paginate(25);

        $users = User::active()
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'department', 'designation']);

        return response()->json([
            'success' => true,
            'data' => [
                'rules' => $rules,
                'levels' => $levels,
                'transactions' => [
                    'items' => $transactions->getCollection()->map(fn (XpTransaction $t) => [
                        'id' => $t->id,
                        'user' => $t->user ? ['id' => $t->user->id, 'name' => $t->user->name, 'department' => $t->user->department] : null,
                        'points' => $t->points,
                        'reason' => $t->reason ?: ($t->rule?->name ?? 'XP Event'),
                        'source_type' => $t->source_type,
                        'awarder' => $t->awarder?->name,
                        'reverses_transaction_id' => $t->reverses_transaction_id,
                        'created_at' => $t->created_at?->toIso8601String(),
                    ])->values(),
                    'pagination' => [
                        'current_page' => $transactions->currentPage(),
                        'last_page' => $transactions->lastPage(),
                        'total' => $transactions->total(),
                    ],
                ],
                'users' => $users,
                'abilities' => [
                    'edit' => $request->user()->can('xp_rules.edit'),
                    'adjust' => $request->user()->can('xp_adjust'),
                ],
            ],
        ]);
    }

    public function updateRule(Request $request, XpRule $xpRule)
    {
        $this->authorizePermission('xp_rules.edit');

        $validated = $request->validate([
            'points' => ['required', 'integer', 'min:0', 'max:10000'],
            'daily_cap' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['required', 'boolean'],
        ]);

        $before = $xpRule->only(['points', 'daily_cap', 'is_active']);
        $xpRule->update($validated + ['rules_version' => $xpRule->rules_version + 1]);

        AuditLogger::record('xp_rule_updated', 'gamification.xp', $xpRule->id, $before, $xpRule->only(['points', 'daily_cap', 'is_active']));

        return response()->json([
            'success' => true,
            'message' => "XP rule '{$xpRule->name}' updated.",
            'data' => ['rule' => $xpRule->fresh()],
        ]);
    }

    public function updateLevel(Request $request, XpLevel $xpLevel)
    {
        $this->authorizePermission('xp_rules.edit');

        $validated = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            'min_points' => ['required', 'integer', 'min:0', 'max:1000000'],
            'badge_color' => ['nullable', 'string', 'max:20'],
            'is_active' => ['required', 'boolean'],
        ]);

        $before = $xpLevel->only(['label', 'min_points', 'badge_color', 'is_active']);
        $xpLevel->update($validated);

        AuditLogger::record('xp_level_updated', 'gamification.xp', $xpLevel->id, $before, $xpLevel->only(['label', 'min_points', 'badge_color', 'is_active']));

        return response()->json([
            'success' => true,
            'message' => "XP level '{$xpLevel->label}' updated.",
            'data' => ['level' => $xpLevel->fresh()],
        ]);
    }

    public function adjust(Request $request, XpLedgerService $ledger)
    {
        $this->authorizePermission('xp_adjust');

        $validated = $request->validate([
            'user_id' => ['required', 'integer', 'exists:users,id'],
            'points' => ['required', 'integer', 'not_in:0', 'min:-50000', 'max:50000'],
            'reason' => ['required', 'string', 'min:3', 'max:255'],
            'reverses_transaction_id' => ['nullable', 'integer', 'exists:xp_transactions,id'],
        ]);

        $target = User::findOrFail($validated['user_id']);
        $tx = $ledger->adjust(
            $target,
            (int) $validated['points'],
            $validated['reason'],
            $request->user(),
            $validated['reverses_transaction_id'] ?? null
        );

        return response()->json([
            'success' => true,
            'message' => "XP adjusted for {$target->name} ({$tx->points} XP).",
            'data' => ['transaction' => $tx],
        ], 201);
    }
}
