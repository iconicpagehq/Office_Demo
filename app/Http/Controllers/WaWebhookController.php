<?php

namespace App\Http\Controllers;

use App\Models\WaMessageEvent;
use App\Services\WaEventProcessor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * wa-gateway -> Laravel. Server-to-server: authenticated by shared secret
 * header, not by a user session. Registered before the sanctum group and
 * never inside it.
 */
class WaWebhookController extends Controller
{
    private const EVENTS = [
        'connection.update',
        'messages.upsert',
        'messages.update',
    ];

    public function handle(Request $request, WaEventProcessor $processor)
    {
        $secret = (string) config('whatsapp.webhook_secret');

        if ($secret === '' || ! hash_equals($secret, (string) $request->header('x-wa-webhook-secret'))) {
            return response()->json(['message' => 'Invalid webhook secret.'], 401);
        }

        $event = (string) $request->input('event');
        $data = (array) $request->input('data');

        if (! in_array($event, self::EVENTS, true)) {
            return response()->noContent();
        }

        $logData = $data;
        if (isset($logData['messages']) && is_array($logData['messages'])) {
            $logData['messages'] = array_map(static function ($msg) {
                if (is_array($msg) && array_key_exists('media_base64', $msg)) {
                    $msg['media_base64'] = '[stripped]';
                }

                return $msg;
            }, $logData['messages']);
        }

        WaMessageEvent::create([
            'event' => $event,
            'payload' => ['data' => $logData, 'at' => $request->input('at')],
        ]);

        try {
            $processor->handle($event, $data);
        } catch (Throwable $e) {
            // The gateway fire-and-forgets; a 500 tells it nothing. The raw
            // event row above is what makes this diagnosable after the fact.
            Log::error('WhatsApp webhook handler failed', [
                'event' => $event,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->noContent();
    }
}
