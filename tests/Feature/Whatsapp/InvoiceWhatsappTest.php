<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\SendWhatsappMessage;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\User;
use App\Models\WaMessage;
use App\Services\InvoicePdfService;
use App\Services\InvoiceWhatsappService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Rbac\RbacTestCase;

/**
 * Invoice delivery over WhatsApp, the sibling of the invoice email path:
 * the PDF is attached to a queued wa_messages row anchored to the invoice, and
 * the customer's number comes from the customer record.
 */
class InvoiceWhatsappTest extends RbacTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'whatsapp.enabled' => true,
            'whatsapp.gateway_url' => 'http://gateway.test',
            'whatsapp.gateway_token' => 'test-gw-token',
            'whatsapp.webhook_secret' => 'test-webhook-secret',
        ]);

        // DomPDF is covered by the invoice PDF endpoint tests; here the send
        // path is what matters, so the render is a fixed stub.
        $this->app->instance(InvoicePdfService::class, new class extends InvoicePdfService
        {
            public function render(Invoice $invoice): string
            {
                return '%PDF-1.4 stub for '.$invoice->invoice_number;
            }
        });

        $this->seedRbac();
    }

    private function adminUser(): User
    {
        return User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail();
    }

    private function invoice(?string $phone, string $status = 'draft'): Invoice
    {
        $admin = $this->adminUser();

        $customer = Customer::create([
            'name' => 'Acme '.uniqid(),
            'email' => 'billing@acme.test',
            'phone' => $phone,
            'status' => 'active',
            'created_by' => $admin->id,
        ]);

        return Invoice::create([
            'invoice_number' => 'INV-'.strtoupper(substr(uniqid(), -6)),
            'customer_id' => $customer->id,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(15)->toDateString(),
            'subtotal' => 1000,
            'total_amount' => 1000,
            'status' => $status,
            'created_by' => $admin->id,
        ]);
    }

    public function test_sending_an_invoice_queues_a_pdf_message_and_marks_it_sent(): void
    {
        Storage::fake('local');
        Queue::fake();

        $invoice = $this->invoice('98765 43210');

        Sanctum::actingAs($this->adminUser());

        $response = $this->postJson("/api/invoices/{$invoice->id}/whatsapp", [
            'caption' => 'Invoice attached, pay by the 15th.',
        ])->assertCreated()->assertJsonPath('data.status', WaMessage::STATUS_QUEUED);

        $message = WaMessage::query()->where('invoice_id', $invoice->id)->firstOrFail();

        $this->assertSame($response->json('data.id'), $message->id);
        $this->assertSame('919876543210', $message->phone);
        $this->assertSame(WaMessage::DIRECTION_OUT, $message->direction);
        $this->assertSame('Invoice attached, pay by the 15th.', $message->body);
        $this->assertSame('application/pdf', $message->media_mime);
        $this->assertSame($invoice->getPdfFilename(), $message->media_name);
        $this->assertSame($this->adminUser()->id, $message->sent_by);
        $this->assertSame('sent', $invoice->fresh()->status);

        // The bytes are on the private disk before the job is queued, so the
        // worker can always find the file the row points at.
        Storage::disk('local')->assertExists($message->media_path);
        $this->assertStringStartsWith('%PDF', Storage::disk('local')->get($message->media_path));

        Queue::assertPushed(SendWhatsappMessage::class, fn ($job) => $job->waMessageId === $message->id);
    }

    public function test_a_caption_is_optional(): void
    {
        Storage::fake('local');
        Queue::fake();

        $invoice = $this->invoice('+91 98765-43210');

        Sanctum::actingAs($this->adminUser());

        $this->postJson("/api/invoices/{$invoice->id}/whatsapp", [])->assertCreated();

        $this->assertSame('', WaMessage::query()->where('invoice_id', $invoice->id)->value('body'));
    }

    public function test_a_customer_without_a_usable_number_is_reported_not_crashed(): void
    {
        Storage::fake('local');
        Queue::fake();

        $invoice = $this->invoice(null);

        Sanctum::actingAs($this->adminUser());

        $this->postJson("/api/invoices/{$invoice->id}/whatsapp", [])
            ->assertUnprocessable()
            ->assertJsonPath('success', false);

        $this->assertSame(0, WaMessage::query()->count());
        Queue::assertNothingPushed();

        // Same contract as the email path: marking is not rolled back, the
        // message says nothing went out, and no half-finished send is stored.
        $this->assertSame('sent', $invoice->fresh()->status);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_paid_and_cancelled_invoices_are_not_sent(): void
    {
        Storage::fake('local');
        Queue::fake();

        Sanctum::actingAs($this->adminUser());

        foreach (['paid', 'cancelled'] as $status) {
            $invoice = $this->invoice('9876543210', $status);

            $this->postJson("/api/invoices/{$invoice->id}/whatsapp", [])->assertUnprocessable();
        }

        $this->assertSame(0, WaMessage::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_invoices_send_permission_alone_does_not_allow_a_whatsapp_send(): void
    {
        Storage::fake('local');
        Queue::fake();

        $invoice = $this->invoice('9876543210');
        $billing = $this->userWithPermissions(['invoices.send', 'invoices.view', 'whatsapp.view'], 'billing_only');

        Sanctum::actingAs($billing);

        $this->postJson("/api/invoices/{$invoice->id}/whatsapp", [])->assertForbidden();

        $this->assertSame(0, WaMessage::query()->count());
        $this->assertSame('draft', $invoice->fresh()->status);
    }

    public function test_the_invoice_thread_lists_only_its_own_sends(): void
    {
        Storage::fake('local');
        Queue::fake();

        $invoice = $this->invoice('9876543210');
        $other = $this->invoice('9876543211');

        Sanctum::actingAs($this->adminUser());

        $this->postJson("/api/invoices/{$invoice->id}/whatsapp", [])->assertCreated();
        $this->postJson("/api/invoices/{$other->id}/whatsapp", [])->assertCreated();

        $this->getJson("/api/invoices/{$invoice->id}/whatsapp")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.media.name', $invoice->getPdfFilename())
            ->assertJsonPath('data.0.status', WaMessage::STATUS_QUEUED);
    }

    public function test_the_thread_needs_both_invoice_and_whatsapp_view(): void
    {
        Storage::fake('local');
        Queue::fake();

        $invoice = $this->invoice('9876543210');

        Sanctum::actingAs($this->adminUser());
        $this->postJson("/api/invoices/{$invoice->id}/whatsapp", [])->assertCreated();

        $noInvoices = $this->userWithPermissions(['whatsapp.view'], 'wa_only');

        Sanctum::actingAs($noInvoices);
        $this->getJson("/api/invoices/{$invoice->id}/whatsapp")->assertForbidden();
    }

    public function test_an_invoice_pdf_is_served_only_to_people_who_may_view_it(): void
    {
        Storage::fake('local');

        $invoice = $this->invoice('9876543210');
        $message = WaMessage::create([
            'invoice_id' => $invoice->id,
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => '',
            'media_path' => 'wa/invoice/'.$invoice->id.'/abc-invoice.pdf',
            'media_name' => $invoice->getPdfFilename(),
            'media_mime' => 'application/pdf',
            'status' => WaMessage::STATUS_SENT,
        ]);

        Storage::disk('local')->put($message->media_path, '%PDF-1.4 stub');

        $hr = User::factory()->create();
        $hr->assignRbacRole('hr');

        Sanctum::actingAs($hr);
        $this->getJson("/api/wa/messages/{$message->id}/media")->assertForbidden();

        Sanctum::actingAs($this->adminUser());
        // A PDF never previews inline: it leaves as an attachment.
        $this->get("/api/wa/messages/{$message->id}/media")
            ->assertOk()
            ->assertDownload($invoice->getPdfFilename());
    }

    public function test_a_message_with_no_anchor_exposes_no_file(): void
    {
        Storage::fake('local');

        $message = WaMessage::create([
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => '',
            'media_path' => 'wa/loose.pdf',
            'media_name' => 'loose.pdf',
            'media_mime' => 'application/pdf',
            'status' => WaMessage::STATUS_SENT,
        ]);

        Storage::disk('local')->put('wa/loose.pdf', '%PDF-1.4 stub');

        Sanctum::actingAs($this->adminUser());
        $this->getJson("/api/wa/messages/{$message->id}/media")->assertNotFound();
    }

    public function test_own_echo_of_an_invoice_pdf_claims_the_queued_row(): void
    {
        $queued = WaMessage::create([
            'invoice_id' => $this->invoice('9876543210')->id,
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => '',
            'media_path' => 'wa/invoice/1/x.pdf',
            'media_name' => 'invoice-x.pdf',
            'media_mime' => 'application/pdf',
            'status' => WaMessage::STATUS_QUEUED,
        ]);

        $this->postJson('/api/wa/webhook', ['event' => 'messages.upsert', 'data' => ['messages' => [[
            'id' => 'PDF1',
            'remote_jid' => '919876543210@s.whatsapp.net',
            'from_me' => true,
            'text' => null,
            'timestamp' => now()->getTimestampMs(),
            'type' => 'documentMessage',
        ]]]], ['x-wa-webhook-secret' => 'test-webhook-secret'])->assertNoContent();

        $this->assertSame(1, WaMessage::query()->count());
        $this->assertSame('PDF1', $queued->refresh()->wa_message_id);
        $this->assertSame(WaMessage::STATUS_SENT, $queued->status);
    }

    public function test_receipts_promote_an_invoice_message_to_delivered(): void
    {
        $message = WaMessage::create([
            'invoice_id' => $this->invoice('9876543210')->id,
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => '',
            'media_path' => 'wa/invoice/1/x.pdf',
            'wa_message_id' => 'PDF2',
            'status' => WaMessage::STATUS_SENT,
        ]);

        $this->postJson('/api/wa/webhook', ['event' => 'messages.update', 'data' => ['updates' => [
            ['id' => 'PDF2', 'status' => 'DELIVERY_ACK'],
        ]]], ['x-wa-webhook-secret' => 'test-webhook-secret'])->assertNoContent();

        $this->assertSame(WaMessage::STATUS_DELIVERED, $message->refresh()->status);
    }

    public function test_the_service_stores_the_pdf_the_job_will_upload(): void
    {
        Storage::fake('local');
        Queue::fake();

        $invoice = $this->invoice('9876543210');

        $message = app(InvoiceWhatsappService::class)
            ->queueInvoice($invoice, $this->adminUser()->id, 'Your invoice');

        $this->assertNotNull($message);
        $this->assertSame(WaMessage::STATUS_QUEUED, $message->status);
        Storage::disk('local')->assertExists($message->media_path);
        $this->assertStringStartsWith('wa/invoice/'.$invoice->id.'/', $message->media_path);
    }
}
