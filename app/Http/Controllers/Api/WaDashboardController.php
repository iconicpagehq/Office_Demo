<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WaConversation;
use App\Models\WaSession;
use App\Services\WaHubMetrics;
use App\Services\WhatsappGatewayException;
use App\Services\WhatsappGatewayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The one call behind /whatsapp's dashboard.
 *
 * Aggregated on purpose: a screen that fires eleven requests renders eleven
 * numbers measured at eleven different moments, and then disagrees with itself
 * while it loads. Everything here is counted inside a single request, against the
 * same visibility rule, for the same window.
 *
 * Every block carries the condition it was measured under (`basis`). A figure that
 * cannot say where it came from is decoration, and the whole point of this page is
 * that it is not decoration.
 */
class WaDashboardController extends Controller
{
    public function __construct(
        private readonly WaHubMetrics $metrics,
        private readonly WhatsappGatewayService $gateway,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', WaConversation::class);

        $validated = $request->validate([
            'range' => ['nullable', 'in:7,30,90'],
            'employee_id' => ['nullable', 'integer', 'exists:users,id'],
            'status' => ['nullable', Rule::in(WaConversation::STATUSES)],
        ]);

        $user = $request->user();
        $employeeId = isset($validated['employee_id']) ? (int) $validated['employee_id'] : null;

        return response()->json([
            'success' => true,
            'data' => [
                'metrics' => $this->metrics->for(
                    $user,
                    (int) ($validated['range'] ?? 7),
                    $employeeId,
                    $validated['status'] ?? null,
                ),
                'connection' => $this->connection($user->id),
                'filters' => [
                    'range' => (int) ($validated['range'] ?? 7),
                    'employee_id' => $employeeId,
                    'status' => $validated['status'] ?? null,
                    'statuses' => WaConversation::STATUSES,
                ],
                // Only the people who can actually own a chat are offered as a
                // filter — a dropdown listing a colleague nobody assigns work to is
                // a control that only ever produces an empty dashboard.
                'employees' => $this->employeeOptions($user),
            ],
        ]);
    }

    /**
     * Gateway first; the mirrored row only when the gateway cannot be reached.
     *
     * A dashboard that shows "Connected" off a stale row while the Node process is
     * down tells the office its replies went out. This is the one place the answer
     * has to be current.
     *
     * @return array<string, mixed>
     */
    private function connection(?int $userId = null): array
    {
        $sessionKey = WaSession::resolveSessionKeyForUser($userId);

        try {
            $status = $this->gateway->status($sessionKey);
        } catch (WhatsappGatewayException) {
            $status = ['gateway_online' => false];
        }

        $session = WaSession::forKey($sessionKey);
        $online = (bool) ($status['gateway_online'] ?? false);
        $state = $online ? (string) ($status['state'] ?? WaSession::STATE_DISCONNECTED) : $session->state;

        return [
            'gateway_online' => $online,
            'state' => $state,
            'state_label' => WaSession::stateLabel($state),
            'connected' => $state === WaSession::STATE_CONNECTED,
            'phone' => $status['phone'] ?? $session->phone,
            'profile_name' => $status['profile_name'] ?? $session->profile_name,
            'last_error' => $status['last_error'] ?? $session->last_error,
            'daily_sent' => $status['daily_sent'] ?? 0,
            'daily_cap' => $status['daily_cap'] ?? 0,
        ];
    }

    /**
     * @return list<array{id: int, name: string, designation: string|null}>
     */
    private function employeeOptions(User $viewer): array
    {
        $query = User::query()->where('is_active', true);

        if (! $viewer->can('whatsapp.manage')) {
            $query->where('id', $viewer->id);
        }

        return $query->orderBy('name')->limit(60)->get(['id', 'name', 'designation'])
            ->map(fn (User $u) => [
                'id' => (int) $u->id,
                'name' => $u->name,
                'designation' => $u->designation,
            ])
            ->all();
    }
}
