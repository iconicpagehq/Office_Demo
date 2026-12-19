<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class ZoomService
{
    public function isConfigured(): bool
    {
        return filled(config('services.zoom.account_id'))
            && filled(config('services.zoom.client_id'))
            && filled(config('services.zoom.client_secret'));
    }

    public function getAccessToken(): string
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('Zoom API is not configured. Please set ZOOM_ACCOUNT_ID, ZOOM_CLIENT_ID, and ZOOM_CLIENT_SECRET in .env.');
        }

        return Cache::remember('zoom.s2s_access_token', now()->addMinutes(50), function () {
            $accountId = (string) config('services.zoom.account_id');
            $clientId = (string) config('services.zoom.client_id');
            $clientSecret = (string) config('services.zoom.client_secret');

            $response = Http::asForm()
                ->withBasicAuth($clientId, $clientSecret)
                ->timeout(15)
                ->post('https://zoom.us/oauth/token', [
                    'grant_type' => 'account_credentials',
                    'account_id' => $accountId,
                ]);

            if (! $response->successful()) {
                $msg = $response->json('reason') ?: $response->json('message') ?: $response->body();
                throw new RuntimeException('Zoom authentication failed: ' . $msg);
            }

            $token = $response->json('access_token');
            if (! is_string($token) || $token === '') {
                throw new RuntimeException('Zoom authentication did not return an access token.');
            }

            return $token;
        });
    }

    /**
     * Schedule a Zoom meeting via Zoom Server-to-Server OAuth API.
     *
     * @return array{id: string, join_url: string, start_url: ?string, password: ?string}
     */
    public function createMeeting(
        string $topic,
        CarbonInterface $startTime,
        int $durationMinutes = 30,
        ?string $agenda = null,
        ?string $inviteeEmail = null,
        ?string $hostEmail = null
    ): array {
        $token = $this->getAccessToken();
        $host = trim((string) ($hostEmail ?: config('services.zoom.host_email') ?: 'me')) ?: 'me';
        $timezone = config('app.timezone', 'Asia/Kolkata');

        $settings = [
            'join_before_host' => true,
            'waiting_room' => false,
            'host_video' => true,
            'participant_video' => true,
        ];

        if ($inviteeEmail && filter_var($inviteeEmail, FILTER_VALIDATE_EMAIL)) {
            $settings['meeting_invitees'] = [['email' => $inviteeEmail]];
        }

        $payload = [
            'topic' => mb_substr($topic, 0, 200),
            'type' => 2,
            'start_time' => $startTime->copy()->setTimezone($timezone)->format('Y-m-d\TH:i:s'),
            'duration' => max(15, min(480, $durationMinutes)),
            'timezone' => $timezone,
            'agenda' => $agenda ? mb_substr($agenda, 0, 2000) : '',
            'settings' => $settings,
        ];

        $response = Http::withToken($token)
            ->timeout(20)
            ->post('https://api.zoom.us/v2/users/' . urlencode($host) . '/meetings', $payload);

        if ($response->status() === 401) {
            Cache::forget('zoom.s2s_access_token');
            $token = $this->getAccessToken();
            $response = Http::withToken($token)
                ->timeout(20)
                ->post('https://api.zoom.us/v2/users/' . urlencode($host) . '/meetings', $payload);
        }

        $fallbackHost = trim((string) (config('services.zoom.host_email') ?: 'me')) ?: 'me';
        if ($response->status() === 404 && $host !== $fallbackHost) {
            $response = Http::withToken($token)
                ->timeout(20)
                ->post('https://api.zoom.us/v2/users/' . urlencode($fallbackHost) . '/meetings', $payload);
        }

        if (! $response->successful()) {
            $msg = $response->json('message') ?: $response->body();
            throw new RuntimeException('Zoom meeting creation failed: ' . $msg);
        }

        $data = $response->json();

        return [
            'id' => (string) ($data['id'] ?? ''),
            'join_url' => (string) ($data['join_url'] ?? ''),
            'start_url' => $data['start_url'] ?? null,
            'password' => $data['password'] ?? null,
        ];
    }

    public function updateMeeting(string $meetingId, CarbonInterface $startTime, ?int $durationMinutes = null): void
    {
        if (! $this->isConfigured() || trim($meetingId) === '') {
            return;
        }

        $timezone = config('app.timezone', 'Asia/Kolkata');
        $payload = [
            'start_time' => $startTime->copy()->setTimezone($timezone)->format('Y-m-d\TH:i:s'),
            'timezone' => $timezone,
        ];
        if ($durationMinutes !== null && $durationMinutes > 0) {
            $payload['duration'] = $durationMinutes;
        }

        $token = $this->getAccessToken();
        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout(15)
            ->patch('https://api.zoom.us/v2/meetings/' . urlencode($meetingId), $payload);

        if (! $response->successful()) {
            $msg = $response->json('message') ?: $response->body();
            throw new RuntimeException('Zoom reschedule failed: ' . $msg);
        }
    }

    public function deleteMeeting(string $meetingId): void
    {
        if (! $this->isConfigured() || trim($meetingId) === '') {
            return;
        }

        try {
            $token = $this->getAccessToken();
            Http::withToken($token)
                ->timeout(10)
                ->delete('https://api.zoom.us/v2/meetings/' . urlencode($meetingId));
        } catch (\Throwable) {
            // Non-blocking cleanup when cancelling/deleting a follow-up.
        }
    }

    /**
     * Send a direct Zoom Team Chat message to a colleague by their Zoom email.
     */
    public function sendChatMessage(string $toEmail, string $message, ?string $fromUser = null): void
    {
        $toEmail = trim($toEmail);
        if (! $this->isConfigured() || $toEmail === '' || trim($message) === '') {
            return;
        }

        $sender = trim((string) ($fromUser ?: config('services.zoom.host_email') ?: 'me')) ?: 'me';
        $fallbackSender = trim((string) (config('services.zoom.host_email') ?: 'me')) ?: 'me';

        $token = $this->getAccessToken();
        $payload = [
            'message' => mb_substr($message, 0, 4000),
            'to_contact' => $toEmail,
        ];

        $response = Http::withToken($token)
            ->acceptJson()
            ->timeout(10)
            ->post('https://api.zoom.us/v2/chat/users/' . urlencode($sender) . '/messages', $payload);

        // If the assigner's email isn't a Zoom user in this account, fall back to the default Zoom sender.
        if (! $response->successful() && $sender !== $fallbackSender) {
            $response = Http::withToken($token)
                ->acceptJson()
                ->timeout(10)
                ->post('https://api.zoom.us/v2/chat/users/' . urlencode($fallbackSender) . '/messages', $payload);
        }

        if (! $response->successful()) {
            $msg = $response->json('message') ?: $response->body();
            throw new RuntimeException('Zoom chat failed: ' . $msg);
        }
    }
}
