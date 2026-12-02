<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WaConnectionLog;
use App\Models\WaSession;
use App\Services\WhatsappGatewayException;
use App\Services\WhatsappGatewayService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Pairing and the connection's own record (P1, widened for the hub).
 *
 * Everything here proxies the gateway and treats the local wa_sessions row as the
 * fallback for when that process is down — the screen has to say something useful
 * while the Node service is restarting, and "no data" is more honest than a stale
 * "connected".
 *
 * No QR string and no session credential ever leaves through this controller. The
 * QR is returned only to whoever holds `whatsapp.pair`, because scanning one turns
 * a phone into the CRM's identity; the logs are readable by `whatsapp.view` and so
 * hold only what happened, never what was used.
 */
class WaSettingsController extends Controller
{
    public function __construct(
        private readonly WhatsappGatewayService $gateway,
    ) {
    }

    /**
     * Poll target for the settings page, the lead modal and the hub header.
     */
    public function status(Request $request): JsonResponse
    {
        $this->authorize('viewAny', WaSession::class);

        return response()->json(['success' => true, 'data' => $this->state($request)]);
    }

    /**
     * The QR, and only for whoever is allowed to pair a device.
     */
    public function qr(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('whatsapp.pair'), 403, 'Only the account owner may link a device.');

        try {
            return response()->json(['success' => true, 'data' => ['qr' => $this->gateway->qr()]]);
        } catch (WhatsappGatewayException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 409);
        }
    }

    /**
     * Ask the gateway to retry now instead of waiting for its backoff timer.
     *
     * A 409 rather than a failure: the two reasons this cannot happen — the device
     * was unlinked from the phone, or the socket is already open — are states the
     * screen has to show differently.
     */
    public function reconnect(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('whatsapp.pair'), 403);

        try {
            $result = $this->gateway->reconnect();
        } catch (WhatsappGatewayException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 503);
        }

        WaConnectionLog::record(
            (string) ($result['state'] ?? 'reconnecting'),
            WaConnectionLog::SOURCE_ACTION,
            isset($result['error']) ? (string) $result['error'] : 'Reconnect requested from the CRM.',
            ['user_id' => $request->user()->id],
        );

        $state = $this->state($request);

        if (! ($result['ok'] ?? false)) {
            return response()->json(['success' => false, 'message' => $result['error'] ?? 'The gateway could not reconnect.', 'data' => $state], 409);
        }

        return response()->json(['success' => true, 'message' => 'Reconnect requested.', 'data' => $state]);
    }

    public function logout(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('whatsapp.pair'), 403);

        try {
            $this->gateway->logout();
        } catch (WhatsappGatewayException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $session = WaSession::singleton();
        $session->noteState(WaSession::STATE_LOGGED_OUT, [
            'phone' => null,
            'profile_name' => null,
            'error' => 'Signed out from the CRM.',
        ]);

        WaConnectionLog::record(WaSession::STATE_LOGGED_OUT, WaConnectionLog::SOURCE_ACTION, 'Device signed out from the CRM.', [
            'user_id' => $request->user()->id,
        ]);

        return response()->json(['success' => true, 'message' => 'WhatsApp device signed out.']);
    }

    /**
     * What the connection has been doing — including the gateway's own counters.
     *
     * The daily figures come from the gateway's memory of what it pushed at
     * WhatsApp, not from wa_messages, because a message row is written the moment
     * the office queues a send. Showing that as "sent" would flatter the office and
     * hide the fact that no worker is running.
     */
    public function logs(Request $request): JsonResponse
    {
        $this->authorize('viewAny', WaSession::class);

        $validated = $request->validate([
            'per_page' => ['nullable', 'integer', 'min:10', 'max:100'],
        ]);

        $page = WaConnectionLog::query()
            ->with('user:id,name')
            ->latest('id')
            ->paginate((int) ($validated['per_page'] ?? 30))
            ->withQueryString();

        return response()->json([
            'success' => true,
            'data' => [
                'logs' => $page->getCollection()->map(fn (WaConnectionLog $log) => [
                    'id' => $log->id,
                    'state' => $log->state,
                    'state_label' => WaSession::stateLabel($log->state),
                    'source' => $log->source,
                    'phone' => $log->phone,
                    'message' => $log->message,
                    'reconnect_attempt' => $log->reconnect_attempt,
                    'user' => $log->user?->name,
                    'created_at' => optional($log->created_at)->toIso8601String(),
                ]),
                'meta' => [
                    'current_page' => $page->currentPage(),
                    'last_page' => $page->lastPage(),
                    'total' => $page->total(),
                ],
            ],
        ]);
    }

    /**
     * Gateway first, local row second, and never a blend of the two.
     *
     * Mixing them would let a stale row answer for a live socket — the screen would
     * show yesterday's number against today's state.
     *
     * @return array<string, mixed>
     */
    private function state(Request $request): array
    {
        $gateway = $this->gateway->status();
        $session = WaSession::singleton();
        $online = (bool) ($gateway['gateway_online'] ?? false);
        $state = $online ? ($gateway['state'] ?? 'disconnected') : $session->state;

        return [
            'enabled' => (bool) config('whatsapp.enabled'),
            'gateway_online' => $online,
            'connected' => $state === WaSession::STATE_CONNECTED,
            'state' => $state,
            'state_label' => WaSession::stateLabel($state),
            'phone' => $gateway['phone'] ?? $session->phone,
            'profile_name' => $gateway['profile_name'] ?? $session->profile_name,
            'qr_available' => (bool) ($gateway['qr_available'] ?? false),
            'qr_age_seconds' => $gateway['qr_age_seconds'] ?? null,
            'logged_out' => (bool) ($gateway['logged_out'] ?? false),
            'last_error' => $gateway['last_error'] ?? $session->last_error,
            'reconnect_attempt' => $gateway['reconnect_attempt'] ?? null,
            'reconnect_due_at' => $gateway['reconnect_due_at'] ?? null,
            'daily_sent' => $gateway['daily_sent'] ?? 0,
            'daily_cap' => $gateway['daily_cap'] ?? 0,
            'uptime_seconds' => $gateway['uptime_seconds'] ?? null,
            'last_connected_at' => $gateway['last_connected_at'] ?? optional($session->last_connected_at)->toIso8601String(),
            'last_disconnected_at' => $gateway['last_disconnected_at'] ?? optional($session->last_disconnected_at)->toIso8601String(),
            'can_pair' => (bool) $request->user()?->can('whatsapp.pair'),
        ];
    }
}
