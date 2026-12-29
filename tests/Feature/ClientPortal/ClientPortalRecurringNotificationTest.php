<?php

namespace Tests\Feature\ClientPortal;

use Laravel\Sanctum\Sanctum;
use App\Models\Customer;
use App\Models\RecurringInvoiceTemplate;
use App\Services\RecurringInvoiceService;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

class ClientPortalRecurringNotificationTest extends ClientPortalTestCase
{
    public function test_generating_a_recurring_invoice_notifies_only_that_customers_portal_users(): void
    {
        Mail::fake();
        Queue::fake();

        $customer = $this->customer(['name' => 'Acme Corp', 'email' => 'billing@acme.test']);
        $otherCustomer = $this->customer(['name' => 'Other Corp']);

        $user = $this->portalUser([$customer]);
        $outsider = $this->portalUser([$otherCustomer]);

        $invoice = app(RecurringInvoiceService::class)->generateFromTemplate($this->template($customer));

        $this->assertTrue($invoice->is_recurring);
        $this->assertSame($customer->id, $invoice->customer_id);

        $notification = $user->fresh()->notifications()->first();
        $this->assertNotNull($notification);
        $this->assertSame('recurring_invoice_generated', $notification->data['type']);
        $this->assertSame($invoice->id, $notification->data['invoice_id']);
        $this->assertSame($invoice->invoice_number, $notification->data['invoice_number']);
        $this->assertSame(route('portal.invoices.show', $invoice->id), $notification->data['url']);
        $this->assertStringContainsString($invoice->invoice_number, $notification->data['message']);

        $this->assertSame(0, $outsider->fresh()->notifications()->count());
        $this->assertSame(0, $this->staff->fresh()->notifications()->count());
    }

    public function test_portal_header_bell_shows_unread_recurring_invoice_notifications(): void
    {
        Mail::fake();
        Queue::fake();

        $customer = $this->customer(['email' => 'billing@acme.test']);
        $user = $this->portalUser([$customer]);
        $outsider = $this->portalUser([$this->customer()]);

        $invoice = app(RecurringInvoiceService::class)->generateFromTemplate($this->template($customer));

        Sanctum::actingAs($user);
        $this->getJson('/api/v1/notifications')->assertOk()
            ->assertJsonCount(1, 'data.items')
            ->assertSee($invoice->invoice_number)
            ->assertSee('has been generated');
        $this->getJson('/api/v1/notifications/unread-count')->assertOk()->assertJsonPath('data.unread_count', 1);

        Sanctum::actingAs($outsider);
        $this->getJson('/api/v1/notifications')->assertOk()->assertJsonCount(0, 'data.items');
    }

    public function test_a_client_can_mark_a_recurring_invoice_notification_as_read(): void
    {
        Mail::fake();
        Queue::fake();

        $customer = $this->customer(['email' => 'billing@acme.test']);
        $user = $this->portalUser([$customer]);

        $invoice = app(RecurringInvoiceService::class)->generateFromTemplate($this->template($customer));

        $notification = $user->fresh()->notifications()->first();

        $this->actingAs($user)
            ->post(route('portal.notifications.mark-as-read', $notification->id))
            ->assertRedirect(route('portal.invoices.show', $invoice->id));

        $this->assertNotNull($notification->fresh()->read_at);
    }

    public function test_mark_all_as_read_only_touches_the_signed_in_users_notifications(): void
    {
        Mail::fake();
        Queue::fake();

        $customer = $this->customer(['email' => 'billing@acme.test']);
        $user = $this->portalUser([$customer]);

        $service = app(RecurringInvoiceService::class);
        $service->generateFromTemplate($this->template($customer));
        $service->generateFromTemplate($this->template($customer));

        $this->assertSame(2, $user->fresh()->unreadNotifications()->count());

        $this->actingAs($user)
            ->post(route('portal.notifications.mark-all-as-read'))
            ->assertRedirect();

        $this->assertSame(0, $user->fresh()->unreadNotifications()->count());
    }

    public function test_a_client_cannot_mark_another_clients_notification_as_read(): void
    {
        Mail::fake();
        Queue::fake();

        $customer = $this->customer(['email' => 'billing@acme.test']);
        $otherCustomer = $this->customer(['email' => 'billing@other.test']);

        $user = $this->portalUser([$customer]);
        $outsider = $this->portalUser([$otherCustomer]);

        app(RecurringInvoiceService::class)->generateFromTemplate($this->template($customer));

        $notification = $user->fresh()->notifications()->first();

        $this->actingAs($outsider)
            ->post(route('portal.notifications.mark-as-read', $notification->id))
            ->assertNotFound();

        $this->assertNull($notification->fresh()->read_at);
    }

    private function template(Customer $customer): RecurringInvoiceTemplate
    {
        return RecurringInvoiceTemplate::create([
            'name' => 'Monthly retainer',
            'customer_id' => $customer->id,
            'frequency' => 'monthly',
            'start_date' => now()->subMonth()->toDateString(),
            'next_generation_date' => now()->toDateString(),
            'subtotal' => 1000,
            'tax_amount' => 118,
            'discount_amount' => 0,
            'payment_terms' => 'Net 30',
            'notes' => 'Monthly retainer',
            'is_active' => true,
            'created_by' => $this->staff->id,
        ]);
    }
}
