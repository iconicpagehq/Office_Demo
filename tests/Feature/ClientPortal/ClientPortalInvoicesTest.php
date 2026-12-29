<?php

namespace Tests\Feature\ClientPortal;

use Laravel\Sanctum\Sanctum;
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

        $sent = $this->invoice($customer, ['status' => 'sent']);
        $paid = $this->invoice($customer, ['status' => 'paid']);
        $this->invoice($customer, ['status' => 'draft']);
        $this->invoice($otherCustomer, ['status' => 'sent']);

        Sanctum::actingAs($user);
        $response = $this->getJson('/api/v1/client/invoices')->assertOk()->assertCachedPrivately()
            ->assertDontSee('Other Client');

        $this->assertEqualsCanonicalizing([$sent->id, $paid->id], array_column($response->json('data.items'), 'id'));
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

        Sanctum::actingAs($user);
        $this->getJson("/api/v1/client/invoices/{$invoice->id}")
            ->assertOk()
            ->assertSee('INV-2026-0100')
            ->assertSee('Website retainer')
            ->assertSee('Bank Transfer')
            ->assertSee('TXN-9988');

        $foreign = $this->invoice($otherCustomer);
        $this->getJson("/api/v1/client/invoices/{$foreign->id}")->assertNotFound();

        $draft = $this->invoice($customer, ['status' => 'draft']);
        $this->getJson("/api/v1/client/invoices/{$draft->id}")->assertNotFound();
    }

    public function test_portal_invoice_filters_apply_status_date_range_and_sort(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer]);

        $old = $this->invoice($customer, ['status' => 'sent', 'invoice_date' => now()->subDays(30)->toDateString()]);
        $new = $this->invoice($customer, ['status' => 'paid', 'invoice_date' => now()->subDays(2)->toDateString()]);

        Sanctum::actingAs($user);
        $ids = fn (array $query) => array_column(
            $this->getJson('/api/v1/client/invoices?' . http_build_query($query))->assertOk()->json('data.items'),
            'id'
        );

        $this->assertSame([$new->id], $ids(['date_from' => now()->subDays(7)->toDateString(), 'date_to' => now()->toDateString()]));
        $this->assertSame([$old->id], $ids(['status' => 'sent']));
        $this->assertSame([$old->id, $new->id], $ids(['sort' => 'oldest']));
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
