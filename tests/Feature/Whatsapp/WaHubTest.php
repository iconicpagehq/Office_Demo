<?php

namespace Tests\Feature\Whatsapp;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\User;
use App\Models\WaCampaign;
use App\Models\WaCampaignRecipient;
use App\Models\WaChatTag;
use App\Models\WaContact;
use App\Models\WaConversation;
use App\Models\WaMessage;
use App\Models\WaTemplate;
use App\Notifications\WaHubNotification;
use App\Services\WaConversationService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification as NotificationFacade;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * The hub itself: who may see which chat, what the composer is allowed to write,
 * and whether the numbers on the dashboard can be tied back to rows.
 *
 * Everything here starts from the webhook rather than from model factories,
 * because the conversation rows the hub reads are created by the inbound path in
 * production — a test that inserted them by hand would not notice if that path
 * stopped creating them.
 */
class WaHubTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'test-webhook-secret';

    private User $admin;

    private User $manager;

    private User $rep;

    private User $otherRep;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'whatsapp.enabled' => true,
            'whatsapp.gateway_url' => 'http://gateway.test',
            'whatsapp.gateway_token' => 'test-gw-token',
            'whatsapp.webhook_secret' => self::SECRET,
        ]);

        // The seeder assigns roles to an existing admin and refuses to invent the
        // user, so the row has to be there before it runs.
        $this->admin = User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin']
        );

        $this->seed(RolePermissionSeeder::class);

        $this->manager = $this->makeUser('manager@iconicpages.com', 'Sales Manager', 'sales_manager', 'sales');
        $this->rep = $this->makeUser('rep@iconicpages.com', 'Ravi Rep', 'sales', 'sales');
        $this->otherRep = $this->makeUser('other@iconicpages.com', 'Anil Rep', 'sales', 'sales');
    }

    private function makeUser(string $email, string $name, string $role, string $department): User
    {
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'password' => bcrypt('password'),
            'role' => $role,
            'department' => $department,
            'is_active' => true,
        ]);

        $user->syncRoles([$role]);

        return $user;
    }

    /**
     * A lead owned by one person, so the hub's visibility rules have something to
     * sort by. `email` is NOT NULL on the table even though WhatsApp only ever
     * needs the phone.
     */
    private function lead(string $name, string $phone, User $owner): Lead
    {
        return Lead::create([
            'name' => $name,
            'email' => strtolower(str_replace(' ', '-', $name)).'@example.test',
            'phone' => $phone,
            'status' => 'new',
            'created_by' => $owner->id,
            'assigned_to' => $owner->id,
        ]);
    }

    private function webhook(string $event, array $data)
    {
        return $this->postJson('/api/wa/webhook', ['event' => $event, 'data' => $data], [
            'x-wa-webhook-secret' => self::SECRET,
        ]);
    }

    /**
     * The gateway's own slimmed upsert item, mirroring `slimUpsert` in
     * wa-gateway/src/session.js. Raw Baileys protobufs never cross the wire, so a
     * test that posts them would be driving a payload shape production cannot send.
     *
     * @return array{messages: list<array<string, mixed>>}
     */
    private function inbound(string $phone, string $body, string $id, ?string $pushName = null, ?User $owner = null): array
    {
        return [
            // Which person's WhatsApp the message arrived on.
            'session_key' => 'user_'.($owner ?? $this->rep)->id,
            'messages' => [[
                'id' => $id,
                'remote_jid' => $phone.'@s.whatsapp.net',
                'from_me' => false,
                'push_name' => $pushName,
                'timestamp' => now()->timestamp * 1000,
                'text' => $body,
                'type' => 'conversation',
            ]],
        ];
    }

    /**
     * Drive one inbound message through the real webhook, onto `$owner`'s
     * WhatsApp. The number is saved as a lead first when nobody has it yet,
     * because the hub ignores numbers that are neither a lead nor a customer.
     *
     * @return object{contact: WaContact, conversation: WaConversation, message: WaMessage}
     */
    private function receive(string $phone, string $body, ?string $pushName = null, ?User $owner = null): object
    {
        $owner ??= $this->rep;

        if (! Lead::query()->where('phone', $phone)->exists() && ! Customer::query()->where('phone', $phone)->exists()) {
            $this->lead('Lead '.$phone, $phone, $owner);
        }

        $id = 'IN'.strtoupper(substr(md5($phone.$body.microtime()), 0, 12));

        $this->webhook('messages.upsert', $this->inbound($phone, $body, $id, $pushName, $owner))->assertStatus(204);

        $conversation = WaConversation::query()->where('phone', ltrim($phone, '+'))->firstOrFail();

        return (object) [
            'contact' => $conversation->contact,
            'conversation' => $conversation,
            'message' => WaMessage::query()->where('wa_message_id', $id)->firstOrFail(),
        ];
    }

    // ---- inbox visibility --------------------------------------------------

    public function test_inbox_lists_only_chats_the_caller_may_work(): void
    {
        $mine = $this->receive('919800000001', 'Hi, I want a quote')->conversation;
        $theirs = $this->receive('919800000002', 'Nobody has answered me', owner: $this->otherRep)->conversation;

        // Everyone works their own WhatsApp account, managers included.
        foreach ([[$this->rep, [$mine->id]], [$this->otherRep, [$theirs->id]], [$this->manager, []]] as [$user, $expected]) {
            Sanctum::actingAs($user);
            $this->assertSame($expected, $this->getJson('/api/wa/conversations')->assertOk()->json('data.conversations.*.id'));
        }
    }

    public function test_a_hidden_thread_cannot_be_opened_by_url(): void
    {
        $conversation = $this->receive('919800000003', 'Private conversation')->conversation;
        $conversation->forceFill(['assignee_id' => $this->rep->id])->save();

        Sanctum::actingAs($this->otherRep);
        $this->getJson('/api/wa/conversations/'.$conversation->id)->assertForbidden();

        Sanctum::actingAs($this->rep);
        $this->getJson('/api/wa/conversations/'.$conversation->id)
            ->assertOk()
            ->assertJsonPath('data.conversation.id', $conversation->id);
    }

    public function test_two_webhooks_for_one_message_do_not_create_two_threads(): void
    {
        $first = $this->receive('919800000004', 'Duplicate me');

        $this->webhook('messages.upsert', $this->inbound(
            '919800000004',
            'Duplicate me',
            $first->message->wa_message_id,
        ))->assertStatus(204);

        $this->assertSame(1, WaConversation::query()->where('phone', '919800000004')->count());
        $this->assertSame(1, WaMessage::query()->where('wa_message_id', $first->message->wa_message_id)->count());
    }

    // ---- composer ----------------------------------------------------------

    public function test_reply_from_the_inbox_queues_and_advances_the_thread(): void
    {
        Queue::fake();
        $thread = $this->receive('919800000005', 'Any update?', 'Customer')->conversation;

        Sanctum::actingAs($this->rep);
        $response = $this->postJson('/api/wa/conversations/'.$thread->id.'/messages', [
            'body' => 'Yes — the proposal is ready.',
        ])->assertCreated();

        $id = $response->json('data.message.id');
        $message = WaMessage::findOrFail($id);

        $this->assertSame(WaMessage::STATUS_QUEUED, $message->status);
        $this->assertSame(WaMessage::DIRECTION_OUT, $message->direction);
        $this->assertSame($thread->id, (int) $message->conversation_id);
        Queue::assertPushed(\App\Jobs\SendWhatsappMessage::class);

        $thread->refresh();
        $this->assertSame('Yes — the proposal is ready.', $thread->last_message_body);
        $this->assertSame(WaMessage::DIRECTION_OUT, $thread->last_message_direction);
        $this->assertNotNull($thread->first_outbound_at);
    }

    public function test_an_error_does_not_delete_the_message_anyone_typed(): void
    {
        Queue::fake();
        $thread = $this->receive('919800000006', 'Reply please')->conversation;

        Sanctum::actingAs($this->rep);
        $id = $this->postJson('/api/wa/conversations/'.$thread->id.'/messages', ['body' => 'Sent from the hub.'])
            ->assertCreated()->json('data.message.id');

        // The send fails at the gateway later; the row and its text survive.
        $message = WaMessage::findOrFail($id);
        $message->forceFill(['status' => WaMessage::STATUS_FAILED, 'error' => 'Gateway timeout'])->save();

        $detail = $this->getJson('/api/wa/conversations/'.$thread->id)->assertOk()->json('data.messages');
        $row = collect($detail)->firstWhere('id', $message->id);

        $this->assertSame(WaMessage::STATUS_FAILED, $row['status']);
        $this->assertSame('Sent from the hub.', $row['body']);
        $this->assertTrue($row['can_retry']);
    }

    public function test_only_a_failed_outbound_message_can_be_retried(): void
    {
        Queue::fake();
        $thread = $this->receive('919800000007', 'Retry test')->conversation;

        Sanctum::actingAs($this->rep);
        $sent = $this->postJson('/api/wa/conversations/'.$thread->id.'/messages', ['body' => 'Attempt one.'])
            ->assertCreated()->json('data.message.id');

        // Still queued: it has not failed, so a retry would double-send.
        $this->postJson('/api/wa/messages/'.$sent.'/retry')->assertStatus(422);

        WaMessage::findOrFail($sent)->forceFill(['status' => WaMessage::STATUS_FAILED, 'error' => 'Nope'])->save();
        $this->postJson('/api/wa/messages/'.$sent.'/retry')->assertOk();

        $this->assertSame(WaMessage::STATUS_QUEUED, WaMessage::findOrFail($sent)->fresh()->status);
    }

    public function test_a_message_from_another_thread_cannot_be_retried_through_this_one(): void
    {
        Queue::fake();
        $a = $this->receive('919800000008', 'Thread A', owner: $this->manager)->conversation;
        $b = $this->receive('919800000009', 'Thread B', owner: $this->manager)->conversation;

        Sanctum::actingAs($this->manager);
        $id = $this->postJson('/api/wa/conversations/'.$a->id.'/messages', ['body' => 'Mine.'])->json('data.message.id');
        WaMessage::findOrFail($id)->forceFill(['status' => WaMessage::STATUS_FAILED])->save();

        // The retry route only takes the message id, and the policy decides. A
        // retried send stays on the thread it came from and leaves B untouched.
        $beforeB = WaMessage::query()->where('conversation_id', $b->id)->count();
        $this->postJson('/api/wa/messages/'.$id.'/retry')->assertOk();

        $this->assertSame($a->id, (int) WaMessage::findOrFail($id)->conversation_id);
        $this->assertSame($beforeB, WaMessage::query()->where('conversation_id', $b->id)->count());
    }

    // ---- drafts, assignment, housekeeping ----------------------------------

    public function test_a_draft_survives_a_page_change_and_clears_on_send(): void
    {
        Queue::fake();
        $thread = $this->receive('919800000010', 'Draft test')->conversation;

        Sanctum::actingAs($this->rep);
        $this->patchJson('/api/wa/conversations/'.$thread->id, ['draft' => 'Typing this before lunch'])->assertOk();
        $this->assertSame('Typing this before lunch', $thread->fresh()->draft);

        $this->postJson('/api/wa/conversations/'.$thread->id.'/messages', ['body' => 'Sent it.'])->assertCreated();
        $this->assertNull($thread->fresh()->draft);
    }

    public function test_assigning_a_chat_notifies_the_new_owner(): void
    {
        NotificationFacade::fake();
        $thread = $this->receive('919800000011', 'Who handles this?', owner: $this->manager)->conversation;

        Sanctum::actingAs($this->manager);
        $this->patchJson('/api/wa/conversations/'.$thread->id, ['assignee_id' => $this->rep->id])->assertOk();

        NotificationFacade::assertSentTo(
            $this->rep,
            WaHubNotification::class,
            fn (WaHubNotification $notification) => $notification->toArray($this->rep)['type'] === WaHubNotification::CHAT_REASSIGNED
        );

        $this->assertSame($this->rep->id, $thread->fresh()->assignee_id);
    }

    public function test_an_employee_cannot_reassign_a_chat(): void
    {
        $thread = $this->receive('919800000012', 'Not my call')->conversation;
        $thread->forceFill(['assignee_id' => $this->rep->id])->save();

        Sanctum::actingAs($this->rep);
        $this->patchJson('/api/wa/conversations/'.$thread->id, ['assignee_id' => $this->otherRep->id])
            ->assertForbidden();

        $this->assertSame($this->rep->id, $thread->fresh()->assignee_id);
    }

    public function test_internal_notes_never_appear_as_whatsapp_messages(): void
    {
        Queue::fake();
        $thread = $this->receive('919800000013', 'Note target')->conversation;

        Sanctum::actingAs($this->rep);
        $this->postJson('/api/wa/conversations/'.$thread->id.'/notes', ['body' => 'Customer prefers a call after 6pm.'])
            ->assertCreated();

        $this->assertSame(1, $thread->notes()->count());
        // The note is a note. The one message row on this thread is the customer's
        // inbound line — writing an internal memo must not put a bubble in the chat.
        $this->assertSame(1, WaMessage::query()->where('conversation_id', $thread->id)->count());
        $this->assertSame(WaMessage::DIRECTION_IN, WaMessage::query()->where('conversation_id', $thread->id)->value('direction'));

        $detail = $this->getJson('/api/wa/conversations/'.$thread->id)->assertOk()->json();
        $this->assertSame('Customer prefers a call after 6pm.', $detail['data']['notes'][0]['body']);
        $this->assertSame('Ravi Rep', $detail['data']['notes'][0]['author']);
    }

    public function test_the_tag_vocabulary_is_shared_and_manager_only_to_extend(): void
    {
        $thread = $this->receive('919800000014', 'Tag me')->conversation;

        Sanctum::actingAs($this->rep);
        $this->postJson('/api/wa/tags', ['name' => 'waiting on quote', 'color' => 'amber'])->assertForbidden();

        Sanctum::actingAs($this->manager);
        $tagId = $this->postJson('/api/wa/tags', ['name' => '  waiting   on quote  ', 'color' => 'amber'])
            ->assertCreated()->json('data.id');

        // Normalised, so the inbox gets one filter rather than three spellings.
        $this->assertSame('waiting on quote', WaChatTag::query()->findOrFail($tagId)->name);

        Sanctum::actingAs($this->rep);
        $this->postJson('/api/wa/conversations/'.$thread->id.'/tags', ['tag_id' => $tagId])->assertOk();
        $this->assertContains($tagId, $thread->fresh()->tags->pluck('id')->all());

        $this->deleteJson('/api/wa/conversations/'.$thread->id.'/tags/'.$tagId)->assertOk();
        $this->assertCount(0, $thread->fresh()->tags);
    }

    // ---- quick replies -----------------------------------------------------

    public function test_shortcut_palette_lists_only_active_snippets_with_a_shortcut(): void
    {
        WaTemplate::create(['name' => 'Intro', 'body' => 'Hi {{name}}', 'shortcut' => 'hello', 'is_active' => true, 'created_by' => $this->manager->id]);
        WaTemplate::create(['name' => 'Pricing', 'body' => 'Our pricing', 'shortcut' => 'oldprice', 'is_active' => false, 'created_by' => $this->manager->id]);
        WaTemplate::create(['name' => 'No shortcut', 'body' => 'Plain', 'is_active' => true, 'created_by' => $this->manager->id]);

        Sanctum::actingAs($this->rep);
        $shortcuts = $this->getJson('/api/wa/quick-replies')->assertOk()->json('data.*.shortcut');

        $this->assertContains('hello', $shortcuts);
        $this->assertNotContains('oldprice', $shortcuts);
        $this->assertNotContains(null, $shortcuts);
    }

    public function test_preview_reports_the_fields_a_lead_cannot_fill(): void
    {
        $lead = $this->lead('Known Name', '919800000020', $this->rep);
        $template = WaTemplate::create([
            'name' => 'Proposal',
            'body' => 'Hi {{name}}, for {{company}} this is {{employee_name}}.',
            'is_active' => true,
            'created_by' => $this->manager->id,
        ]);

        Sanctum::actingAs($this->rep);
        $preview = $this->getJson('/api/wa/templates/'.$template->id.'/preview?lead_id='.$lead->id)
            ->assertOk()->json('data');

        $this->assertStringContainsString('Hi Known Name', $preview['body']);
        $this->assertContains('company', $preview['unresolved']);
    }

    public function test_a_snippet_with_unfilled_placeholders_is_not_sent(): void
    {
        Queue::fake();
        $thread = $this->receive('919800000021', 'Send me the template')->conversation;
        $thread->forceFill(['lead_id' => $this->lead('No Company', '919800000021', $this->rep)->id])->save();

        $template = WaTemplate::create([
            'name' => 'Needs company',
            'body' => 'Quote for {{company}}',
            'is_active' => true,
            'created_by' => $this->manager->id,
        ]);

        Sanctum::actingAs($this->rep);
        $this->postJson('/api/wa/conversations/'.$thread->id.'/messages', ['template_id' => $template->id])
            ->assertStatus(422)
            ->assertJsonFragment(['unresolved' => ['company']]);

        Queue::assertNotPushed(\App\Jobs\SendWhatsappMessage::class);
    }

    public function test_two_snippets_cannot_share_one_shortcut(): void
    {
        WaTemplate::create(['name' => 'A', 'body' => 'First', 'shortcut' => 'callback', 'is_active' => true, 'created_by' => $this->manager->id]);

        Sanctum::actingAs($this->manager);
        $this->postJson('/api/wa/templates', ['name' => 'B', 'body' => 'Second', 'shortcut' => '/callback'])
            ->assertStatus(422);

        $this->assertSame(1, WaTemplate::query()->where('shortcut', 'callback')->count());
    }

    // ---- follow-ups --------------------------------------------------------

    public function test_followup_needs_a_linked_lead_instead_of_inventing_one(): void
    {
        Customer::factory()->create(['phone' => '919800000022']);
        $thread = $this->receive('919800000022', 'Call me tomorrow')->conversation;

        Sanctum::actingAs($this->rep);
        $this->postJson('/api/wa/conversations/'.$thread->id.'/followups', [
            'followup_date' => now()->addDay()->toDateTimeString(),
            'followup_type' => 'whatsapp',
        ])->assertStatus(422)->assertJsonFragment([
            'message' => 'Link this chat to a lead first — a follow-up has to sit on a person, not on a phone number.',
        ]);

        $this->assertNull($thread->lead_id);
        $this->assertSame(0, Lead::query()->where('phone', '919800000022')->count());
    }

    public function test_followup_on_a_linked_thread_lands_on_the_shared_list(): void
    {
        $lead = $this->lead('Followup Lead', '919800000023', $this->rep);
        $thread = $this->receive('919800000023', 'Ring me at five')->conversation;
        app(WaConversationService::class)->linkLead($thread, $lead);

        Sanctum::actingAs($this->rep);
        $id = $this->postJson('/api/wa/conversations/'.$thread->id.'/followups', [
            'followup_date' => now()->subHour()->toDateTimeString(),
            'followup_type' => 'whatsapp',
            'description' => 'Quote discussion',
        ])->assertCreated()->json('data.id');

        // The overdue count on the hub and the follow-up list agree, because they
        // read the same table.
        $row = $this->getJson('/api/wa/followups?window=overdue')->assertOk()->json('data.followups.0');
        $this->assertSame($id, $row['id']);
        $this->assertTrue($row['overdue']);
        $this->assertSame($thread->id, $row['conversation_id']);
        $this->assertGreaterThanOrEqual(1, $this->getJson('/api/wa/followups')->assertOk()->json('data.counts.overdue'));
    }

    // ---- campaigns ---------------------------------------------------------

    public function test_an_opted_out_number_is_skipped_and_the_reason_is_reported(): void
    {
        Queue::fake();
        $lead = $this->lead('Stopper', '919800000030', $this->manager);
        $contact = WaContact::resolve('919800000030', ['push_name' => 'Stopper']);
        $contact->noteOptOut('stop');

        $template = WaTemplate::create(['name' => 'Offer', 'body' => 'Hello {{name}}', 'is_active' => true, 'created_by' => $this->manager->id]);

        Sanctum::actingAs($this->manager);
        $preview = $this->postJson('/api/wa/campaigns/preview', [
            'audience' => ['lead_ids' => [$lead->id]],
        ])->assertOk()->json('data');

        $this->assertSame(1, $preview['matched']);
        $this->assertSame(0, $preview['reachable']);
        $this->assertSame(1, $preview['opted_out']);

        $campaign = $this->postJson('/api/wa/campaigns', [
            'name' => 'November offer',
            'wa_template_id' => $template->id,
            'audience' => ['lead_ids' => [$lead->id]],
        ])->assertCreated();

        $id = $campaign->json('data.id');
        $this->postJson('/api/wa/campaigns/'.$id.'/start')
            ->assertStatus(422)
            ->assertJsonFragment(['message' => 'Nobody in that audience can be messaged — everyone is opted out, suppressed, or has no usable number.']);

        Queue::assertNotPushed(\App\Jobs\SendWhatsappMessage::class);
        $this->assertSame(1, WaCampaignRecipient::query()->where('wa_campaign_id', $id)->where('status', WaCampaignRecipient::STATUS_SKIPPED)->count());
    }

    public function test_a_running_campaign_can_be_paused_and_resumed_without_losing_rows(): void
    {
        Queue::fake();
        $lead = $this->lead('Reachable', '919800000031', $this->manager);
        $template = WaTemplate::create(['name' => 'Hello', 'body' => 'Hi {{name}}', 'is_active' => true, 'created_by' => $this->manager->id]);

        Sanctum::actingAs($this->manager);
        $id = $this->postJson('/api/wa/campaigns', [
            'name' => 'Paced run',
            'wa_template_id' => $template->id,
            'audience' => ['lead_ids' => [$lead->id]],
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/wa/campaigns/'.$id.'/start')->assertOk();
        $this->assertSame(WaCampaign::STATUS_RUNNING, WaCampaign::findOrFail($id)->fresh()->status);
        $this->assertSame(1, WaCampaignRecipient::query()->where('wa_campaign_id', $id)->pending()->count());

        // The pause button stops the next tick, not the queue that already left.
        $this->postJson('/api/wa/campaigns/'.$id.'/pause')->assertOk();
        $this->assertSame(WaCampaign::STATUS_PAUSED, WaCampaign::findOrFail($id)->fresh()->status);
        $this->assertDatabaseHas('wa_campaigns', ['id' => $id, 'paused_by' => $this->manager->id]);

        $this->postJson('/api/wa/campaigns/'.$id.'/resume')->assertOk();
        $this->assertSame(1, WaCampaignRecipient::query()->where('wa_campaign_id', $id)->pending()->count());

        $this->postJson('/api/wa/campaigns/'.$id.'/cancel')->assertOk();
        $this->assertSame(0, WaCampaignRecipient::query()->where('wa_campaign_id', $id)->pending()->count());
        $this->assertSame(1, WaCampaignRecipient::query()->where('wa_campaign_id', $id)->where('status', WaCampaignRecipient::STATUS_CANCELLED)->count());
    }

    public function test_a_campaign_that_sent_cannot_be_deleted_or_reworded(): void
    {
        Queue::fake();
        $lead = $this->lead('Already sent', '919800000032', $this->manager);
        $template = WaTemplate::create(['name' => 'Original', 'body' => 'Original wording {{name}}', 'is_active' => true, 'created_by' => $this->manager->id]);

        Sanctum::actingAs($this->manager);
        $id = $this->postJson('/api/wa/campaigns', [
            'name' => 'Immutable', 'wa_template_id' => $template->id, 'audience' => ['lead_ids' => [$lead->id]],
        ])->assertCreated()->json('data.id');

        $this->postJson('/api/wa/campaigns/'.$id.'/start')->assertOk();
        WaCampaignRecipient::query()->where('wa_campaign_id', $id)->update(['status' => WaCampaignRecipient::STATUS_SENT]);

        $this->patchJson('/api/wa/campaigns/'.$id, [
            'name' => 'Rewritten', 'wa_template_id' => $template->id, 'audience' => ['lead_ids' => [$lead->id]],
        ])->assertStatus(409);

        $this->deleteJson('/api/wa/campaigns/'.$id)->assertStatus(409);
        $this->assertSame('Immutable', WaCampaign::findOrFail($id)->name);
    }

    public function test_an_employee_cannot_create_or_stop_a_campaign(): void
    {
        $template = WaTemplate::create(['name' => 'Bulk', 'body' => 'Hello', 'is_active' => true, 'created_by' => $this->manager->id]);
        $lead = $this->lead('Broadcast Target', '919800000033', $this->manager);

        Sanctum::actingAs($this->manager);
        $id = $this->postJson('/api/wa/campaigns', [
            'name' => 'Managers run', 'wa_template_id' => $template->id, 'audience' => ['lead_ids' => [$lead->id]],
        ])->assertCreated()->json('data.id');

        Sanctum::actingAs($this->rep);
        $this->postJson('/api/wa/campaigns', [
            'name' => 'Mine', 'wa_template_id' => $template->id, 'audience' => ['lead_ids' => [$lead->id]],
        ])->assertForbidden();
        $this->postJson('/api/wa/campaigns/'.$id.'/pause')->assertForbidden();
        $this->postJson('/api/wa/campaigns/'.$id.'/cancel')->assertForbidden();

        // Reading is allowed: a rep must be able to explain a broadcast to a customer.
        $this->getJson('/api/wa/campaigns')->assertOk();
        $this->assertSame(WaCampaign::STATUS_DRAFT, WaCampaign::findOrFail($id)->fresh()->status);
    }

    // ---- dashboard ---------------------------------------------------------

    public function test_dashboard_is_zero_until_rows_exist(): void
    {
        Sanctum::actingAs($this->manager);
        $data = $this->getJson('/api/wa/dashboard?range=7')->assertOk()->json('data.metrics');

        $this->assertSame(0, $data['threads']['total']);
        $this->assertSame(0, $data['messages']['inbound']);
        $this->assertNull($data['responsiveness']['avg_first_reply_minutes']);
        // The chart still needs an x-axis, so the days are zero-filled — but a
        // zero-filled series must sum to zero, not to something invented.
        $this->assertCount(7, $data['trend']);
        $this->assertSame(0, collect($data['trend'])->sum('inbound'));
        $this->assertSame(0, collect($data['trend'])->sum('outbound'));
        $this->assertSame(now()->toDateString(), collect($data['trend'])->last()['date']);
    }

    public function test_dashboard_numbers_reconcile_against_the_rows(): void
    {
        Queue::fake();

        $two = $this->receive('919800000040', 'First chat', owner: $this->manager);
        $this->receive('919800000041', 'Second chat', owner: $this->manager);

        // Answer one of the two, so responsiveness is measured over a real subset.
        Sanctum::actingAs($this->manager);
        $this->patchJson('/api/wa/conversations/'.$two->conversation->id, ['assignee_id' => $this->rep->id])->assertOk();
        $this->postJson('/api/wa/conversations/'.$two->conversation->id.'/messages', ['body' => 'Answering.'])->assertCreated();

        $data = $this->getJson('/api/wa/dashboard?range=7')->assertOk()->json('data.metrics');

        $this->assertSame(2, $data['threads']['total']);
        $this->assertSame(2, $data['contacts']['new']);
        $this->assertSame(2, $data['messages']['inbound']);
        $this->assertSame(1, $data['messages']['outbound']);
        $this->assertSame(1, $data['messages']['queued']);
        $this->assertSame(0, $data['messages']['delivered'], 'Nothing was acknowledged, so nothing may be shown as delivered.');
        $this->assertSame(1, $data['responsiveness']['chats_answered']);
        $this->assertSame(2, $data['responsiveness']['chats_started']);
        $this->assertSame(50, $data['responsiveness']['answer_rate']);
        $this->assertSame(0, $data['threads']['unassigned']);
        $this->assertCount(7, $data['trend']);
        $this->assertSame(2, collect($data['trend'])->sum('inbound'));
        $this->assertSame(1, collect($data['trend'])->sum('outbound'));
    }

    public function test_dashboard_employee_filter_narrows_to_that_person(): void
    {
        Queue::fake();
        $a = $this->receive('919800000042', 'Ravi handles this', owner: $this->manager)->conversation;
        $b = $this->receive('919800000043', 'Anil handles this', owner: $this->manager)->conversation;
        $a->forceFill(['assignee_id' => $this->rep->id])->save();
        $b->forceFill(['assignee_id' => $this->otherRep->id])->save();

        Sanctum::actingAs($this->manager);
        $this->assertSame(1, $this->getJson('/api/wa/dashboard?employee_id='.$this->rep->id)->assertOk()->json('data.metrics.threads.total'));
        $this->assertSame(1, $this->getJson('/api/wa/dashboard?employee_id='.$this->otherRep->id)->assertOk()->json('data.metrics.threads.total'));
        $this->assertSame(2, $this->getJson('/api/wa/dashboard')->assertOk()->json('data.metrics.threads.total'));
    }

    public function test_dashboard_hides_an_employee_other_peoples_chats(): void
    {
        Queue::fake();
        $mine = $this->receive('919800000044', 'Mine')->conversation;
        $mine->forceFill(['assignee_id' => $this->rep->id])->save();
        $hidden = $this->receive('919800000045', 'Not his', owner: $this->otherRep)->conversation;
        $hidden->forceFill(['assignee_id' => $this->otherRep->id])->save();

        Sanctum::actingAs($this->rep);
        $data = $this->getJson('/api/wa/dashboard')->assertOk()->json('data.metrics');

        $this->assertSame(1, $data['threads']['total']);
        $this->assertNotContains($hidden->id, array_column($this->getJson('/api/wa/conversations')->assertOk()->json('data.conversations'), 'id'));
    }

    // ---- contacts ----------------------------------------------------------

    public function test_linking_a_contact_reuses_the_lead_that_already_exists(): void
    {
        $lead = $this->lead('Already Here', '919800000050', $this->manager);
        $result = $this->receive('919800000050', 'We spoke last month');

        // The inbound path should have matched it without being told.
        $this->assertSame($lead->id, $result->conversation->fresh()->lead_id);
        $this->assertSame(1, Lead::query()->where('phone', '919800000050')->count());
    }

    public function test_opting_a_contact_out_blocks_campaigns_but_not_a_reply(): void
    {
        Queue::fake();
        $thread = $this->receive('919800000051', 'Stop messaging me')->conversation;

        $this->webhook('messages.upsert', $this->inbound(
            '919800000051',
            'STOP',
            'STOP'.substr(md5('stop'), 0, 8),
        ))->assertStatus(204);

        $this->assertTrue($thread->contact->fresh()->isOptedOut());

        // A human answering the person who asked to stop is their own consent.
        Sanctum::actingAs($this->rep);
        $this->postJson('/api/wa/conversations/'.$thread->id.'/messages', ['body' => 'Noted — we will not message again.'])
            ->assertCreated();
    }

    // ---- gates -------------------------------------------------------------

    public function test_every_hub_endpoint_refuses_a_user_without_the_permission(): void
    {
        $hr = $this->makeUser('hr@iconicpages.com', 'HR Person', 'hr', 'hr');
        Sanctum::actingAs($hr);

        foreach ([
            ['get', '/api/wa/dashboard'],
            ['get', '/api/wa/conversations'],
            ['get', '/api/wa/contacts'],
            ['get', '/api/wa/followups'],
            ['get', '/api/wa/campaigns'],
            ['get', '/api/wa/quick-replies'],
            ['get', '/api/wa/connection-logs'],
            ['post', '/api/wa/reconnect'],
        ] as [$verb, $url]) {
            $this->assertSame(403, $this->json($verb, $url)->getStatusCode(), $verb.' '.$url.' should be refused');
        }
    }

    public function test_numbers_that_are_not_a_lead_or_customer_are_ignored(): void
    {
        NotificationFacade::fake();

        // Incoming, then typed on the phone: a personal chat in both directions.
        $this->webhook('messages.upsert', $this->inbound('919800000060', 'Dinner tonight?', 'PERSONAL1'))->assertStatus(204);
        $outgoing = $this->inbound('919800000060', 'Yes, at eight', 'PERSONAL2');
        $outgoing['messages'][0]['from_me'] = true;
        $this->webhook('messages.upsert', $outgoing)->assertStatus(204);

        $this->assertSame(0, WaConversation::query()->count());
        $this->assertSame(0, WaMessage::query()->count());
        NotificationFacade::assertNothingSent();
    }

    // ---- history import ----------------------------------------------------

    public function test_history_written_before_the_hub_is_folded_into_chats(): void
    {
        $lead = $this->lead('Old Thread', '919811111111', $this->rep);

        // Rows exactly as the pre-hub transport wrote them: no conversation_id,
        // no hub snapshot — and therefore invisible to an inbox that lists
        // threads rather than messages.
        $sent = WaMessage::query()->create([
            'lead_id' => $lead->id,
            'direction' => WaMessage::DIRECTION_OUT,
            'phone' => '919811111111',
            'body' => 'Hello from last week',
            'status' => WaMessage::STATUS_SENT,
            'sent_at' => now()->subDays(5),
            'sent_by' => $this->rep->id,
        ]);

        $reply = WaMessage::query()->create([
            'lead_id' => $lead->id,
            'direction' => WaMessage::DIRECTION_IN,
            'phone' => '919811111111',
            'body' => 'Sure, send the price list',
            'status' => WaMessage::STATUS_RECEIVED,
            'created_at' => now()->subDays(4),
        ]);

        $this->assertSame(0, WaConversation::count());

        $this->artisan('wa:backfill-conversations')->assertSuccessful();

        $conversation = WaConversation::query()->where('phone', '919811111111')->firstOrFail();

        $this->assertSame($conversation->id, (int) $sent->fresh()->conversation_id);
        $this->assertSame($conversation->id, (int) $reply->fresh()->conversation_id);
        $this->assertSame('Sure, send the price list', $conversation->last_message_body);
        $this->assertSame(WaMessage::DIRECTION_IN, $conversation->last_message_direction);
        $this->assertTrue(WaContact::query()->where('phone', '919811111111')->exists());

        // The inbox the sales team sees must now list it.
        Sanctum::actingAs($this->rep);
        $listed = array_column($this->getJson('/api/wa/conversations')->assertOk()->json('data.conversations'), 'id');
        $this->assertContains($conversation->id, $listed);

        // Re-running is a no-op: same thread, same unread count.
        $this->artisan('wa:backfill-conversations')->assertSuccessful();
        $this->assertSame(1, WaConversation::query()->where('phone', '919811111111')->count());
        $this->assertSame(1, (int) $conversation->fresh()->unread_count);
    }
}
