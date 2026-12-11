<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * The only place this app talks to wa-gateway. Every method throws
 * WhatsappGatewayException with a message a salesperson can act on — the
 * gateway's own error strings were written for operators, so they are mapped,
 * not passed through raw.
 */
class WhatsappGatewayService
{
    /**
     * @return array{state: string, phone: ?string, qr_available: bool, logged_out: bool, daily_sent: int, daily_cap: int, gateway_online: bool}
     */
    public function status(string $sessionKey = 'default'): array
    {
        if (! config('whatsapp.enabled')) {
            return $this->disabledStatus();
        }

        try {
            $response = $this->request('get', '/status?session_key='.urlencode($sessionKey));

            if ($response->failed()) {
                return $this->offlineStatus();
            }

            $body = (array) $response->json();
        } catch (ConnectionException) {
            // The page must still render when the gateway process is down, so
            // the admin sees "offline" and not an exception screen.
            return $this->offlineStatus();
        }

        return array_merge(
            $this->onlyKeys($body, [
                'state', 'phone', 'profile_name', 'qr_available', 'qr_age_seconds', 'logged_out',
                'daily_sent', 'daily_cap', 'last_connected_at', 'last_disconnected_at',
                'last_error', 'reconnect_attempt', 'reconnect_due_at', 'uptime_seconds',
            ]),
            ['gateway_online' => true],
        );
    }

    private function offlineStatus(): array
    {
        return [
            'state' => 'disconnected',
            'phone' => null,
            'qr_available' => false,
            'logged_out' => false,
            'daily_sent' => 0,
            'daily_cap' => 0,
            'gateway_online' => false,
        ];
    }

    public function qr(string $sessionKey = 'default'): string
    {
        $this->assertEnabled();

        $response = $this->requestJson('get', '/qr?session_key='.urlencode($sessionKey));

        $qr = (string) ($response['qr'] ?? '');

        if ($qr === '') {
            throw new WhatsappGatewayException('No pairing QR is available yet. The gateway is still connecting — try again in a few seconds.');
        }

        return $qr;
    }

    public function logout(string $sessionKey = 'default'): void
    {
        $this->assertEnabled();
        $this->requestJson('post', '/logout', ['session_key' => $sessionKey]);
    }

    /**
     * Ask the gateway to stop waiting out its backoff and dial now.
     *
     * @return array{ok: bool, state: string, error?: string}
     */
    public function reconnect(string $sessionKey = 'default'): array
    {
        $this->assertEnabled();

        return $this->requestJson('post', '/reconnect', ['session_key' => $sessionKey]);
    }

    /**
     * @return array{wa_message_id: ?string, jid: string}
     */
    public function send(string $digits, string $text, string $sessionKey = 'default'): array
    {
        $this->assertEnabled();

        $response = $this->requestJson('post', '/send', [
            'session_key' => $sessionKey,
            'to' => $digits,
            'text' => $text,
        ]);

        return [
            'wa_message_id' => isset($response['wa_message_id']) ? (string) $response['wa_message_id'] : null,
            'jid' => (string) ($response['jid'] ?? "{$digits}@s.whatsapp.net"),
        ];
    }

    /**
     * @return array{wa_message_id: ?string, jid: string}
     */
    public function sendMedia(string $digits, string $absolutePath, string $fileName, string $mimeType, string $caption = '', string $sessionKey = 'default'): array
    {
        $this->assertEnabled();

        $bytes = @file_get_contents($absolutePath);

        if ($bytes === false) {
            throw new WhatsappGatewayException('The stored file could not be read. Please attach it again.');
        }

        // The mimetype we already validated travels as a field: the multipart
        // part's own content type is guessed from the filename by the HTTP
        // client, and WhatsApp chooses the bubble style from it.
        $response = Http::withHeaders($this->headers())
            ->timeout((int) config('whatsapp.media_timeout', 90))
            ->attach('file', $bytes, $fileName)
            ->post($this->url('/send-media'), [
                'session_key' => $sessionKey,
                'to' => $digits,
                'fileName' => $fileName,
                'mimetype' => $mimeType,
                'caption' => $caption,
            ]);

        if ($response->failed()) {
            throw new WhatsappGatewayException($this->explain($response));
        }

        $body = (array) $response->json();

        return [
            'wa_message_id' => isset($body['wa_message_id']) ? (string) $body['wa_message_id'] : null,
            'jid' => (string) ($body['jid'] ?? "{$digits}@s.whatsapp.net"),
        ];
    }

    private function assertEnabled(): void
    {
        if (! config('whatsapp.enabled')) {
            throw new WhatsappGatewayException('WhatsApp sending is not enabled on this server.');
        }
    }

    private function disabledStatus(): array
    {
        return [
            'state' => 'disconnected',
            'phone' => null,
            'qr_available' => false,
            'logged_out' => false,
            'daily_sent' => 0,
            'daily_cap' => 0,
            'gateway_online' => false,
            'disabled' => true,
        ];
    }

    /**
     * @return array<string, mixed> decoded JSON body
     */
    private function requestJson(string $method, string $path, ?array $json = null): array
    {
        $request = Http::withHeaders($this->headers())
            ->timeout((int) config('whatsapp.timeout', 10))
            ->acceptJson();

        if (! in_array($method, ['post', 'put', 'patch'], true)) {
            $response = $request->{$method}($this->url($path));
        } else {
            $response = $request->{$method}($this->url($path), $json ?? []);
        }

        if ($response->failed()) {
            throw new WhatsappGatewayException($this->explain($response));
        }

        return (array) $response->json();
    }

    private function request(string $method, string $path): \Illuminate\Http\Client\Response
    {
        return Http::withHeaders($this->headers())
            ->timeout((int) config('whatsapp.timeout', 10))
            ->acceptJson()
            ->{$method}($this->url($path));
    }

    private function url(string $path): string
    {
        return config('whatsapp.gateway_url').$path;
    }

    private function headers(): array
    {
        return ['x-wa-token' => (string) config('whatsapp.gateway_token')];
    }

    private function explain(\Illuminate\Http\Client\Response $response): string
    {
        $gatewayError = trim((string) ($response->json('error') ?? ''));

        if ($response->status() === 409) {
            return $gatewayError !== ''
                ? $gatewayError
                : 'WhatsApp is not connected right now. Check the WhatsApp settings page.';
        }

        if ($response->status() === 429) {
            return 'WhatsApp send limit reached. Try again shortly.';
        }

        if ($response->status() === 401 || $response->status() === 403) {
            // Our token is wrong, not "you lack permission" — never show this to a user as theirs.
            return 'The WhatsApp gateway is misconfigured on this server (token mismatch). Please contact the administrator.';
        }

        if ($gatewayError !== '') {
            return $gatewayError;
        }

        return 'The WhatsApp gateway could not be reached. Please try again.';
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function onlyKeys(array $body, array $keys): array
    {
        return array_intersect_key($body, array_flip($keys));
    }
}
