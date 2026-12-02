<?php

namespace App\Notifications;

use App\Models\Invoice;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

/**
 * Sent to the client portal users of a customer when its recurring invoice
 * template generates a new invoice.
 */
class RecurringInvoiceGeneratedNotification extends Notification
{
    use Queueable;

    public const TYPE = 'recurring_invoice_generated';

    public function __construct(protected Invoice $invoice)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toArray(object $notifiable): array
    {
        $invoice = $this->invoice;
        $amount = '₹' . number_format((float) $invoice->total_amount, 2);

        $message = "Your recurring invoice {$invoice->invoice_number} for {$amount} has been generated.";

        $dueDate = $this->dueDateLabel();
        if ($dueDate !== null) {
            $message .= " Due on {$dueDate}.";
        }

        return [
            'type' => self::TYPE,
            'invoice_id' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'customer_id' => $invoice->customer_id,
            'customer_name' => $invoice->customer?->name,
            'amount' => (float) $invoice->total_amount,
            'due_date' => $invoice->due_date?->toDateString(),
            'message' => $message,
            'url' => route('portal.invoices.show', $invoice->id),
        ];
    }

    private function dueDateLabel(): ?string
    {
        $dueDate = $this->invoice->due_date;

        if ($dueDate === null) {
            return null;
        }

        return ($dueDate instanceof Carbon ? $dueDate->copy() : Carbon::parse($dueDate))->format('d M Y');
    }
}
