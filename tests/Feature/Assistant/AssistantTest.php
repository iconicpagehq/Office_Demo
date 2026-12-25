<?php

namespace Tests\Feature\Assistant;

use App\Models\AssistantConversation;
use App\Models\AssistantToolLog;
use App\Models\Holiday;
use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use App\Services\Assistant\ToolRegistry;
use Carbon\Carbon;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Rbac\RbacTestCase;

class AssistantTest extends RbacTestCase
{
    use FinanceFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
        Http::preventStrayRequests();
        config([
            'services.gemini.key' => 'test-key',
            'services.gemini.model' => 'primary-model',
            'services.gemini.fallback_model' => 'fallback-model',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function says(string $text): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]]];
    }

    private function calls(string $tool, array $args = [], string $id = 'call-1'): array
    {
        return ['candidates' => [['content' => ['role' => 'model', 'parts' => [[
            'functionCall' => ['id' => $id, 'name' => $tool, 'args' => $args ?: new \stdClass()],
            'thoughtSignature' => 'sig-abc',
        ]]]]]];
    }

    private function ask(User $admin, string $message, ?int $conversation = null)
    {
        return $this->actingAs($admin, 'sanctum')
            ->postJson('/api/admin/assistant/messages', ['message' => $message, 'conversation_id' => $conversation]);
    }

    private function tool(string $name, array $args = [])
    {
        return app(ToolRegistry::class)->all()[$name]->run($args, $this->admin());
    }

    public function test_guests_and_non_admins_are_refused(): void
    {
        $this->getJson('/api/admin/assistant/conversations')->assertUnauthorized();

        $staff = $this->rolelessUser();
        $this->actingAs($staff, 'sanctum')->getJson('/api/admin/assistant/conversations')->assertForbidden();
        $this->ask($staff, 'hello')->assertForbidden();
    }

    public function test_one_admin_cannot_open_or_continue_another_admins_chat(): void
    {
        $owner = $this->admin();
        $other = $this->admin();
        $conversation = AssistantConversation::create(['user_id' => $owner->id, 'title' => 'Private']);

        $this->actingAs($other, 'sanctum')->getJson("/api/admin/assistant/conversations/{$conversation->id}")->assertNotFound();
        $this->actingAs($other, 'sanctum')->deleteJson("/api/admin/assistant/conversations/{$conversation->id}")->assertNotFound();
        $this->ask($other, 'hello', $conversation->id)->assertNotFound();
    }

    public function test_tool_loop_echoes_call_id_and_signature_and_saves_an_audit_row(): void
    {
        $admin = $this->admin();
        $this->seedMoney($admin);

        Http::fake(['*' => Http::sequence()
            ->push($this->calls('get_invoices', ['filter' => 'partial']))
            ->push($this->says('One invoice is part paid.'))]);

        $data = $this->ask($admin, 'Partially paid invoices?')->assertOk()->json('data');

        $this->assertSame('One invoice is part paid.', $data['message']['text']);
        $this->assertEquals(15000, $data['message']['blocks'][0]['items'][3]['value']);

        $second = Http::recorded()[1][0]->body();
        $this->assertStringContainsString('"thoughtSignature":"sig-abc"', $second);
        $this->assertStringContainsString('"id":"call-1"', $second);
        // Payment references never leave the server.
        $this->assertStringNotContainsString('SECRET-REF-1', $second);
        $this->assertStringNotContainsString('asha@example.test', $second);
        $this->assertSame('get_invoices', AssistantToolLog::sole()->tool);
    }

    public function test_a_call_without_arguments_is_sent_back_as_an_object(): void
    {
        Http::fake(['*' => Http::sequence()->push($this->calls('get_attendance'))->push($this->says('Done.'))]);

        $this->ask($this->admin(), 'Who is absent?')->assertOk();

        $this->assertStringContainsString('"args":{}', Http::recorded()[1][0]->body());
    }

    public function test_failing_primary_model_restarts_on_the_fallback(): void
    {
        Http::fake(function (Request $request) {
            return str_contains($request->url(), 'primary-model')
                ? Http::response([], 404)
                : Http::response($this->says('From the fallback.'));
        });

        $this->ask($this->admin(), 'hello')->assertOk()->assertJsonPath('data.message.text', 'From the fallback.');
    }

    public function test_a_model_that_just_failed_is_tried_last(): void
    {
        Http::fake(fn (Request $request) => str_contains($request->url(), 'primary-model')
            ? Http::response([], 503)
            : Http::response($this->says('ok')));

        $admin = $this->admin();
        $this->ask($admin, 'one')->assertOk();
        $this->ask($admin, 'two')->assertOk();

        $primary = Http::recorded()->filter(fn (array $pair) => str_contains($pair[0]->url(), 'primary-model'));
        $this->assertCount(1, $primary);
    }

    public function test_single_prompt_completion_still_works(): void
    {
        Http::fake(['*' => Http::response($this->says('Clean note.'))]);

        $this->assertSame('Clean note.', app(\App\Services\GeminiClient::class)->complete('tidy this'));
        Http::assertSent(fn (Request $request) => $request['generationConfig']['responseMimeType'] === 'text/plain');
    }

    public function test_nothing_is_saved_when_the_ai_service_fails(): void
    {
        Http::fake(['*' => Http::response([], 404)]);

        $this->ask($this->admin(), 'hello')->assertStatus(503);

        $this->assertSame(0, AssistantConversation::count());
    }

    public function test_invalid_arguments_and_unknown_tools_are_reported_back_not_run(): void
    {
        Http::fake(['*' => Http::sequence()
            ->push($this->calls('get_tasks', ['status' => ['nonsense']]))
            ->push($this->calls('drop_database', [], 'call-2'))
            ->push($this->says('Sorry.'))]);

        $this->ask($this->admin(), 'tasks')->assertOk();

        $this->assertSame(2, AssistantToolLog::whereNotNull('error')->count());
    }

    public function test_part_paid_late_invoice_is_both_partial_and_overdue(): void
    {
        $this->seedMoney($this->admin());

        foreach (['partial', 'overdue'] as $filter) {
            $numbers = array_column($this->tool('get_invoices', ['filter' => $filter])->model['invoices'], 'number');
            $this->assertContains('INV-1', $numbers, $filter);
        }

        $pending = $this->tool('get_invoices', ['filter' => 'pending'])->model;
        $numbers = array_column($pending['invoices'], 'number');
        sort($numbers);
        $this->assertSame(['INV-1', 'INV-3'], $numbers);
        $this->assertEquals(45000, $pending['totals']['balance_due']);
    }

    public function test_overdue_tasks_follow_the_task_model_and_employee_status_lists_current_work(): void
    {
        $admin = $this->admin();
        $rahul = User::factory()->create(['name' => 'Rahul Sharma', 'is_active' => true]);

        foreach (['in_progress', 'on_hold', 'completed'] as $status) {
            Task::create([
                'title' => "Task {$status}", 'status' => $status, 'assigned_to' => $rahul->id,
                'assigned_by' => $admin->id, 'due_date' => Carbon::today()->subDays(3),
            ]);
        }

        $overdue = $this->tool('get_tasks', ['overdue' => true])->model;
        $this->assertSame(['Task in_progress'], array_column($overdue['tasks'], 'title'));
        $this->assertSame(Task::all()->filter->isOverdue()->count(), $overdue['total_count']);

        $status = $this->tool('get_employee_status', ['employee_id' => $rahul->id])->model;
        $this->assertSame(['Task in_progress'], array_column($status['marked_in_progress'], 'title'));
        $this->assertSame(1, $status['overdue']);
    }

    public function test_an_ambiguous_name_offers_choices_and_a_holiday_is_reported(): void
    {
        User::factory()->create(['name' => 'Rahul Sharma', 'is_active' => true]);
        User::factory()->create(['name' => 'Rahul Verma', 'is_active' => true]);

        $found = $this->tool('find_records', ['type' => 'employee', 'query' => 'rahul']);
        $this->assertCount(2, $found->model['matches']);
        $this->assertSame('choices', $found->blocks[0]['type']);

        Holiday::create(['name' => 'Christmas', 'date' => '2026-12-25']);
        $day = $this->tool('get_attendance', ['date' => '2026-12-25', 'status' => 'not_punched_in'])->model;
        $this->assertSame('Christmas', $day['holiday']);

        $this->assertArrayHasKey('employees', $this->tool('get_attendance', ['month' => '2026-12'])->model);
    }

    public function test_leads_are_filtered_by_status_and_contact_details_stay_out(): void
    {
        foreach (['contacted' => 'Asha Traders', 'new' => 'Fresh Lead'] as $status => $name) {
            \App\Models\Lead::create(['name' => $name, 'status' => $status, 'created_by' => $this->admin()->id, 'phone' => '9876543210', 'email' => 'x@example.com']);
        }

        $result = $this->tool('get_leads', ['status' => ['contacted']]);

        $this->assertSame(1, $result->model['total_count']);
        $this->assertSame('Called', $result->model['leads'][0]['status']);
        $this->assertStringNotContainsString('9876543210', json_encode([$result->model, $result->blocks]));
        $this->assertStringNotContainsString('x@example.com', json_encode([$result->model, $result->blocks]));
    }

    public function test_a_lead_change_is_only_proposed_and_a_card_is_claimed_once(): void
    {
        $admin = $this->admin();
        $lead = \App\Models\Lead::create(['name' => 'Asha Traders', 'status' => 'new', 'email' => 'asha@example.com', 'created_by' => $admin->id]);

        $result = $this->tool('change_lead', ['action' => 'status', 'lead_id' => $lead->id, 'status' => 'contacted']);

        $this->assertFalse($result->model['saved']);
        $this->assertSame('new', $lead->fresh()->status);
        $this->assertSame(['status' => 'contacted'], $result->blocks[0]['request']['body']);

        $conversation = AssistantConversation::create(['user_id' => $admin->id, 'title' => 'Leads']);
        $message = $conversation->messages()->create(['role' => 'assistant', 'text' => 'Please confirm.', 'blocks' => $result->blocks]);
        $url = "/api/admin/assistant/conversations/{$conversation->id}/messages/{$message->id}/actions/0";
        $this->actingAs($admin, 'sanctum');

        $this->patchJson($url, ['state' => 'done'])->assertStatus(409);
        $this->patchJson($url, ['state' => 'saving'])->assertOk();
        $this->patchJson($url, ['state' => 'saving'])->assertStatus(409);

        // The call the Confirm button makes next.
        $request = $result->blocks[0]['request'];
        $this->patchJson('/api'.$request['url'], $request['body'])->assertOk();
        $this->assertSame('contacted', $lead->fresh()->status);

        $this->patchJson($url, ['state' => 'done'])->assertOk();
        $this->assertSame('done', $message->fresh()->blocks[0]['state']);
    }

    public function test_every_prepared_lead_change_is_accepted_by_the_leads_api(): void
    {
        $admin = $this->admin();
        $rahul = User::factory()->create(['name' => 'Rahul Sharma', 'is_active' => true, 'designation' => 'Sales Manager', 'department' => 'sales']);
        $staff = User::factory()->create(['name' => 'Priya Nair', 'is_active' => true]);
        $lead = \App\Models\Lead::create(['name' => 'Asha Traders', 'status' => 'new', 'email' => 'asha@example.com', 'created_by' => $admin->id]);
        $this->actingAs($admin, 'sanctum');

        $refused = $this->tool('change_lead', ['action' => 'reassign', 'lead_id' => $lead->id, 'employee_id' => $staff->id]);
        $this->assertArrayHasKey('error', $refused->model);
        $this->assertSame([], $refused->blocks);

        foreach ([
            ['action' => 'note', 'lead_id' => $lead->id, 'note' => 'Wants a quote'],
            ['action' => 'followup', 'lead_id' => $lead->id, 'followup_date' => Carbon::tomorrow()->format('Y-m-d').' 11:00', 'followup_type' => 'call'],
            ['action' => 'create', 'name' => 'New Person', 'email' => 'new@example.com'],
            ['action' => 'reassign', 'lead_id' => $lead->id, 'employee_id' => $rahul->id],
        ] as $args) {
            $request = $this->tool('change_lead', $args)->blocks[0]['request'];
            $response = $this->json($request['method'], '/api'.$request['url'], $request['body']); $this->assertTrue($response->isSuccessful(), $args['action'].' '.$response->getContent());
        }

        $this->assertDatabaseHas('lead_notes', ['lead_id' => $lead->id, 'note' => 'Wants a quote']);
        $this->assertDatabaseHas('lead_followups', ['lead_id' => $lead->id, 'followup_type' => 'call']);
        $this->assertDatabaseHas('leads', ['name' => 'New Person']);
        $this->assertSame($rahul->id, $lead->fresh()->assigned_to);
    }

    public function test_project_progress(): void
    {
        $admin = $this->admin();
        $this->seedMoney($admin);
        $project = Project::sole();
        Task::create(['title' => 'Done', 'status' => 'completed', 'project_id' => $project->id, 'assigned_by' => $admin->id, 'assigned_to' => $admin->id]);
        Task::create(['title' => 'Stuck', 'status' => 'blocked', 'project_id' => $project->id, 'assigned_by' => $admin->id, 'assigned_to' => $admin->id]);

        $model = $this->tool('get_project', ['project_id' => $project->id])->model;

        $this->assertSame(50, $model['work_percent']);
        $this->assertSame(50, $model['payment_percent']);
        $this->assertSame(['Stuck'], array_column($model['stuck_tasks'], 'title'));
    }
}
