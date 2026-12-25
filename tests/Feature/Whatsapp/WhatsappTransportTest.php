<?php

namespace Tests\Feature\Whatsapp;

use App\Jobs\SendWhatsappMessage;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\User;
use App\Models\WaMessage;
use App\Models\WaSession;
use App\Services\WhatsappGatewayException;
use App\Services\WhatsappGatewayService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * P0-P3 of waauto.md: the webhook that mirrors the gateway session, the
 * message log it maintains, the queued send path, and the permission gates.
 */
class WhatsappTransportTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-webhook-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'whatsapp.enabled' => true,
            'whatsapp.gateway_url' => 'http://gateway.test',
            'whatsapp.gateway_token' => 'test-gw-token',
            'whatsapp.webhook_secret' => self::SECRET,
        ]);

        User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin']
        );

        $this->seed(RolePermissionSeeder::class);
    }

    private function webhook(string $event, array $data, string $secret = self::SECRET)
    {
        return $this->postJson('/api/wa/webhook', ['event' => $event, 'data' => $data], [
            'x-wa-webhook-secret' => $secret,
        ]);
    }

    // ---- webhook authentication -------------------------------------------

    public function test_webhook_rejects_missing_or_wrong_secret(): void
    {
        $this->postJson('/api/wa/webhook', ['event' => 'connection.update', 'data' => []])
            ->assertUnauthorized();

        $this->webhook('connection.update', [], 'wrong-secret')->assertUnauthorized();

        $this->assertSame(0, WaSession::query()->count());
    }

    // ---- session mirroring ---------------------------------------------------

    public function test_connection_events_mirror_into_the_single_session_row(): void
    {
        $this->webhook('connection.update', ['connection' => 'open', 'phone' => '919812345678'])->assertNoContent();

        $session = WaSession::singleton();
        $this->assertSame(WaSession::STATE_CONNECTED, $session->state);
        $this->assertSame('919812345678', $session->phone);
        $this->assertNotNull($session->last_connected_at);

        $this->webhook('connection.update', ['connection' => 'logged_out', 'logged_out' => true]);
        $session->refresh();
        $this->assertSame(WaSession::STATE_LOGGED_OUT, $session->state);
        $this->assertNull($session->phone);
    }

    // ---- incoming messages ---------------------------------------------------

    public function test_incoming_message_is_logged_and_matched_to_a_lead(): void
    {
        $lead = Lead::factory()->create(['phone' => '98765 43210']);

        $this->webhook('messages.upsert', ['messages' => [[
            'id' => 'IN1',
            'remote_jid' => '919876543210@s.whatsapp.net',
            'from_me' => false,
            'text' => 'Hello from a lead',
            'timestamp' => now()->getTimestampMs(),
            'type' => 'conversation',
        ]]])->assertNoContent();

        $message = WaMessage::query()->where('wa_message_id', 'IN1')->firstOrFail();
        $this->assertSame(WaMessage::DIRECTION_IN, $message->direction);
        $this->assertSame(WaMessage::STATUS_RECEIVED, $message->status);
        $this->assertSame($lead->id, $message->lead_id);
    }

    // ---- outgoing echo claims the queued row ----------------------------------

    public function test_own_message_echo_claims_the_queued_row_instead_of_duplicating(): void
    {
        $queued = WaMessage::create([
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => 'Hi there',
            'status' => WaMessage::STATUS_QUEUED,
        ]);

        $this->webhook('messages.upsert', ['messages' => [[
            'id' => 'OUT1',
            'remote_jid' => '919876543210@s.whatsapp.net',
            'from_me' => true,
            'text' => 'Hi there',
            'timestamp' => now()->getTimestampMs(),
            'type' => 'conversation',
        ]]]);

        $this->assertSame(1, WaMessage::query()->count());
        $queued->refresh();
        $this->assertSame('OUT1', $queued->wa_message_id);
        $this->assertSame(WaMessage::STATUS_SENT, $queued->status);
        $this->assertNotNull($queued->sent_at);
    }

    // ---- receipts only promote --------------------------------------------------

    public function test_receipts_promote_status_and_never_downgrade(): void
    {
        $message = WaMessage::create([
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => 'x',
            'status' => WaMessage::STATUS_SENT,
            'wa_message_id' => 'OUT2',
        ]);

        $this->webhook('messages.update', ['updates' => [['id' => 'OUT2', 'status' => 'DELIVERY_ACK']]]);
        $this->assertSame(WaMessage::STATUS_DELIVERED, $message->refresh()->status);

        $this->webhook('messages.update', ['updates' => [['id' => 'OUT2', 'status' => 'READ']]]);
        $this->assertSame(WaMessage::STATUS_READ, $message->refresh()->status);

        $this->webhook('messages.update', ['updates' => [['id' => 'OUT2', 'status' => 'SERVER_ACK']]]);
        $this->assertSame(WaMessage::STATUS_READ, $message->refresh()->status);
    }

    public function test_failed_receipt_only_fails_rows_that_never_left(): void
    {
        $lead = Lead::factory()->create();
        $admin = User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail();

        $queued = WaMessage::create([
            'lead_id' => $lead->id,
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => 'x',
            'status' => WaMessage::STATUS_QUEUED,
            'wa_message_id' => 'OUT3',
            'sent_by' => $admin->id,
        ]);

        $this->webhook('messages.update', ['updates' => [['id' => 'OUT3', 'status' => 'FAILED']]]);
        $queued->refresh();
        $this->assertSame(WaMessage::STATUS_FAILED, $queued->status);
        $this->assertNotNull($queued->error);

        $this->assertDatabaseHas('lead_activities', [
            'lead_id' => $lead->id,
            'activity_type' => 'whatsapp_failed',
            'description' => 'Could not deliver: Rejected by WhatsApp.',
        ]);

        // A repeated receipt must not pile up timeline entries.
        $this->webhook('messages.update', ['updates' => [['id' => 'OUT3', 'status' => 'FAILED']]]);
        $this->assertSame(1, LeadActivity::query()->where('activity_type', 'whatsapp_failed')->count());
    }

    // ---- the queued send path ---------------------------------------------------

    public function test_lead_send_endpoint_queues_a_message_and_logs_activity(): void
    {
        Queue::fake();
        $lead = Lead::factory()->create();
        Sanctum::actingAs(User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail());

        $response = $this->postJson("/api/leads/{$lead->id}/whatsapp", [
            'phone' => '+91 98765 43210',
            'body' => 'Quick follow-up',
        ])->assertCreated();

        $row = WaMessage::findOrFail($response->json('data.id'));
        $this->assertSame(WaMessage::STATUS_QUEUED, $row->status);
        $this->assertSame('919876543210', $row->phone);
        $this->assertSame($lead->id, $row->lead_id);

        $this->assertDatabaseHas('lead_activities', [
            'lead_id' => $lead->id,
            'activity_type' => 'whatsapp_sent',
            'description' => 'Quick follow-up',
        ]);

        Queue::assertPushed(SendWhatsappMessage::class, fn ($job) => $job->waMessageId === $row->id);
    }

    public function test_send_endpoint_rejects_a_number_without_country_code(): void
    {
        Queue::fake();
        $lead = Lead::factory()->create();
        Sanctum::actingAs(User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail());

        $this->postJson("/api/leads/{$lead->id}/whatsapp", ['phone' => '12', 'body' => 'hey'])
            ->assertUnprocessable();

        $this->assertSame(0, WaMessage::query()->count());
    }

    public function test_job_delivers_through_the_gateway_and_stores_the_message_id(): void
    {
        Http::fake([
            'gateway.test/send' => Http::response([
                'wa_message_id' => 'SENT1',
                'jid' => '919876543210@s.whatsapp.net',
            ]),
        ]);

        $message = WaMessage::create([
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => 'hello',
            'status' => WaMessage::STATUS_QUEUED,
        ]);

        (new SendWhatsappMessage($message->id))->handle(app(WhatsappGatewayService::class));

        $message->refresh();
        $this->assertSame(WaMessage::STATUS_SENT, $message->status);
        $this->assertSame('SENT1', $message->wa_message_id);
        $this->assertNotNull($message->sent_at);

        Http::assertSent(fn ($request) => $request->url() === 'http://gateway.test/send'
            && $request->hasHeader('x-wa-token', 'test-gw-token'));
    }

    public function test_job_terminal_failure_marks_the_row_failed_and_says_so_on_the_timeline(): void
    {
        $lead = Lead::factory()->create();
        $admin = User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail();

        $message = WaMessage::create([
            'lead_id' => $lead->id,
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => 'hello',
            'status' => WaMessage::STATUS_QUEUED,
            'sent_by' => $admin->id,
        ]);

        $job = new SendWhatsappMessage($message->id);
        $job->failed(new WhatsappGatewayException('WhatsApp is not connected (state: pairing).'));

        $message->refresh();
        $this->assertSame(WaMessage::STATUS_FAILED, $message->status);
        $this->assertStringContainsString('not connected', $message->error);

        $activity = LeadActivity::query()
            ->where('lead_id', $lead->id)
            ->where('activity_type', 'whatsapp_failed')
            ->firstOrFail();
        $this->assertSame($admin->id, $activity->user_id);
        $this->assertStringContainsString('not connected', $activity->description);
    }

    public function test_failure_without_a_lead_records_no_activity(): void
    {
        $message = WaMessage::create([
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => 'hello',
            'status' => WaMessage::STATUS_QUEUED,
        ]);

        (new SendWhatsappMessage($message->id))->failed(new WhatsappGatewayException('gateway offline'));

        $this->assertSame(0, LeadActivity::query()->where('activity_type', 'whatsapp_failed')->count());
    }

    // ---- attachments ---------------------------------------------------------

    public function test_media_send_stores_the_file_privately_and_queues_it(): void
    {
        Storage::fake('local');
        Queue::fake();

        $lead = Lead::factory()->create();
        Sanctum::actingAs(User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail());

        $response = $this->postJson("/api/leads/{$lead->id}/whatsapp/media", [
            'phone' => '+91 98765 43210',
            'caption' => 'Scope sheet attached',
            'file' => UploadedFile::fake()->createWithContent('scope sheet.xlsx', 'PK fake spreadsheet bytes'),
        ])->assertCreated();

        $row = WaMessage::findOrFail($response->json('data.id'));
        $this->assertSame(WaMessage::STATUS_QUEUED, $row->status);
        $this->assertSame('scope sheet.xlsx', $row->media_name);
        $this->assertSame($lead->id, $row->lead_id);
        Storage::disk('local')->assertExists($row->media_path);

        // The timeline names the caption and the file, because "WhatsApp sent"
        // alone would not explain why nothing was typed.
        $this->assertDatabaseHas('lead_activities', [
            'lead_id' => $lead->id,
            'activity_type' => 'whatsapp_sent',
            'description' => 'Scope sheet attached · scope sheet.xlsx',
        ]);

        Queue::assertPushed(SendWhatsappMessage::class, fn ($job) => $job->waMessageId === $row->id);
    }

    public function test_media_send_rejects_a_file_type_whatsapp_should_not_carry(): void
    {
        Storage::fake('local');
        Queue::fake();

        $lead = Lead::factory()->create();
        Sanctum::actingAs(User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail());

        $this->postJson("/api/leads/{$lead->id}/whatsapp/media", [
            'phone' => '9876543210',
            'file' => UploadedFile::fake()->createWithContent('payload.sh', '#!/bin/sh'),
        ])->assertUnprocessable();

        $this->assertSame(0, WaMessage::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_media_send_rejects_a_file_over_the_size_limit(): void
    {
        config(['whatsapp.media_max_kb' => 10]);
        Storage::fake('local');

        $lead = Lead::factory()->create();
        Sanctum::actingAs(User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail());

        $this->postJson("/api/leads/{$lead->id}/whatsapp/media", [
            'phone' => '9876543210',
            'file' => UploadedFile::fake()->createWithContent('big.pdf', str_repeat('a', 20_000)),
        ])->assertStatus(422);

        $this->assertSame(0, WaMessage::query()->count());
    }

    public function test_job_uploads_media_bytes_to_the_gateway(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('wa/1/abc-report.pdf', '%PDF-1.4 body');

        Http::fake([
            'gateway.test/send-media' => Http::response([
                'wa_message_id' => 'M1',
                'jid' => '919876543210@s.whatsapp.net',
            ]),
        ]);

        $message = WaMessage::create([
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => 'Here is the report',
            'media_path' => 'wa/1/abc-report.pdf',
            'media_name' => 'report.pdf',
            'media_mime' => 'application/pdf',
            'media_size' => 15,
            'status' => WaMessage::STATUS_QUEUED,
        ]);

        (new SendWhatsappMessage($message->id))->handle(app(WhatsappGatewayService::class));

        $message->refresh();
        $this->assertSame(WaMessage::STATUS_SENT, $message->status);
        $this->assertSame('M1', $message->wa_message_id);

        Http::assertSent(fn ($request) => $request->url() === 'http://gateway.test/send-media'
            && $request->isMultipart()
            && $request->hasFile('file'));
    }

    public function test_captionless_file_echo_claims_the_queued_media_row(): void
    {
        $queued = WaMessage::create([
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => '',
            'media_path' => 'wa/1/abc.pdf',
            'media_name' => 'abc.pdf',
            'media_mime' => 'application/pdf',
            'status' => WaMessage::STATUS_QUEUED,
        ]);

        $this->webhook('messages.upsert', ['messages' => [[
            'id' => 'MEDIA1',
            'remote_jid' => '919876543210@s.whatsapp.net',
            'from_me' => true,
            'text' => null,
            'timestamp' => now()->getTimestampMs(),
            'type' => 'documentMessage',
        ]]]);

        // Only the CRM uploads files, so this echo is the queued row — not a duplicate.
        $this->assertSame(1, WaMessage::query()->count());
        $this->assertSame('MEDIA1', $queued->refresh()->wa_message_id);
    }

    public function test_attachment_is_served_only_to_people_who_can_view_the_lead(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('wa/9/abc-scope.xlsx', 'PK fake');

        $lead = Lead::factory()->create();
        $message = WaMessage::create([
            'lead_id' => $lead->id,
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919876543210',
            'body' => '',
            'media_path' => 'wa/9/abc-scope.xlsx',
            'media_name' => 'scope.xlsx',
            'media_mime' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'status' => WaMessage::STATUS_SENT,
        ]);

        $hr = User::factory()->create();
        $hr->assignRbacRole('hr');

        Sanctum::actingAs($hr);
        $this->getJson("/api/wa/messages/{$message->id}/media")->assertForbidden();

        Sanctum::actingAs(User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail());
        // A spreadsheet never previews inline: it leaves as an attachment.
        $this->get("/api/wa/messages/{$message->id}/media")->assertOk()->assertDownload('scope.xlsx');
    }

    // ---- permission gates -------------------------------------------------------

    public function test_sales_roles_pair_their_own_whatsapp(): void
    {
        Http::fake([
            'gateway.test/*' => Http::response(['state' => 'connected', 'phone' => '919812345678',
                'qr_available' => false, 'logged_out' => false, 'daily_sent' => 1, 'daily_cap' => 200]),
        ]);

        $rep = User::factory()->create();
        $rep->assignRbacRole('sales');
        $rep->givePermissionTo('whatsapp.view', 'whatsapp.send');

        Sanctum::actingAs($rep);
        $this->getJson('/api/wa/status')->assertOk()->assertJsonPath('data.connected', true);
        // Each person links their own WhatsApp account, so pairing is not admin-only.
        $this->assertNotSame(403, $this->getJson('/api/wa/qr')->getStatusCode());
        $this->assertNotSame(403, $this->postJson('/api/wa/logout')->getStatusCode());
    }

    public function test_users_without_whatsapp_permission_cannot_reach_the_api(): void
    {
        $hr = User::factory()->create();
        $hr->assignRbacRole('hr');

        Sanctum::actingAs($hr);
        $this->getJson('/api/wa/status')->assertForbidden();
    }

    public function test_gateway_offline_status_falls_back_to_the_mirrored_session(): void
    {
        $this->webhook('connection.update', ['connection' => 'open', 'phone' => '919812345678']);

        Http::fake(['gateway.test/status' => Http::response(null, 500)]);

        Sanctum::actingAs(User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail());
        $this->getJson('/api/wa/status')
            ->assertOk()
            ->assertJsonPath('data.gateway_online', false)
            ->assertJsonPath('data.state', WaSession::STATE_CONNECTED);
    }

    public function test_conversation_endpoint_returns_thread_oldest_first(): void
    {
        $lead = Lead::factory()->create();
        $admin = User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail();
        WaMessage::create(['lead_id' => $lead->id, 'direction' => 'out', 'phone' => '919876543210', 'body' => 'first', 'status' => 'sent', 'sent_by' => $admin->id]);
        WaMessage::create([
            'lead_id' => $lead->id, 'direction' => 'out', 'phone' => '919876543210', 'body' => 'screenshot of the quote',
            'status' => 'received', 'media_path' => 'wa/1/x.png', 'media_name' => 'shot.png',
            'media_mime' => 'image/png', 'media_size' => 2048, 'sent_by' => $admin->id,
        ]);

        Sanctum::actingAs(User::where('email', RolePermissionSeeder::ADMIN_EMAILS[0])->firstOrFail());

        $this->getJson("/api/leads/{$lead->id}/whatsapp/messages")
            ->assertOk()
            ->assertJsonPath('data.0.body', 'first')
            ->assertJsonPath('data.0.media', null)
            ->assertJsonPath('data.1.media.name', 'shot.png')
            ->assertJsonPath('data.1.media.mime', 'image/png')
            ->assertJsonPath('data.1.media.size', 2048);
    }

    // ---- phone normalization -----------------------------------------------------

    public function test_normalization_matches_the_gateway_rules(): void
    {
        $this->assertSame('919876543210', \App\Support\WaPhone::normalize('+91 98765-43210'));
        $this->assertSame('919876543210', \App\Support\WaPhone::normalize('9876543210'));
        $this->assertSame('919876543210', \App\Support\WaPhone::normalize('09876543210'));
        $this->assertNull(\App\Support\WaPhone::normalize('123456'));
    }
}
