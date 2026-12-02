<?php

namespace Tests\Feature\ClientPortal;

use App\Models\Customer;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\InvoicePayment;
use Illuminate\Support\Str;

class ClientPortalInvoicesTest extends ClientPortalTestCase
{
    public function test_portal_lists_only_generated_invoices_for_eligible_customers(): void
    {
        $customer = $this->customer(['name' => 'First Client']);
        $otherCustomer = $this->customer(['name' => 'Other Client']);
        $user = $this->portalUser([$customer]);

        $this->invoice($customer, ['invoice_number' => 'INV-2026-0001', 'status' => 'sent']);
        $this->invoice($customer, ['invoice_number' => 'INV-2026-0002', 'status' => 'paid']);
        $this->invoice($customer, ['invoice_number' => 'INV-2026-0003', 'status' => 'draft']);
        $this->invoice($otherCustomer, ['invoice_number' => 'INV-2026-0004', 'status' => 'sent']);

        $this->actingAs($user)->get(route('portal.invoices.index'))
            ->assertOk()
            ->assertSee('INV-2026-0001')
            ->assertSee('INV-2026-0002')
            ->assertDontSee('INV-2026-0003')
            ->assertDontSee('INV-2026-0004')
            ->assertSee('First Client')
            ->assertDontSee('Other Client');
    }

    public function test_portal_invoice_detail_is_scoped_and_shows_items_and_payments(): void
    {
        $customer = $this->customer(['name' => 'First Client']);
        $otherCustomer = $this->customer(['name' => 'Other Client']);
        $user = $this->portalUser([$customer]);

        $invoice = $this->invoice($customer, ['invoice_number' => 'INV-2026-0100']);
        InvoiceItem::create([
            'invoice_id' => $invoice->id,
            'description' => 'Website retainer',
            'quantity' => 1,
            'unit_price' => 1000,
            'total' => 1000,
            'item_order' => 1,
        ]);
        InvoicePayment::create([
            'invoice_id' => $invoice->id,
            'amount' => 480,
            'payment_date' => now()->subDay()->toDateString(),
            'payment_method' => 'Bank Transfer',
            'reference_number' => 'TXN-9988',
            'created_by' => $this->staff->id,
        ]);

        $this->actingAs($user)->get(route('portal.invoices.show', $invoice))
            ->assertOk()
            ->assertSee('INV-2026-0100')
            ->assertSee('Website retainer')
            ->assertSee('Bank Transfer')
            ->assertSee('TXN-9988');

        $foreign = $this->invoice($otherCustomer, ['invoice_number' => 'INV-2026-0101']);
        $this->actingAs($user)->get(route('portal.invoices.show', $foreign))->assertNotFound();

        $draft = $this->invoice($customer, ['invoice_number' => 'INV-2026-0102', 'status' => 'draft']);
        $this->actingAs($user)->get(route('portal.invoices.show', $draft))->assertNotFound();
    }

    public function test_portal_invoice_filters_apply_status_date_range_and_sort(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer]);

        $this->invoice($customer, [
            'invoice_number' => 'INV-OLD-0001',
            'status' => 'sent',
            'invoice_date' => now()->subDays(30)->toDateString(),
        ]);
        $this->invoice($customer, [
            'invoice_number' => 'INV-NEW-0002',
            'status' => 'paid',
            'invoice_date' => now()->subDays(2)->toDateString(),
        ]);

        $this->actingAs($user)->get(route('portal.invoices.index', [
            'date_from' => now()->subDays(7)->toDateString(),
            'date_to' => now()->toDateString(),
        ]))
            ->assertOk()
            ->assertSee('INV-NEW-0002')
            ->assertDontSee('INV-OLD-0001');

        $this->actingAs($user)->get(route('portal.invoices.index', ['status' => 'sent']))
            ->assertOk()
            ->assertSee('INV-OLD-0001')
            ->assertDontSee('INV-NEW-0002');

        $sorted = $this->actingAs($user)->get(route('portal.invoices.index', ['sort' => 'oldest']))->getContent();
        $this->assertLessThan(strpos($sorted, 'INV-NEW-0002'), strpos($sorted, 'INV-OLD-0001'));
    }

    public function test_portal_invoice_pdf_is_scoped_to_eligible_customers(): void
    {
        $customer = $this->customer();
        $otherCustomer = $this->customer();
        $user = $this->portalUser([$customer]);

        $invoice = $this->invoice($customer, ['invoice_number' => 'INV-PDF-0001']);

        $this->actingAs($user)->get(route('portal.invoices.pdf', $invoice))
            ->assertOk()
            ->assertHeader('content-type', 'application/pdf');

        $foreign = $this->invoice($otherCustomer, ['invoice_number' => 'INV-PDF-0002']);
        $this->actingAs($user)->get(route('portal.invoices.pdf', $foreign))->assertNotFound();
    }

    private function invoice(Customer $customer, array $attributes = []): Invoice
    {
        return Invoice::create(array_merge([
            'invoice_number' => 'INV-TEST-' . Str::upper(Str::random(6)),
            'customer_id' => $customer->id,
            'invoice_date' => now()->subDays(3)->toDateString(),
            'due_date' => now()->addDays(10)->toDateString(),
            'subtotal' => 1000,
            'tax_amount' => 180,
            'discount_amount' => 0,
            'total_amount' => 1180,
            'status' => 'sent',
            'created_by' => $this->staff->id,
        ], $attributes));
    }
}
