<?php

namespace App\Services;

use App\Jobs\SendWhatsappMessage;
use App\Models\Invoice;
use App\Models\WaMessage;
use App\Support\WaPhone;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Turns "this invoice should reach the customer on WhatsApp" into a stored PDF,
 * a queued message row and a job — the same shape InvoiceEmailService uses for
 * SMTP, so both channels are queue-first and both leave a log behind.
 *
 * The PDF is rendered during the request (DomPDF is local CPU, the same cost as
 * the Download PDF button) while the network hop to WhatsApp stays on the
 * worker. Without a worker the row simply stays `queued`.
 */
class InvoiceWhatsappService
{
    public function __construct(private InvoicePdfService $pdf, private WaConversationService $threads)
    {
    }

    /**
     * @return WaMessage|null null when the customer has no number to send to
     */
    public function queueInvoice(Invoice $invoice, ?int $userId = null, string $caption = '', ?string $phoneOverride = null): ?WaMessage
    {
        $phone = WaPhone::normalize($phoneOverride ?: $invoice->customer?->phone);

        if ($phone === null) {
            Log::warning('Invoice WhatsApp send skipped: customer has no usable phone number', [
                'invoice_id' => $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'customer_id' => $invoice->customer_id,
            ]);

            return null;
        }

        // The invoice view reads these relations; a caller that loaded the
        // invoice without them would otherwise trigger extra queries mid-render.
        $invoice->loadMissing(['customer', 'items.service', 'payments.creator']);

        $bytes = $this->pdf->render($invoice);
        $name = $invoice->getPdfFilename();

        // Same private-disk convention as an uploaded attachment, under its own
        // folder so a lead id can never collide with an invoice id.
        $stored = sprintf('wa/invoice/%d/%s-%s', $invoice->id, Str::random(20), $name);
        Storage::disk('local')->put($stored, $bytes);

        $message = WaMessage::create([
            'invoice_id' => $invoice->id,
            'direction' => WaMessage::DIRECTION_OUT,
            'message_type' => WaMessage::TYPE_DOCUMENT,
            'phone' => $phone,
            'body' => trim($caption),
            'media_path' => $stored,
            'media_name' => $name,
            'media_mime' => 'application/pdf',
            'media_size' => strlen($bytes),
            'status' => WaMessage::STATUS_QUEUED,
            'sent_by' => $userId,
        ]);

        // A bill that went out on WhatsApp is part of that conversation. Linking
        // the customer here is what makes the thread say "invoice sent" instead
        // of the salesperson finding out from the invoice screen.
        $conversation = $this->threads->register($message);
        $customerId = $invoice->customer_id;

        if ($customerId !== null && $conversation->contact !== null && $conversation->contact->customer_id === null) {
            $conversation->contact->forceFill(['customer_id' => $customerId])->save();
        }

        $message = SendWhatsappMessage::dispatchNowSafely($message->id) ?? $message;

        return $message;
    }
}
