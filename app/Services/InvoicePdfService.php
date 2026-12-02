<?php

namespace App\Services;

use App\Models\Invoice;
use Barryvdh\DomPDF\Facade\Pdf as PdfFacade;

/**
 * The one place an invoice turns into PDF bytes.
 *
 * Delivery paths that build an outgoing artefact — the invoice email
 * attachment and the WhatsApp document send — call render() instead of
 * repeating the DomPDF options, because a difference here means the customer
 * gets a different-looking invoice depending on which channel it arrived by.
 */
class InvoicePdfService
{
    public function render(Invoice $invoice): string
    {
        // A fresh checkout has no storage/fonts and DomPDF fails rather than
        // falls back, so the directory is created rather than assumed.
        $fontsDir = storage_path('fonts');

        if (! is_dir($fontsDir)) {
            mkdir($fontsDir, 0755, true);
        }

        return PdfFacade::setOptions([
            'isRemoteEnabled' => true,
            'isHtml5ParserEnabled' => true,
            'isFontSubsettingEnabled' => true,
        ])->loadView('invoices.pdf', ['invoice' => $invoice])->output();
    }
}
