<?php

namespace App\Services;

use App\Models\EmailMailbox;
use App\Models\EmailMessage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * Zero-dependency read-only IMAP over SSL/TLS client (RFC 3501) + smart AI email triage.
 * Works on any PHP environment with OpenSSL enabled (no ext-imap required).
 */
class ImapInboxService
{
    /**
     * Supported mailbox providers with default IMAP settings.
     *
     * @return array<string, array{label: string, host: string, port: int, encryption: string, strip_spaces: bool}>
     */
    public static function providers(): array
    {
        return [
            'gmail' => [
                'label' => 'Gmail / Google Workspace',
                'host' => 'imap.gmail.com',
                'port' => 993,
                'encryption' => 'ssl',
                'strip_spaces' => true,
            ],
            'hostinger' => [
                'label' => 'Hostinger Webmail',
                'host' => 'imap.hostinger.com',
                'port' => 993,
                'encryption' => 'ssl',
                'strip_spaces' => false,
            ],
            'outlook' => [
                'label' => 'Outlook / Microsoft 365',
                'host' => 'outlook.office365.com',
                'port' => 993,
                'encryption' => 'ssl',
                'strip_spaces' => false,
            ],
            'zoho' => [
                'label' => 'Zoho Mail',
                'host' => 'imap.zoho.in',
                'port' => 993,
                'encryption' => 'ssl',
                'strip_spaces' => false,
            ],
            'yahoo' => [
                'label' => 'Yahoo Mail',
                'host' => 'imap.mail.yahoo.com',
                'port' => 993,
                'encryption' => 'ssl',
                'strip_spaces' => true,
            ],
            'custom' => [
                'label' => 'Custom IMAP Server',
                'host' => '',
                'port' => 993,
                'encryption' => 'ssl',
                'strip_spaces' => false,
            ],
        ];
    }

    /**
     * Verify credentials and read-only INBOX access over IMAP.
     *
     * @return array{ok: bool, message: string, exists?: int}
     */
    public function testConnection(string $host, int $port, string $encryption, string $email, string $password): array
    {
        $conn = null;
        try {
            $conn = $this->openSocket($host, $port, $encryption);
            $this->loginAndExamine($conn, $email, $password, $existsCount);
            $this->sendCommand($conn, 'A999', 'LOGOUT');
            fclose($conn);

            return [
                'ok' => true,
                'message' => 'Connected successfully (read-only INBOX verified).',
                'exists' => $existsCount,
            ];
        } catch (\Throwable $e) {
            if (is_resource($conn)) {
                @fclose($conn);
            }

            return [
                'ok' => false,
                'message' => $this->friendlyError($e->getMessage(), $host),
            ];
        }
    }

    /**
     * Sync latest messages from a mailbox in read-only EXAMINE mode.
     *
     * @return array{synced: int, total: int}
     */
    public function syncMailbox(EmailMailbox $mailbox, int $limit = 25): array
    {
        $conn = null;
        $synced = 0;

        try {
            $password = $mailbox->getPlainPassword();
            $conn = $this->openSocket($mailbox->imap_host, (int) $mailbox->imap_port, $mailbox->encryption ?: 'ssl');
            $this->loginAndExamine($conn, $mailbox->email, $password, $existsCount);

            if ($existsCount > 0) {
                $start = max(1, $existsCount - $limit + 1);
                $range = "{$start}:{$existsCount}";

                // Fetch UID, FLAGS, INTERNALDATE, and key headers + snippet body (PEEK keeps unread intact)
                $raw = $this->sendCommand(
                    $conn,
                    'A003',
                    "FETCH {$range} (UID FLAGS INTERNALDATE BODY.PEEK[HEADER.FIELDS (FROM TO SUBJECT DATE MESSAGE-ID LIST-UNSUBSCRIBE)] BODY.PEEK[TEXT]<0.4096>)"
                );

                $parsedMessages = $this->parseFetchBlock($raw);

                foreach ($parsedMessages as $msg) {
                    if (empty($msg['uid'])) {
                        continue;
                    }

                    $triage = $this->triageMessage($msg);

                    EmailMessage::updateOrCreate(
                        [
                            'mailbox_id' => $mailbox->id,
                            'uid' => (string) $msg['uid'],
                        ],
                        [
                            'user_id' => $mailbox->user_id,
                            'message_id' => $msg['message_id'],
                            'from_name' => $msg['from_name'],
                            'from_email' => $msg['from_email'],
                            'to_email' => $msg['to_email'],
                            'subject' => $msg['subject'] ?: '(No subject)',
                            'snippet' => $msg['snippet'],
                            'body_text' => $msg['body_text'],
                            'sent_at' => $msg['sent_at'],
                            'is_read' => $msg['is_read'],
                            'ai_category' => $triage['category'],
                            'ai_summary' => $triage['summary'],
                            'ai_priority' => $triage['priority'],
                        ]
                    );
                    $synced++;
                }
            }

            $this->sendCommand($conn, 'A999', 'LOGOUT');
            fclose($conn);

            $mailbox->forceFill([
                'status' => 'connected',
                'last_error' => null,
                'last_synced_at' => now(),
            ])->save();

            return ['synced' => $synced, 'total' => $existsCount];
        } catch (\Throwable $e) {
            if (is_resource($conn)) {
                @fclose($conn);
            }

            $friendly = $this->friendlyError($e->getMessage(), $mailbox->imap_host);
            $mailbox->forceFill([
                'status' => 'error',
                'last_error' => $friendly,
            ])->save();

            throw new \RuntimeException($friendly);
        }
    }

    /**
     * Classify an email into important / needs_reply / updates / noise.
     *
     * @param  array<string, mixed>  $msg
     * @return array{category: string, summary: string, priority: int}
     */
    public function triageMessage(array $msg): array
    {
        $subject = strtolower((string) ($msg['subject'] ?? ''));
        $fromEmail = strtolower((string) ($msg['from_email'] ?? ''));
        $body = strtolower((string) ($msg['snippet'] ?? ''));
        $hasUnsubscribe = ! empty($msg['has_unsubscribe']);
        $combined = $subject.' '.$body;

        // 1. Noise / Promotions / Automated bulk
        $noiseSenders = ['noreply', 'no-reply', 'donotreply', 'newsletter', 'marketing@', 'promotions@', 'mailer-daemon', 'digest@'];
        $noiseWords = ['unsubscribe', 'flash sale', '% off', 'weekly digest', 'newsletter', 'promotional', 'black friday', 'special offer'];

        $isAutomatedSender = false;
        foreach ($noiseSenders as $needle) {
            if (str_contains($fromEmail, $needle)) {
                $isAutomatedSender = true;
                break;
            }
        }

        // 2. Important business / billing / urgent signals
        $importantWords = ['invoice', 'payment', 'quotation', 'proposal', 'contract', 'urgent', 'asap', 'deadline', 'approved', 'gst', 'receipt', 'client', 'project', 'meeting', 'onboarding'];
        foreach ($importantWords as $word) {
            if (str_contains($combined, $word)) {
                $isQuestion = str_contains($combined, '?') || str_contains($combined, 'please confirm') || str_contains($combined, 'let me know') || str_contains($combined, 'waiting for');
                return [
                    'category' => $isQuestion ? 'needs_reply' : 'important',
                    'priority' => 1,
                    'summary' => $this->makeSummary($msg, $isQuestion ? 'Action or reply requested.' : 'Key business or billing update.'),
                ];
            }
        }

        // 3. Direct reply signals (human sender asking a question / follow-up)
        $replyWords = ['?', 'please reply', 'revert', 'get back to', 'can we', 'could you', 'let us know', 'follow up', 'following up', 'schedule a call', 'available'];
        if (! $isAutomatedSender && ! $hasUnsubscribe) {
            foreach ($replyWords as $word) {
                if (str_contains($combined, $word)) {
                    return [
                        'category' => 'needs_reply',
                        'priority' => 1,
                        'summary' => $this->makeSummary($msg, 'Direct message that likely needs a reply.'),
                    ];
                }
            }
        }

        if ($hasUnsubscribe || $isAutomatedSender) {
            foreach ($noiseWords as $word) {
                if (str_contains($combined, $word)) {
                    return [
                        'category' => 'noise',
                        'priority' => 3,
                        'summary' => $this->makeSummary($msg, 'Automated newsletter or promotional email.'),
                    ];
                }
            }

            return [
                'category' => 'updates',
                'priority' => 2,
                'summary' => $this->makeSummary($msg, 'Automated notification or account update.'),
            ];
        }

        return [
            'category' => 'updates',
            'priority' => 2,
            'summary' => $this->makeSummary($msg, 'General incoming message.'),
        ];
    }

    /**
     * Build a crisp daily AI digest across the user's synced messages.
     *
     * @param  \Illuminate\Support\Collection<int, EmailMessage>  $messages
     * @return array{headline: string, bullets: list<string>, powered_by: string}
     */
    public function buildDigest($messages): array
    {
        if ($messages->isEmpty()) {
            return [
                'headline' => 'Your unified inbox is synced and clean.',
                'bullets' => ['Refresh any connected mailbox to pull the latest messages and AI priority sorting.'],
                'powered_by' => 'smart',
            ];
        }

        $important = $messages->where('ai_category', 'important');
        $needsReply = $messages->where('ai_category', 'needs_reply');
        $unread = $messages->where('is_read', false);
        $noise = $messages->where('ai_category', 'noise');

        $bullets = [];
        if ($needsReply->isNotEmpty()) {
            $top = $needsReply->take(2)->map(fn (EmailMessage $m) => ($m->from_name ?: $m->from_email).' — "'.mb_strimwidth((string) $m->subject, 0, 56, '…').'"')->implode('; ');
            $bullets[] = $needsReply->count().' '.($needsReply->count() === 1 ? 'email needs' : 'emails need')." a reply: {$top}.";
        }
        if ($important->isNotEmpty()) {
            $topImp = $important->take(2)->map(fn (EmailMessage $m) => mb_strimwidth((string) $m->subject, 0, 56, '…'))->implode('; ');
            $bullets[] = $important->count().' important business '.($important->count() === 1 ? 'thread' : 'threads').": {$topImp}.";
        }
        if ($noise->isNotEmpty()) {
            $bullets[] = $noise->count().' promotional/newsletter '.($noise->count() === 1 ? 'message' : 'messages').' filtered into Noise so your main view stays focused.';
        }
        if (empty($bullets)) {
            $bullets[] = 'No urgent threads detected right now — '.$unread->count().' unread updates waiting when you have a moment.';
        }

        $headline = $needsReply->count() > 0
            ? "{$needsReply->count()} waiting for your reply · {$important->count()} important · {$unread->count()} unread"
            : "{$important->count()} important · {$unread->count()} unread across your connected mailboxes";

        // Optional Gemini enhancement if GEMINI_API_KEY is configured and live
        $geminiKey = config('services.gemini.key');
        if ($geminiKey && $messages->count() >= 2 && request()->boolean('ai_refresh')) {
            try {
                $contextLines = $messages->take(12)->map(fn (EmailMessage $m) => sprintf(
                    '- [%s] From: %s | Subject: %s | Snippet: %s',
                    $m->ai_category,
                    $m->from_name ?: $m->from_email,
                    $m->subject,
                    mb_strimwidth((string) $m->snippet, 0, 110, '…')
                ))->implode("\n");

                $model = config('services.gemini.model', 'gemini-flash-latest');
                $url = rtrim((string) config('services.gemini.base_url'), '/')."/{$model}:generateContent?key={$geminiKey}";
                $resp = Http::timeout(10)->post($url, [
                    'contents' => [[
                        'parts' => [[
                            'text' => "Summarize what matters most today from these inbox emails in 3 short, direct bullet points (max 18 words each, plain text, no markdown bold):\n{$contextLines}",
                        ]],
                    ]],
                ]);

                if ($resp->successful()) {
                    $text = trim((string) data_get($resp->json(), 'candidates.0.content.parts.0.text', ''));
                    $aiLines = array_values(array_filter(array_map(
                        fn ($line) => trim(ltrim(trim($line), '-•* ')),
                        preg_split('/\r?\n/', $text) ?: []
                    )));
                    if (! empty($aiLines)) {
                        return [
                            'headline' => $headline,
                            'bullets' => array_slice($aiLines, 0, 4),
                            'powered_by' => 'gemini',
                        ];
                    }
                }
            } catch (\Throwable) {
                // Fall back silently to deterministic digest
            }
        }

        return [
            'headline' => $headline,
            'bullets' => array_slice($bullets, 0, 4),
            'powered_by' => 'smart',
        ];
    }

    /**
     * @return resource
     */
    private function openSocket(string $host, int $port, string $encryption)
    {
        $scheme = strtolower($encryption) === 'ssl' ? 'ssl' : 'tcp';
        $target = "{$scheme}://{$host}:{$port}";

        $context = stream_context_create([
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ]);

        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($target, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $context);
        if (! $socket) {
            throw new \RuntimeException("Could not reach {$host}:{$port} ({$errstr}).");
        }

        stream_set_timeout($socket, 15);
        $greeting = fgets($socket, 4096);
        if ($greeting === false || ! str_starts_with(trim($greeting), '* OK')) {
            throw new \RuntimeException('IMAP server did not send a valid greeting.');
        }

        if ($scheme === 'tcp' && strtolower($encryption) === 'tls') {
            $this->sendCommand($socket, 'A000', 'STARTTLS');
            if (! @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new \RuntimeException('Failed to negotiate STARTTLS encryption.');
            }
        }

        return $socket;
    }

    /**
     * @param  resource  $socket
     */
    private function loginAndExamine($socket, string $email, string $password, ?int &$existsCount = 0): void
    {
        $escapedEmail = $this->imapQuote($email);
        $escapedPass = $this->imapQuote($password);

        $loginResp = $this->sendCommand($socket, 'A001', "LOGIN {$escapedEmail} {$escapedPass}");
        if (! preg_match('/^A001 OK\b/mi', $loginResp)) {
            throw new \RuntimeException('Authentication failed. Check your email address and App Password.');
        }

        // EXAMINE opens INBOX strictly read-only — never alters \Seen flags or deletes mail.
        $examResp = $this->sendCommand($socket, 'A002', 'EXAMINE "INBOX"');
        if (! preg_match('/^A002 OK\b/mi', $examResp)) {
            throw new \RuntimeException('Connected, but could not open INBOX in read-only mode.');
        }

        $existsCount = 0;
        if (preg_match('/\*\s+(\d+)\s+EXISTS/i', $examResp, $m)) {
            $existsCount = (int) $m[1];
        }
    }

    /**
     * @param  resource  $socket
     */
    private function sendCommand($socket, string $tag, string $command): string
    {
        fwrite($socket, "{$tag} {$command}\r\n");
        $response = '';
        while (! feof($socket)) {
            $line = fgets($socket, 8192);
            if ($line === false) {
                break;
            }
            $response .= $line;
            if (preg_match('/^'.preg_quote($tag, '/').'\s+(OK|NO|BAD)\b/i', $line)) {
                break;
            }
        }

        return $response;
    }

    private function imapQuote(string $value): string
    {
        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    /**
     * Parse IMAP FETCH response blocks into structured message records.
     *
     * @return list<array<string, mixed>>
     */
    private function parseFetchBlock(string $raw): array
    {
        $chunks = preg_split('/(?=\*\s+\d+\s+FETCH\s+\()/i', $raw) ?: [];
        $messages = [];

        foreach ($chunks as $chunk) {
            if (! preg_match('/^\*\s+\d+\s+FETCH\s+\(/i', $chunk)) {
                continue;
            }

            $uid = null;
            if (preg_match('/\bUID\s+(\d+)/i', $chunk, $m)) {
                $uid = $m[1];
            }
            if (! $uid) {
                continue;
            }

            $isRead = false;
            if (preg_match('/\bFLAGS\s+\(([^)]*)\)/i', $chunk, $m)) {
                $isRead = stripos($m[1], '\\Seen') !== false;
            }

            $sentAt = null;
            if (preg_match('/\bINTERNALDATE\s+"([^"]+)"/i', $chunk, $m)) {
                try {
                    $sentAt = Carbon::parse($m[1]);
                } catch (\Throwable) {
                }
            }

            // Extract literal blocks {length}\r\n...
            $headerBlock = '';
            $bodyBlock = '';
            if (preg_match('/BODY\[HEADER\.FIELDS[^\]]*\]\s*\{(\d+)\}\r?\n/i', $chunk, $hm, PREG_OFFSET_CAPTURE)) {
                $len = (int) $hm[1][0];
                $startPos = $hm[0][1] + strlen($hm[0][0]);
                $headerBlock = substr($chunk, $startPos, $len);
            }
            if (preg_match('/BODY\[TEXT\](?:<\d+>)?\s*\{(\d+)\}\r?\n/i', $chunk, $bm, PREG_OFFSET_CAPTURE)) {
                $len = (int) $bm[1][0];
                $startPos = $bm[0][1] + strlen($bm[0][0]);
                $bodyBlock = substr($chunk, $startPos, $len);
            }

            $headers = $this->parseHeaders($headerBlock);
            [$fromName, $fromEmail] = $this->parseAddress($headers['from'] ?? '');
            $subject = $this->decodeMimeHeader($headers['subject'] ?? '(No subject)');

            if (! $sentAt && ! empty($headers['date'])) {
                try {
                    $sentAt = Carbon::parse($headers['date']);
                } catch (\Throwable) {
                    $sentAt = now();
                }
            }

            $cleanBody = $this->extractReadableText($bodyBlock);
            $snippet = mb_strimwidth(preg_replace('/\s+/', ' ', trim($cleanBody)) ?? '', 0, 220, '…');

            $messages[] = [
                'uid' => $uid,
                'message_id' => isset($headers['message-id']) ? mb_substr(trim($headers['message-id']), 0, 250) : null,
                'from_name' => $fromName ? mb_substr($fromName, 0, 250) : null,
                'from_email' => $fromEmail ? mb_substr($fromEmail, 0, 250) : null,
                'to_email' => isset($headers['to']) ? mb_substr($this->decodeMimeHeader($headers['to']), 0, 250) : null,
                'subject' => mb_substr($subject, 0, 490),
                'snippet' => $snippet,
                'body_text' => mb_substr($cleanBody, 0, 12000),
                'sent_at' => $sentAt ?? now(),
                'is_read' => $isRead,
                'has_unsubscribe' => ! empty($headers['list-unsubscribe']),
            ];
        }

        return $messages;
    }

    /**
     * @return array<string, string>
     */
    private function parseHeaders(string $block): array
    {
        // Unfold RFC 5322 continuation lines
        $unfolded = preg_replace('/\r?\n[ \t]+/', ' ', $block) ?? $block;
        $headers = [];
        foreach (preg_split('/\r?\n/', $unfolded) ?: [] as $line) {
            $pos = strpos($line, ':');
            if ($pos === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $pos)));
            $val = trim(substr($line, $pos + 1));
            if ($name !== '') {
                $headers[$name] = $val;
            }
        }

        return $headers;
    }

    private function decodeMimeHeader(string $value): string
    {
        if (function_exists('iconv_mime_decode')) {
            $decoded = @iconv_mime_decode($value, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8');
            if (is_string($decoded) && $decoded !== '') {
                return trim($decoded);
            }
        }

        return trim(preg_replace_callback('/=\?([^?]+)\?([BQ])\?([^?]*)\?=/i', function ($m) {
            $enc = strtoupper($m[2]);
            $data = $enc === 'B' ? base64_decode($m[3], true) : quoted_printable_decode(str_replace('_', ' ', $m[3]));

            return is_string($data) ? $data : $m[0];
        }, $value) ?? $value);
    }

    /**
     * @return array{0: ?string, 1: ?string}
     */
    private function parseAddress(string $raw): array
    {
        $decoded = $this->decodeMimeHeader($raw);
        if (preg_match('/^(.*?)<([^>]+)>/', $decoded, $m)) {
            $name = trim(trim($m[1]), "\"' ");
            $email = trim($m[2]);

            return [$name ?: null, $email ?: null];
        }
        if (preg_match('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', $decoded, $m)) {
            return [null, trim($m[0])];
        }

        return [$decoded ?: null, null];
    }

    private function extractReadableText(string $rawBody): string
    {
        $text = $rawBody;

        // If multipart, prefer text/plain section if present
        if (preg_match('/Content-Type:\s*text\/plain[^\r\n]*\r?\n(?:[^\r\n]+\r?\n)*\r?\n(.*?)(?:\r?\n--|\z)/is', $rawBody, $m)) {
            $text = $m[1];
        }

        if (preg_match('/=[0-9A-F]{2}/i', $text)) {
            $text = quoted_printable_decode($text);
        }

        // Strip HTML tags & style/script blocks cleanly
        $text = preg_replace('/<(style|script)[^>]*>.*?<\/\1>/is', ' ', $text) ?? $text;
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/[ \t]+/', ' ', $text) ?? $text;
        $text = preg_replace('/\r?\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }

    private function makeSummary(array $msg, string $fallback): string
    {
        $snippet = trim((string) ($msg['snippet'] ?? ''));
        if ($snippet !== '') {
            return mb_strimwidth($snippet, 0, 140, '…');
        }

        return $fallback;
    }

    private function friendlyError(string $raw, string $host): string
    {
        $lower = strtolower($raw);
        if (str_contains($lower, 'authentication failed') || str_contains($lower, 'invalid credentials')) {
            return 'Authentication failed. Make sure you pasted a valid 16-character App Password (not your normal login password) and IMAP is enabled.';
        }
        if (str_contains($lower, 'could not reach') || str_contains($lower, 'timed out') || str_contains($lower, 'getaddrinfo')) {
            return "Could not connect to {$host}. Check the IMAP host/port and ensure outbound port 993 is open.";
        }

        return $raw;
    }
}
