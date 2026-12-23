<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\WaMessage;
use App\Services\WaConversationService;
use App\Support\WaPhone;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * P2: send a WhatsApp message to one lead from the lead screen, and read the
 * conversation. The send itself is queued — this request never waits on
 * WhatsApp, so the modal shows "queued" honestly and polls for receipts.
 */
class WaLeadWhatsappController extends Controller
{
    public function __construct(private readonly WaConversationService $threads)
    {
    }

    public function send(Request $request, Lead $lead)
    {
        $this->authorize('update', $lead);

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'body' => ['required', 'string', 'max:'.config('whatsapp.max_body_length', 4096)],
        ]);

        $digits = WaPhone::normalize($validated['phone']);

        if ($digits === null) {
            return response()->json([
                'success' => false,
                'message' => 'That is not a usable WhatsApp number. Include the country code.',
            ], 422);
        }

        $user = $request->user();
        $body = \App\Models\WaTemplate::fillText(
            $validated['body'],
            \App\Models\WaTemplate::contextFor($lead, null, $user),
        );
        $message = WaMessage::create([
            'session_key' => \App\Models\WaSession::resolveSessionKeyForUser($user->id),
            'owner_user_id' => $user->id,
            'lead_id' => $lead->id,
            'direction' => WaMessage::DIRECTION_OUT,
            'message_type' => WaMessage::TYPE_TEXT,
            'phone' => $digits,
            'body' => $body,
            'status' => WaMessage::STATUS_QUEUED,
            'sent_by' => $request->user()->id,
        ]);

        // The thread exists from the moment the office writes, not from the
        // moment WhatsApp acknowledges: the inbox and the lead screen have to
        // agree about what was said even while no worker is running.
        // The thread exists from the moment the office writes, not from the
        // moment WhatsApp acknowledges: the inbox and the lead screen have to
        // agree about what was said even while no worker is running.
        $this->threads->register($message);

        $message = \App\Jobs\SendWhatsappMessage::dispatchNowSafely($message->id) ?? $message;

        LeadActivity::create([
            'lead_id' => $lead->id,
            'user_id' => $request->user()->id,
            'activity_type' => 'whatsapp_sent',
            'description' => Str::limit($validated['body'], 90),
            'old_value' => null,
            'new_value' => $digits,
        ]);

        return response()->json([
            'success' => true,
            'data' => ['id' => $message->id, 'status' => $message->status],
        ], 201);
    }

    /**
     * Same queue-first contract as a text send, with the bytes parked on the
     * private disk: the request never holds an upload while WhatsApp answers.
     */
    public function sendMedia(Request $request, Lead $lead)
    {
        $this->authorize('update', $lead);

        $validated = $request->validate([
            'phone' => ['required', 'string', 'max:32'],
            'caption' => ['nullable', 'string', 'max:1024'],
            'file' => ['required', 'file', 'max:'.config('whatsapp.media_max_kb')],
        ]);

        $digits = WaPhone::normalize($validated['phone']);

        if ($digits === null) {
            return response()->json([
                'success' => false,
                'message' => 'That is not a usable WhatsApp number. Include the country code.',
            ], 422);
        }

        $file = $request->file('file');
        $name = $this->safeName($file->getClientOriginalName());

        // Extension, not sniffed mimetype: finfo reports a real .xlsx as plain
        // zip, so a mimetype allow-list would reject the files people need most.
        if (! in_array($this->extensionOf($name), $this->allowedExtensions(), true)) {
            return response()->json([
                'success' => false,
                'message' => 'That file type is not allowed for WhatsApp. Supported: images, videos, audio, PDFs, documents, spreadsheets, and ZIP.',
            ], 422);
        }

        // Random prefix, readable tail: two files called report.xlsx must not
        // overwrite each other, and the download still names itself properly.
        $stored = $file->storeAs("wa/{$lead->id}", Str::random(20).'-'.$name, 'local');
        $caption = trim((string) ($validated['caption'] ?? ''));

        $user = $request->user();
        if ($caption !== '') {
            $caption = \App\Models\WaTemplate::fillText(
                $caption,
                \App\Models\WaTemplate::contextFor($lead, null, $user),
            );
        }
        $message = WaMessage::create([
            'session_key' => \App\Models\WaSession::resolveSessionKeyForUser($user->id),
            'owner_user_id' => $user->id,
            'lead_id' => $lead->id,
            'direction' => WaMessage::DIRECTION_OUT,
            'message_type' => WaMessage::typeForMedia((string) $file->getMimeType()),
            'phone' => $digits,
            'body' => $caption,
            'media_path' => $stored,
            'media_name' => $name,
            'media_mime' => (string) $file->getMimeType(),
            'media_size' => (int) $file->getSize(),
            'status' => WaMessage::STATUS_QUEUED,
            'sent_by' => $request->user()->id,
        ]);

        $this->threads->register($message);

        $message = \App\Jobs\SendWhatsappMessage::dispatchNowSafely($message->id) ?? $message;

        LeadActivity::create([
            'lead_id' => $lead->id,
            'user_id' => $request->user()->id,
            'activity_type' => 'whatsapp_sent',
            'description' => $caption === ''
                ? 'File: '.$name
                : Str::limit($caption, 70).' · '.$name,
            'old_value' => null,
            'new_value' => $digits,
        ]);

        return response()->json([
            'success' => true,
            'data' => ['id' => $message->id, 'status' => $message->status],
        ], 201);
    }

    /**
     * The thread for this lead, oldest first, capped so a long-lived number
     * cannot turn the modal into a full table scan.
     */
    public function messages(Request $request, Lead $lead)
    {
        $this->authorize('view', $lead);

        $user = $request->user();
        $userSessionKey = 'user_'.$user->id;

        $rows = WaMessage::query()
            ->where('lead_id', $lead->id)
            ->where(function ($q) use ($user, $userSessionKey): void {
                $q->where('owner_user_id', $user->id)
                    ->orWhere('session_key', $userSessionKey)
                    ->orWhere(function ($legacy) use ($user): void {
                        $legacy->whereNull('owner_user_id')
                            ->where('sent_by', $user->id);
                    });
            })
            ->orderByDesc('id')
            ->limit(200)
            ->get()
            ->sortBy('id')
            ->values()
            ->map(fn (WaMessage $m) => [
                'id' => $m->id,
                'direction' => $m->direction,
                'body' => $m->body,
                'status' => $m->status,
                'error' => $m->error,
                'phone' => $m->phone,
                'sender' => $m->sender?->name,
                'media' => $m->hasMedia() ? [
                    'name' => $m->media_name,
                    'mime' => $m->media_mime,
                    'size' => $m->media_size,
                ] : null,
                'sent_at' => optional($m->sent_at)->toIso8601String(),
                'created_at' => optional($m->created_at)->toIso8601String(),
            ]);

        $lead->loadMissing(['convertedCustomer.contacts', 'convertedCustomer.brandsRelation']);
        $phones = [];
        $seenPhones = [];
        $addPhone = static function (?string $raw, string $label, bool $isPrimary = false) use (&$phones, &$seenPhones): void {
            $trimmed = trim((string) $raw);
            if ($trimmed === '') {
                return;
            }
            $key = preg_replace('/\D+/', '', $trimmed) ?: $trimmed;
            if (isset($seenPhones[$key])) {
                return;
            }
            $seenPhones[$key] = true;
            $phones[] = [
                'phone' => $trimmed,
                'label' => $label,
                'is_primary' => $isPrimary,
            ];
        };

        $addPhone($lead->phone, trim(($lead->name ?? 'Lead').' (Primary)'), true);
        if (is_array($lead->extra_fields)) {
            $additional = $lead->extra_fields['additional_phones'] ?? null;
            if (is_array($additional)) {
                foreach ($additional as $idx => $item) {
                    if (is_array($item)) {
                        $num = $item['phone'] ?? '';
                        $lbl = trim((string) ($item['label'] ?? '')) ?: 'Additional #'.($idx + 1);
                        $addPhone((string) $num, $lbl);
                    } elseif (is_scalar($item)) {
                        $addPhone((string) $item, 'Additional #'.($idx + 1));
                    }
                }
            }
            foreach ($lead->extra_fields as $k => $v) {
                if (! is_scalar($v)) {
                    continue;
                }
                if (preg_match('/phone|mobile|whatsapp|contact/i', (string) $k)) {
                    $addPhone((string) $v, ucfirst(str_replace('_', ' ', (string) $k)));
                }
            }
        }
        $customer = $lead->convertedCustomer;
        if ($customer) {
            $addPhone($customer->phone, trim(($customer->name ?? 'Customer').' (Customer)'), false);
            foreach ($customer->contacts as $contact) {
                $label = trim($contact->name.($contact->designation ? ' · '.$contact->designation : ''));
                $addPhone($contact->phone, $label ?: 'Contact', (bool) $contact->is_primary);
            }
        }

        $brands = collect([$lead->company])
            ->merge($customer ? $customer->brands_list : [])
            ->merge($customer ? $customer->brandsRelation->pluck('name') : [])
            ->map(fn ($b) => trim((string) $b))
            ->filter()
            ->unique(fn ($b) => mb_strtolower($b))
            ->values()
            ->all();

        return response()->json([
            'success' => true,
            'data' => $rows,
            'recipient_options' => [
                'phones' => $phones,
                'brands' => $brands,
            ],
        ]);
    }

    /**
     * A client filename is display text, never a path: separators and control
     * characters come out before it reaches storage or a download header.
     */
    private function safeName(string $original): string
    {
        $name = str_replace(['/', '\\', "\0", "\n", "\r"], '', trim($original));
        $name = preg_replace('/\s+/', ' ', $name) ?? '';

        return substr($name === '' ? 'attachment' : $name, 0, 180);
    }

    private function extensionOf(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }

    /**
     * @return list<string>
     */
    private function allowedExtensions(): array
    {
        return array_values(array_filter(array_map(
            static fn (string $ext) => strtolower(trim($ext)),
            explode(',', (string) config('whatsapp.media_mimes')),
        )));
    }
}
