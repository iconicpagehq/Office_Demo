<?php

namespace Tests\Feature\AppApi;

use App\Models\Lead;
use App\Models\MarketingTemplate;
use App\Models\Task;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\ClientPortal\ClientPortalTestCase;

/**
 * The admin app's Lead, WhatsApp, Email Marketing, Task Pool and Invoice routes.
 */
class AdminModulesApiTest extends ClientPortalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Http::fake(['*' => Http::response([], 503)]);
    }

    public function test_every_admin_read_endpoint_answers_in_the_app_envelope(): void
    {
        Sanctum::actingAs($this->admin());

        foreach ([
            'team', 'task-pool', 'task-pool?tab=team',
            'followups', 'leads/trash', 'lead-segments', 'lead-segments/fields',
            'wa/dashboard', 'wa/status', 'wa/connection-logs', 'wa/conversations', 'wa/followups',
            'wa/tags', 'wa/contacts', 'wa/quick-replies', 'wa/templates', 'wa/campaigns',
            'marketing/dashboard', 'marketing/reports', 'marketing/templates', 'marketing/templates/form-data',
            'marketing/campaigns', 'marketing/campaigns/quick', 'marketing/campaigns/form-data',
            'marketing/suppressions', 'marketing/lead-email/templates',
            'recurring-invoices', 'recurring-invoices/form-data',
        ] as $path) {
            $response = $this->get('/api/v1/admin/'.$path);

            $this->assertSame(200, $response->status(), $path.' => '.substr((string) $response->getContent(), 0, 600));
            $this->assertTrue($response->json('success'), $path);
            $this->assertArrayHasKey('data', $response->json(), $path);
        }
    }

    public function test_the_new_routes_are_closed_to_everyone_but_admins(): void
    {
        Sanctum::actingAs(User::factory()->create());

        foreach (['team', 'wa/conversations', 'marketing/campaigns', 'task-pool'] as $path) {
            $this->getJson('/api/v1/admin/'.$path)->assertStatus(403);
        }
    }

    public function test_paginated_lists_use_the_items_and_pagination_shape(): void
    {
        Sanctum::actingAs($this->admin());

        foreach (['marketing/campaigns', 'marketing/suppressions', 'leads/trash', 'team'] as $path) {
            $this->getJson('/api/v1/admin/'.$path)->assertOk()
                ->assertJsonStructure(['data' => ['items', 'pagination' => ['current_page', 'total', 'has_more']]]);
        }
    }

    public function test_team_view_counts_each_members_tasks(): void
    {
        $admin = $this->admin();
        $member = User::factory()->create(['name' => 'Asha Member']);
        Sanctum::actingAs($admin);

        $this->postJson('/api/v1/admin/tasks', ['title' => 'Write copy', 'assigned_to' => $member->id])->assertCreated();

        $this->getJson('/api/v1/admin/team?search=Asha')->assertOk()
            ->assertJsonPath('data.items.0.tasks.active', 1);

        $this->getJson("/api/v1/admin/team/{$member->id}/tasks")->assertOk()
            ->assertJsonPath('data.member.id', $member->id)
            ->assertJsonPath('data.items.0.title', 'Write copy');

        $task = Task::firstOrFail();

        $this->postJson("/api/v1/admin/tasks/{$task->id}/escalate", ['reason' => 'Client is waiting'])->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_marketing_template_and_campaign_lifecycle(): void
    {
        config(['marketing.enabled' => true]);
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/v1/admin/marketing/templates', [])->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonStructure(['errors' => ['name', 'subject', 'html_body']]);

        $id = $this->postJson('/api/v1/admin/marketing/templates', [
            'name' => 'Diwali offer',
            'subject' => 'A festive offer',
            'html_body' => '<p>Hello</p>',
        ])->assertOk()->json('data.template.id');

        $this->getJson("/api/v1/admin/marketing/templates/{$id}")->assertOk()
            ->assertJsonPath('data.template.subject', 'A festive offer');

        Lead::factory()->create(['status' => 'new', 'email' => 'lead@example.com']);

        $campaignId = $this->postJson('/api/v1/admin/marketing/campaigns', [
            'name' => 'Festive',
            'marketing_template_id' => $id,
            'filters' => ['status' => 'new'],
            'action' => 'draft',
        ])->assertOk()->assertJsonMissingPath('data.redirect')->json('data.campaign.id');

        $this->getJson("/api/v1/admin/marketing/campaigns/{$campaignId}")->assertOk()
            ->assertJsonStructure(['data' => ['campaign', 'recipients' => ['items', 'pagination']]]);

        $this->getJson("/api/v1/admin/marketing/campaigns/{$campaignId}/progress")->assertOk()
            ->assertJsonPath('data.status', 'draft');

        $this->postJson("/api/v1/admin/marketing/campaigns/{$campaignId}/resume")->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'That campaign is not paused.');

        $this->deleteJson("/api/v1/admin/marketing/campaigns/{$campaignId}")->assertOk();

        $this->assertSame(1, MarketingTemplate::count());
    }

    public function test_whatsapp_tags_templates_and_suppressions_can_be_written(): void
    {
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/v1/admin/wa/tags', ['name' => 'Hot'])->assertCreated()
            ->assertJsonPath('data.name', 'Hot');

        $this->postJson('/api/v1/admin/wa/templates', ['name' => 'Greeting', 'body' => 'Hello there'])->assertCreated()
            ->assertJsonPath('data.body', 'Hello there');

        $this->postJson('/api/v1/admin/marketing/suppressions', ['email' => 'stop@example.com'])->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_lead_reassign_and_trash_restore(): void
    {
        $admin = $this->admin();
        $lead = Lead::factory()->create();
        Sanctum::actingAs($admin);

        $this->deleteJson("/api/v1/admin/leads/{$lead->id}")->assertOk();
        $this->getJson('/api/v1/admin/leads/trash')->assertOk()->assertJsonPath('data.items.0.id', $lead->id);
        $this->postJson("/api/v1/admin/leads/{$lead->id}/restore")->assertOk()->assertJsonPath('success', true);
        $this->assertNotSoftDeleted($lead);
    }

    public function test_whatsapp_conversation_task_files_and_recurring_invoice(): void
    {
        \Illuminate\Support\Facades\Queue::fake();
        \Illuminate\Support\Facades\Storage::fake('local');
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $lead = Lead::factory()->create(['phone' => '+91 98765 43210']);
        $this->postJson("/api/v1/admin/leads/{$lead->id}/whatsapp", ['phone' => '919876543210', 'body' => 'Hi'])
            ->assertSuccessful()->assertJsonPath('success', true);
        $this->getJson("/api/v1/admin/leads/{$lead->id}/whatsapp/messages")->assertOk();

        $chat = $this->getJson('/api/v1/admin/wa/conversations')->assertOk()->json('data.conversations.0.id');
        $this->assertNotNull($chat);
        $this->getJson("/api/v1/admin/wa/conversations/{$chat}")->assertOk()
            ->assertJsonStructure(['data' => ['conversation', 'messages', 'notes', 'quick_replies']]);
        $this->postJson("/api/v1/admin/wa/conversations/{$chat}/messages", ['body' => 'Following up'])->assertCreated();
        $this->postJson("/api/v1/admin/wa/conversations/{$chat}/notes", ['body' => 'Call Monday'])->assertSuccessful();
        $this->patchJson("/api/v1/admin/wa/conversations/{$chat}", ['status' => 'pending'])->assertOk()
            ->assertJsonPath('data.status', 'pending');

        $this->getJson('/api/v1/admin/task-pool?tab=my')->assertOk()
            ->assertJsonStructure(['data' => ['tasks' => ['items', 'pagination'], 'counters']]);

        $task = $this->postJson('/api/v1/admin/tasks', ['title' => 'Files', 'assigned_to' => User::factory()->create()->id])
            ->assertCreated()->json('data.id');
        $this->post("/api/v1/admin/tasks/{$task}/attachments", [
            'file' => \Illuminate\Http\UploadedFile::fake()->create('brief.pdf', 10, 'application/pdf'),
        ])->assertOk()->assertJsonPath('success', true);
        $file = \App\Models\TaskAttachment::firstOrFail()->id;
        $this->get("/api/v1/admin/tasks/{$task}/attachments/{$file}")->assertOk()->assertDownload('brief.pdf');
        $this->deleteJson("/api/v1/admin/tasks/{$task}/attachments/{$file}")->assertOk();

        $helper = User::factory()->create();
        $this->postJson("/api/v1/admin/tasks/{$task}/collaborators", ['user_id' => $helper->id])->assertOk();
        $this->getJson("/api/v1/admin/tasks/{$task}")->assertOk()->assertJsonPath('data.collaborators.0.id', $helper->id);
        $this->deleteJson("/api/v1/admin/tasks/{$task}/collaborators/{$helper->id}")->assertOk();

        $customer = $this->customer();
        $template = $this->postJson('/api/v1/admin/recurring-invoices', [
            'name' => 'Retainer', 'customer_id' => $customer->id, 'frequency' => 'monthly',
            'start_date' => now()->toDateString(),
            'items' => [['description' => 'Retainer', 'quantity' => 1, 'unit_price' => 1000]],
        ]);
        $this->assertSame(true, $template->json('success'), (string) $template->getContent());
        $this->getJson('/api/v1/admin/recurring-invoices')->assertOk();
    }
}
