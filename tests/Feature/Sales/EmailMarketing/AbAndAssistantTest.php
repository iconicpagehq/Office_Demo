<?php

namespace Tests\Feature\Sales\EmailMarketing;

use App\Models\Lead;
use App\Models\LeadSegment;
use App\Models\User;
use App\Services\GeminiClient;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;

/**
 * The AI assistant (D36).
 *
 * It writes text and nothing else. The rules it proposes for a segment go
 * through MarketingSegmentRuleValidator exactly like rules a person typed, and
 * neither a note, a template nor a segment is written until the human presses
 * the normal button. Every test here fakes GeminiClient, so nothing leaves the
 * machine and the prompt itself can be inspected.
 */
class AbAndAssistantTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $rep;

    private GeminiFake $gemini;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin', 'is_active' => '1']
        );

        $this->seed(RolePermissionSeeder::class);

        $this->rep = User::factory()->withRbacRole('sales')->create(['name' => 'Rahul Verma']);
    }

    /**
     * Bind a fake transport and hand back the answers it will give, in order.
     */
    private function fakeGemini(mixed ...$answers): GeminiFake
    {
        $this->gemini = new GeminiFake($answers);

        $this->app->instance(GeminiClient::class, $this->gemini);

        return $this->gemini;
    }

    private function lead(User $owner): Lead
    {
        return Lead::factory()->create([
            'email' => 'lead'.$owner->id.'@example.com',
            'created_by' => $owner->id,
            'assigned_to' => $owner->id,
        ]);
    }

    // --------------------------------------------------------------- segments

    public function test_ai_rules_naming_a_column_outside_the_whitelist_are_rejected_and_nothing_is_saved(): void
    {
        $this->fakeGemini(json_encode([
            'groups' => [[
                'field' => 'password',
                'operator' => 'in',
                'value' => ['x'],
            ]],
            'clarification' => '',
        ]));

        $this->actingAs($this->rep)
            ->postJson(route('lead_segments.assist'), ['prompt' => 'leads whose password is x'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Unknown segment field.');

        $this->assertSame(0, LeadSegment::query()->count());
    }

    public function test_valid_ai_rules_come_back_for_review_and_are_not_saved(): void
    {
        $groups = [[
            ['field' => 'status', 'operator' => 'in', 'value' => ['interested']],
            ['field' => 'last_activity_days', 'operator' => 'gt', 'value' => 7],
        ]];

        $this->fakeGemini(json_encode(['groups' => $groups, 'clarification' => '']));

        $response = $this->actingAs($this->rep)
            ->postJson(route('lead_segments.assist'), ['prompt' => 'interested leads nobody has touched in a week'])
            ->assertOk()
            ->assertJsonPath('groups', $groups)
            ->assertJsonPath('clarification', null);

        // The response is the whole deliverable: no segment row, no lead touched.
        $this->assertSame(0, LeadSegment::query()->count());
        $this->assertSame(2, count($response->json('groups.0')));
    }

    public function test_ai_rules_that_express_nothing_ask_for_a_clarification(): void
    {
        $this->fakeGemini(json_encode([
            'groups' => [],
            'clarification' => 'Nothing in the filter can select leads by their mood.',
        ]));

        $this->actingAs($this->rep)
            ->postJson(route('lead_segments.assist'), ['prompt' => 'happy leads'])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Nothing in the filter can select leads by their mood.');

        $this->assertSame(0, LeadSegment::query()->count());
    }

    public function test_the_writer_is_told_the_fields_and_operators_it_may_use(): void
    {
        $this->fakeGemini(json_encode(['groups' => [[[
            'field' => 'status', 'operator' => 'in', 'value' => ['new'],
        ]]], 'clarification' => '']));

        $this->actingAs($this->rep)
            ->postJson(route('lead_segments.assist'), ['prompt' => 'website leads from Pune'])
            ->assertOk();

        $prompt = $this->gemini->prompts[0];

        $this->assertStringContainsString('website leads from Pune', $prompt);
        $this->assertStringContainsString('status (Lead status) | operators: in, not_in, eq, neq', $prompt);
        $this->assertStringContainsString('allowed values: new, contacted, follow_up', $prompt);
        $this->assertStringContainsString('Never guess a column', $prompt);
    }

    public function test_the_segment_writer_is_closed_to_roles_outside_the_sales_team(): void
    {
        $this->fakeGemini('{"groups":[],"clarification":""}');

        $marketer = User::factory()->withRbacRole('marketing')->create();

        $this->actingAs($marketer)
            ->postJson(route('lead_segments.assist'), ['prompt' => 'website leads'])
            ->assertForbidden();

        $this->assertSame([], $this->gemini->prompts);
    }

    // ------------------------------------------------------------------ notes

    public function test_a_rough_note_is_rewritten_by_the_shared_assistant(): void
    {
        $lead = $this->lead($this->rep);

        $this->fakeGemini('Called the client. He is interested and asked for a site visit on Saturday.');

        $this->actingAs($this->rep)
            ->postJson(route('leads.notes.rewrite', $lead), ['note' => 'call kiya interested hai saturday site visit'])
            ->assertOk()
            ->assertJsonPath('note', 'Called the client. He is interested and asked for a site visit on Saturday.');

        $this->assertStringContainsString('call kiya interested hai saturday site visit', $this->gemini->prompts[0]);
        // Rewriting is never a write.
        $this->assertSame(0, DB::table('lead_notes')->count());
    }

    public function test_an_ai_failure_is_a_readable_503_not_a_broken_screen(): void
    {
        $lead = $this->lead($this->rep);

        $this->fakeGemini(new RuntimeException('The AI service is busy right now. Try again in a minute.'));

        $this->actingAs($this->rep)
            ->postJson(route('leads.notes.rewrite', $lead), ['note' => 'test'])
            ->assertStatus(503)
            ->assertJsonPath('message', 'The AI service is busy right now. Try again in a minute.');
    }

    // -------------------------------------------------------------- templates

    public function test_a_template_draft_is_written_for_the_chosen_segment_and_sanitised(): void
    {
        $segment = LeadSegment::create([
            'name' => 'Interested — no call yet',
            'description' => 'Monday calling list',
            'rules' => ['groups' => [[
                ['field' => 'status', 'operator' => 'in', 'value' => ['interested']],
            ]]],
            'is_shared' => false,
            'created_by' => $this->admin->id,
        ]);

        $this->fakeGemini(json_encode([
            'subject' => 'Saturday site visit?',
            'subject_options' => ['A quiet Saturday?', 'Your 2BHK is waiting'],
            'html_body' => '<p onclick="steal()">Hello {{first_name}}, shall we meet on Saturday?</p>',
        ]));

        $response = $this->actingAs($this->admin)
            ->postJson(route('marketing.templates.assist'), [
                'mode' => 'generate',
                'brief' => 'Invite interested leads for a weekend site visit',
                'tone' => 'friendly',
                'length' => 'short',
                'segment_id' => $segment->id,
            ])
            ->assertOk()
            ->assertJsonPath('subject', 'Saturday site visit?')
            ->assertJsonPath('removed.0', 'p@onclick');

        $this->assertStringNotContainsString('onclick', $response->json('html_body'));

        $prompt = $this->gemini->prompts[0];
        $this->assertStringContainsString('60 to 90 words', $prompt);
        $this->assertStringContainsString('These leads match: Lead status is one of interested', $prompt);
        $this->assertStringContainsString('Monday calling list', $prompt);
    }

    public function test_a_template_draft_cannot_be_briefed_with_someone_elses_private_segment(): void
    {
        $private = LeadSegment::create([
            'name' => 'My own list',
            'rules' => ['groups' => [[['field' => 'status', 'operator' => 'in', 'value' => ['new']]]]],
            'is_shared' => false,
            'created_by' => $this->rep->id,
        ]);

        $this->fakeGemini('{"subject":"x","subject_options":[],"html_body":"<p>x</p>"}');

        $this->actingAs($this->admin)
            ->postJson(route('marketing.templates.assist'), [
                'mode' => 'generate',
                'brief' => 'Anything',
                'segment_id' => $private->id,
            ])
            ->assertForbidden();

        $this->assertSame([], $this->gemini->prompts);
    }

    public function test_subject_mode_returns_lines_only_and_leaves_the_body_alone(): void
    {
        $this->fakeGemini('{"subjects":["Your 2BHK is ready","A Saturday visit?","One last unit left"]}');

        $this->actingAs($this->admin)
            ->postJson(route('marketing.templates.assist'), [
                'mode' => 'subject',
                'brief' => 'Weekend site visit invite',
                'subject' => 'Come see the flat',
            ])
            ->assertOk()
            ->assertJsonPath('subjects', ['Your 2BHK is ready', 'A Saturday visit?', 'One last unit left'])
            ->assertJsonPath('html_body', null);

        $this->assertStringContainsString('Weekend site visit invite', $this->gemini->prompts[0]);
        $this->assertStringContainsString('Come see the flat', $this->gemini->prompts[0]);
    }

    public function test_the_template_editor_offers_only_segments_the_author_may_use(): void
    {
        $mine = LeadSegment::create([
            'name' => 'Interested — no call yet',
            'rules' => ['groups' => [[['field' => 'status', 'operator' => 'in', 'value' => ['interested']]]]],
            'is_shared' => false,
            'created_by' => $this->admin->id,
        ]);

        LeadSegment::create([
            'name' => 'Rep private list',
            'rules' => ['groups' => [[['field' => 'status', 'operator' => 'in', 'value' => ['new']]]]],
            'is_shared' => false,
            'created_by' => $this->rep->id,
        ]);

        $this->actingAs($this->admin)
            ->get(route('marketing.templates.create'))
            ->assertOk()
            ->assertSee($mine->name)
            ->assertDontSee('Rep private list');
    }
}

/**
 * Stands in for the real HTTP transport. Keeps every prompt so a test can prove
 * what the assistant was actually told, and can throw on demand.
 */
class GeminiFake extends GeminiClient
{
    /** @var list<string> */
    public array $prompts = [];

    /** @var list<string|RuntimeException> */
    private array $answers;

    public function __construct(array $answers)
    {
        $this->answers = $answers;
    }

    public function complete(string $prompt, bool $asJson = false, float $temperature = 0.2): string
    {
        $this->prompts[] = $prompt;

        $answer = array_shift($this->answers);

        if ($answer instanceof RuntimeException) {
            throw $answer;
        }

        return (string) $answer;
    }
}
