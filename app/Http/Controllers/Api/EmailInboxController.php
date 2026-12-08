<?php

namespace App\Http\Controllers\Api;

use App\Models\EmailMailbox;
use App\Models\EmailMessage;
use App\Services\ImapInboxService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class EmailInboxController extends BaseApiController
{
    public function __construct(private readonly ImapInboxService $imap)
    {
    }

    /**
     * Unified inbox payload for the signed-in user (strictly private to user_id).
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $mailboxId = $request->filled('mailbox_id') ? (int) $request->query('mailbox_id') : null;
        $category = (string) $request->query('category', 'all');
        $search = trim((string) $request->query('search', ''));
        $onlyUnread = $request->boolean('unread');

        $mailboxes = EmailMailbox::query()
            ->where('user_id', $user->id)
            ->withCount([
                'messages',
                'messages as unread_count' => fn ($q) => $q->where('is_read', false),
            ])
            ->orderBy('id')
            ->get();

        $baseQuery = EmailMessage::query()
            ->where('user_id', $user->id)
            ->when($mailboxId, fn ($q) => $q->where('mailbox_id', $mailboxId));

        $allForCounts = (clone $baseQuery)
            ->select('id', 'ai_category', 'is_read', 'from_name', 'from_email', 'subject', 'snippet')
            ->orderByDesc('sent_at')
            ->limit(150)
            ->get();

        $counts = [
            'all' => $allForCounts->count(),
            'important' => $allForCounts->where('ai_category', 'important')->count(),
            'needs_reply' => $allForCounts->where('ai_category', 'needs_reply')->count(),
            'updates' => $allForCounts->where('ai_category', 'updates')->count(),
            'noise' => $allForCounts->where('ai_category', 'noise')->count(),
            'unread' => $allForCounts->where('is_read', false)->count(),
        ];

        $messagesQuery = (clone $baseQuery)
            ->with('mailbox:id,email,label,color,provider');

        if (in_array($category, ['important', 'needs_reply', 'updates', 'noise'], true)) {
            $messagesQuery->where('ai_category', $category);
        } elseif ($category === 'starred') {
            $messagesQuery->where('is_starred', true);
        }

        if ($onlyUnread) {
            $messagesQuery->where('is_read', false);
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $messagesQuery->where(function ($q) use ($like) {
                $q->where('subject', 'like', $like)
                    ->orWhere('from_name', 'like', $like)
                    ->orWhere('from_email', 'like', $like)
                    ->orWhere('snippet', 'like', $like);
            });
        }

        $messages = $messagesQuery
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit(80)
            ->get();

        return $this->sendResponse([
            'mailboxes' => $mailboxes->map(fn (EmailMailbox $m) => $this->mailboxPayload($m))->values(),
            'messages' => $messages->map(fn (EmailMessage $msg) => $this->messagePayload($msg, false))->values(),
            'counts' => $counts,
            'digest' => $this->imap->buildDigest($allForCounts),
            'providers' => ImapInboxService::providers(),
        ], 'Email inbox loaded.');
    }

    /**
     * Test IMAP credentials and connect a new mailbox for the signed-in user.
     */
    public function storeMailbox(Request $request)
    {
        $user = $request->user();
        $providers = ImapInboxService::providers();

        $validated = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'provider' => ['required', Rule::in(array_keys($providers))],
            'app_password' => ['required', 'string', 'min:4', 'max:255'],
            'imap_host' => ['nullable', 'string', 'max:255'],
            'imap_port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'encryption' => ['nullable', Rule::in(['ssl', 'tls'])],
            'label' => ['nullable', 'string', 'max:80'],
            'color' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ]);

        $providerSpec = $providers[$validated['provider']];
        $host = trim((string) ($validated['imap_host'] ?? '')) ?: $providerSpec['host'];
        $port = (int) ($validated['imap_port'] ?? $providerSpec['port'] ?? 993);
        $encryption = $validated['encryption'] ?? $providerSpec['encryption'] ?? 'ssl';

        if ($host === '') {
            return $this->sendError('Please enter your IMAP server host.', [
                'imap_host' => ['IMAP server host is required for custom servers.'],
            ], 422);
        }

        $rawPassword = (string) $validated['app_password'];
        if (! empty($providerSpec['strip_spaces'])) {
            $rawPassword = preg_replace('/\s+/', '', $rawPassword) ?? $rawPassword;
        }

        // Real read-only IMAP connection test
        $test = $this->imap->testConnection($host, $port, $encryption, $validated['email'], $rawPassword);
        if (! $test['ok']) {
            return $this->sendError($test['message'], [
                'app_password' => [$test['message']],
            ], 422);
        }

        $mailbox = EmailMailbox::query()->firstOrNew([
            'user_id' => $user->id,
            'email' => strtolower(trim($validated['email'])),
        ]);

        $mailbox->fill([
            'provider' => $validated['provider'],
            'imap_host' => $host,
            'imap_port' => $port,
            'encryption' => $encryption,
            'label' => trim((string) ($validated['label'] ?? '')) ?: null,
            'color' => $validated['color'] ?? '#002e79',
            'status' => 'connected',
            'last_error' => null,
        ]);
        $mailbox->setPlainPassword($rawPassword);
        $mailbox->save();

        // Trigger initial sync immediately so inbox populates on first view
        $synced = 0;
        try {
            $syncRes = $this->imap->syncMailbox($mailbox, 25);
            $synced = $syncRes['synced'];
        } catch (\Throwable) {
            // Mailbox stays connected even if initial fetch had a transient issue
        }

        $mailbox->loadCount([
            'messages',
            'messages as unread_count' => fn ($q) => $q->where('is_read', false),
        ]);

        return $this->sendResponse([
            'mailbox' => $this->mailboxPayload($mailbox),
            'synced' => $synced,
        ], "Connected {$mailbox->email} and synced {$synced} message(s).", 201);
    }

    /**
     * Sync a single connected mailbox.
     */
    public function syncMailbox(Request $request, EmailMailbox $mailbox)
    {
        abort_unless((int) $mailbox->user_id === (int) $request->user()->id, 403);

        try {
            $result = $this->imap->syncMailbox($mailbox, 30);

            return $this->sendResponse($result, "Synced {$result['synced']} message(s) from {$mailbox->email}.");
        } catch (\Throwable $e) {
            return $this->sendError($e->getMessage(), [], 422);
        }
    }

    /**
     * Sync all connected mailboxes for the current user.
     */
    public function syncAll(Request $request)
    {
        $mailboxes = EmailMailbox::query()
            ->where('user_id', $request->user()->id)
            ->get();

        $totalSynced = 0;
        $errors = [];

        foreach ($mailboxes as $mailbox) {
            try {
                $res = $this->imap->syncMailbox($mailbox, 25);
                $totalSynced += $res['synced'];
            } catch (\Throwable $e) {
                $errors[] = "{$mailbox->email}: {$e->getMessage()}";
            }
        }

        return $this->sendResponse([
            'synced' => $totalSynced,
            'errors' => $errors,
        ], empty($errors)
            ? "Refreshed {$mailboxes->count()} mailbox(es) ({$totalSynced} messages checked)."
            : "Synced {$totalSynced} message(s) with ".count($errors).' warning(s).');
    }

    /**
     * Disconnect and delete a mailbox (plus its cached emails).
     */
    public function destroyMailbox(Request $request, EmailMailbox $mailbox)
    {
        abort_unless((int) $mailbox->user_id === (int) $request->user()->id, 403);

        $email = $mailbox->email;
        $mailbox->delete();

        return $this->sendResponse([], "Disconnected {$email}.");
    }

    /**
     * Show full email content (and mark as read in local cache).
     */
    public function showMessage(Request $request, EmailMessage $message)
    {
        abort_unless((int) $message->user_id === (int) $request->user()->id, 403);

        if (! $message->is_read) {
            $message->forceFill(['is_read' => true])->save();
        }

        $message->load('mailbox:id,email,label,color,provider');

        return $this->sendResponse($this->messagePayload($message, true), 'Message loaded.');
    }

    /**
     * Update message read/starred/category state locally (never modifies remote IMAP server).
     */
    public function updateMessage(Request $request, EmailMessage $message)
    {
        abort_unless((int) $message->user_id === (int) $request->user()->id, 403);

        $validated = $request->validate([
            'is_read' => ['sometimes', 'boolean'],
            'is_starred' => ['sometimes', 'boolean'],
            'ai_category' => ['sometimes', Rule::in(['important', 'needs_reply', 'updates', 'noise'])],
        ]);

        $message->fill($validated)->save();
        $message->load('mailbox:id,email,label,color,provider');

        return $this->sendResponse($this->messagePayload($message, false), 'Message updated.');
    }

    private function mailboxPayload(EmailMailbox $m): array
    {
        return [
            'id' => $m->id,
            'email' => $m->email,
            'provider' => $m->provider,
            'imap_host' => $m->imap_host,
            'imap_port' => (int) $m->imap_port,
            'label' => $m->label,
            'color' => $m->color ?: '#002e79',
            'status' => $m->status,
            'last_error' => $m->last_error,
            'last_synced_at' => optional($m->last_synced_at)->toIso8601String(),
            'last_synced_human' => $m->last_synced_at ? $m->last_synced_at->diffForHumans() : 'Never',
            'messages_count' => (int) ($m->messages_count ?? 0),
            'unread_count' => (int) ($m->unread_count ?? 0),
        ];
    }

    private function messagePayload(EmailMessage $msg, bool $withBody): array
    {
        $payload = [
            'id' => $msg->id,
            'mailbox_id' => $msg->mailbox_id,
            'mailbox' => $msg->mailbox ? [
                'id' => $msg->mailbox->id,
                'email' => $msg->mailbox->email,
                'label' => $msg->mailbox->label,
                'color' => $msg->mailbox->color ?: '#002e79',
            ] : null,
            'from_name' => $msg->from_name ?: $msg->from_email ?: 'Unknown',
            'from_email' => $msg->from_email,
            'to_email' => $msg->to_email,
            'subject' => $msg->subject ?: '(No subject)',
            'snippet' => $msg->snippet,
            'sent_at' => optional($msg->sent_at)->toIso8601String(),
            'sent_human' => $msg->sent_at ? $msg->sent_at->diffForHumans() : '',
            'is_read' => (bool) $msg->is_read,
            'is_starred' => (bool) $msg->is_starred,
            'ai_category' => $msg->ai_category ?: 'updates',
            'ai_summary' => $msg->ai_summary,
            'ai_priority' => (int) $msg->ai_priority,
        ];

        if ($withBody) {
            $payload['body_text'] = $msg->body_text;
        }

        return $payload;
    }
}
