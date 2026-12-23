<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\WaMessage;
use App\Services\InvoiceWhatsappService;
use Illuminate\Http\Request;

/**
 * Send an invoice PDF to the customer's WhatsApp, mirroring the invoice email
 * path: queue first, log every attempt, never wait on WhatsApp inside the
 * request. The invoice show screen polls the thread for receipts.
 */
class WaInvoiceWhatsappController extends Controller
{
    public function send(Request $request, Invoice $invoice, InvoiceWhatsappService $service)
    {
        $this->authorize('send', $invoice);

        $validated = $request->validate([
            'caption' => ['nullable', 'string', 'max:'.config('whatsapp.max_body_length', 4096)],
            'phone' => ['nullable', 'string', 'max:32'],
            'brand' => ['nullable', 'string', 'max:150'],
        ]);

        if (in_array($invoice->status, ['paid', 'cancelled'], true)) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot send an invoice with status: '.$invoice->status,
            ], 422);
        }

        // Same contract as the email send: reaching the customer is what
        // "sent" means, whichever channel it went out by.
        if ($invoice->status === 'draft') {
            $invoice->status = 'sent';
            $invoice->save();
        }

        try {
            $message = $service->queueInvoice(
                $invoice,
                $request->user()->id,
                (string) ($validated['caption'] ?? ''),
                $validated['phone'] ?? null
            );
        } catch (\Throwable $e) {
            // A DomPDF failure is the realistic one here. The invoice is
            // already marked sent — the same trade the email send makes.
            return response()->json([
                'success' => false,
                'message' => 'Invoice could not be prepared for WhatsApp: '.$e->getMessage(),
                'data' => ['status' => $invoice->status],
            ], 500);
        }

        // No number on file is a data problem, not a crash: the invoice is
        // still marked sent and the user is told nothing went out, exactly as
        // the email path does.
        if ($message === null) {
            return response()->json([
                'success' => false,
                'message' => 'Invoice marked as sent, but nothing went to WhatsApp: this customer has no usable phone number.',
                'data' => ['status' => $invoice->status],
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => 'Invoice PDF queued for '.$message->phone.'.',
            'data' => ['id' => $message->id, 'status' => WaMessage::STATUS_QUEUED, 'phone' => $message->phone],
        ], 201);
    }

    /**
     * Sends made for this invoice, oldest first. Receipts keep arriving after
     * the request, so the modal re-reads this while it is open.
     */
    public function messages(Request $request, Invoice $invoice)
    {
        $this->authorize('view', $invoice);

        $rows = WaMessage::query()
            ->where('invoice_id', $invoice->id)
            ->orderByDesc('id')
            ->limit(100)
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

        $customer = $invoice->customer?->loadMissing(['contacts', 'brandsRelation']);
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

        if ($customer) {
            $addPhone($customer->phone, trim(($customer->name ?? 'Primary').' (Primary)'), true);
            foreach ($customer->contacts as $contact) {
                $label = trim($contact->name.($contact->designation ? ' · '.$contact->designation : ''));
                $addPhone($contact->phone, $label ?: 'Contact', (bool) $contact->is_primary);
            }
        }

        $brands = $customer
            ? collect($customer->brands_list)
                ->merge($customer->brandsRelation->pluck('name'))
                ->map(fn ($b) => trim((string) $b))
                ->filter()
                ->unique(fn ($b) => mb_strtolower($b))
                ->values()
                ->all()
            : [];

        return response()->json([
            'success' => true,
            'data' => $rows,
            'recipient_options' => [
                'phones' => $phones,
                'brands' => $brands,
            ],
        ]);
    }
}
