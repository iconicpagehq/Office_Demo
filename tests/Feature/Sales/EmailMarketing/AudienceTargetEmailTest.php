<?php

namespace Tests\Feature\Sales\EmailMarketing;

use App\Models\Lead;
use App\Models\LeadSegment;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingTemplate;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * P6.5 — the audience you can see is the audience you can mail.
 *
 * Everything here is one promise in different clothes: the rows the leads list
 * shows and the recipients a send freezes are produced by the same resolver call
 * with the same audience array, so "email everyone this filter matches" cannot
 * quietly mean something else than the filter on screen.
 */
class AudienceTargetEmailTest extends TestCase
{
    use RefreshDatabase;

    private User $rep;

    private User $teammate;

    private User $outsider;

    protected function setUp(): void
    {
        parent::setUp();

        User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin']
        );

        $this->seed(RolePermissionSeeder::class);

        $this->rep = User::factory()->withRbacRole('sales')->create(['name' => 'Rahul Verma']);
        $this->teammate = User::factory()->withRbacRole('sales')->create(['name' => 'Sana Khan']);
        $this->outsider = User::factory()->withRbacRole('sales')->create(['name' => 'Vikram Rao']);

        config([
            'marketing.enabled' => true,
            'marketing.sync_send_max' => 3,
            'marketing.sleep_ms' => 0,
            'marketing.cooldown_hours' => 24,
            'marketing.per_user_daily_cap' => 0,
            // Comfortably above every audience these tests build, so the
            // ordinary tests are not each testing the confirm step as well.
            'marketing.max_per_hour' => 500,
        ]);

        Mail::fake();
    }

    private function lead(User $owner, array $attributes = []): Lead
    {
        return Lead::factory()->create(array_merge([
            'email' => 'lead'.str_pad((string) Lead::query()->count(), 4, '0', STR_PAD_LEFT).'@example.com',
            'status' => 'new',
            'source' => 'website',
            'created_by' => $owner->id,
            'assigned_to' => $owner->id,
        ], $attributes));
    }

    /**
     * @param  list<array{field: string, operator: string, value: mixed}>  $rules
     */
    private function segment(User $owner, array $rules, bool $shared = false): LeadSegment
    {
        return LeadSegment::create([
            'name' => 'Segment '.uniqid(),
            'rules' => ['groups' => [$rules]],
            'is_shared' => $shared,
            'created_by' => $owner->id,
        ]);
    }

    private function template(): MarketingTemplate
    {
        return MarketingTemplate::factory()->create([
            'subject' => 'Follow-up',
            'html_body' => '<p>Hi {{name}}.</p>',
            'created_by' => $this->rep->id,
        ]);
    }

    /**
     * The leads the list is showing this viewer, as ids — page and no page.
     *
     * @param  array<string, mixed>  $query
     * @return list<int>
     */
    private function listedLeadIds(User $user, array $query): array
    {
        $ids = $this->actingAs($user)->get('/leads?'.http_build_query($query))
            ->viewData('leads')
            ->pluck('id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        sort($ids);

        return $ids;
    }

    /**
     * @return list<int>
     */
    private function recipientLeadIds(MarketingCampaign $campaign): array
    {
        $ids = MarketingCampaignRecipient::query()
            ->where('marketing_campaign_id', $campaign->id)
            ->pluck('lead_id')
            ->map(static fn ($id) => (int) $id)
            ->all();

        sort($ids);

        return $ids;
    }

    public function test_the_leads_screen_offers_segmentation_when_there_is_not_one_segment_yet(): void
    {
        // The state that made segmentation look like a missing feature: zero
        // saved filters. The control used to disappear with the list it listed.
        $this->assertSame(0, LeadSegment::query()->count());

        $this->actingAs($this->rep)
            ->get('/leads')
            ->assertOk()
            ->assertSee('No saved filter')
            ->assertSee('Create your first filter')
            ->assertSee(route('lead_segments.create'), false);
    }

    public function test_a_filter_on_the_list_offers_to_save_itself_as_a_segment_and_carries_its_values(): void
    {
        $this->segment($this->rep, [['field' => 'status', 'operator' => 'in', 'value' => ['contacted']]]);

        $response = $this->actingAs($this->rep)->get('/leads?status=contacted&source=website');

        $response->assertOk()->assertSee('Save this filter as a segment');

        $rules = $this->actingAs($this->rep)
            ->get(route('lead_segments.create', ['status' => 'contacted', 'source' => 'website']))
            ->assertOk()
            ->viewData('segment')
            ->rules;

        $this->assertSame('status', $rules['groups'][0][0]['field']);
        $this->assertSame(['contacted'], $rules['groups'][0][0]['value']);
        $this->assertSame('source', $rules['groups'][0][1]['field']);
        $this->assertSame(['website'], $rules['groups'][0][1]['value']);
    }

    public function test_the_search_box_is_named_as_something_a_segment_cannot_hold(): void
    {
        $this->actingAs($this->rep)
            ->get(route('lead_segments.create', ['search' => 'Rao']))
            ->assertOk()
            ->assertSee('the search text');
    }

    public function test_mailing_a_whole_filter_mail_every_lead_the_list_matches_not_only_the_first_page(): void
    {
        $mine = collect(range(1, 25))->map(fn () => $this->lead($this->rep, ['status' => 'new']));
        $this->lead($this->rep, ['status' => 'lost']);
        $this->lead($this->teammate, ['status' => 'new']);

        // The list paginates at 15, so a send that honoured the page would be a
        // 15-lead send wearing a 25-lead number.
        $onScreen = $this->listedLeadIds($this->rep, ['status' => 'new']);
        $this->assertCount(15, $onScreen);

        $expected = $mine->pluck('id')->map(static fn ($id) => (int) $id)->all();
        sort($expected);

        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'audience_target' => 'filter',
                'filters' => ['status' => 'new'],
                'marketing_template_id' => $this->template()->id,
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $campaign = MarketingCampaign::query()->latest('id')->firstOrFail();

        $this->assertSame($expected, $this->recipientLeadIds($campaign));
    }

    public function test_the_segment_target_resolves_to_the_same_set_the_list_is_showing_for_that_segment(): void
    {
        $segment = $this->segment($this->rep, [['field' => 'status', 'operator' => 'in', 'value' => ['qualified']]]);

        $wanted = collect(range(1, 6))->map(fn () => $this->lead($this->rep, ['status' => 'qualified']));
        $this->lead($this->rep, ['status' => 'new']);
        $this->lead($this->teammate, ['status' => 'qualified']);

        $listed = $this->listedLeadIds($this->rep, ['segment' => $segment->id]);
        $expected = $wanted->pluck('id')->map(static fn ($id) => (int) $id)->all();
        sort($expected);

        // One promise, two consumers of it: the list and the mail.
        $this->assertSame($expected, $listed);

        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'audience_target' => 'segment',
                'segment_id' => $segment->id,
                'marketing_template_id' => $this->template()->id,
            ])
            ->assertSessionHasNoErrors();

        $campaign = MarketingCampaign::query()->latest('id')->firstOrFail();

        $this->assertSame($listed, $this->recipientLeadIds($campaign));
    }

    public function test_a_segment_the_viewer_cannot_see_show_no_leads_instead_of_everything(): void
    {
        $hidden = $this->segment($this->outsider, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]]);
        $this->lead($this->rep, ['status' => 'new']);

        $this->actingAs($this->rep)
            ->get('/leads?segment='.$hidden->id)
            ->assertOk()
            ->assertSee('No leads found matching your criteria');
    }

    public function test_a_segment_the_viewer_cannot_see_cannot_be_mail_through_the_send_endpoint(): void
    {
        $hidden = $this->segment($this->outsider, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]]);
        $this->lead($this->rep, ['status' => 'new']);

        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'audience_target' => 'segment',
                'segment_id' => $hidden->id,
                'marketing_template_id' => $this->template()->id,
            ])
            ->assertForbidden();

        $this->assertSame(0, MarketingCampaign::query()->count());
        Mail::assertNothingSent();
    }

    public function test_ticked_boxes_are_ignored_when_the_target_is_a_filter_rather_than_intersected(): void
    {
        $new = collect(range(1, 2))->map(fn () => $this->lead($this->rep, ['status' => 'new']));
        $lost = $this->lead($this->rep, ['status' => 'lost']);

        $expected = $new->pluck('id')->map(static fn ($id) => (int) $id)->all();
        sort($expected);

        // Rows were ticked before the modal was opened, then the target moved.
        // Mailing "the ticked rows that also match" would be an empty send, and
        // mailing the union would be one more lead than the number on screen.
        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'audience_target' => 'filter',
                'filters' => ['status' => 'new'],
                'lead_ids' => [$lost->id],
                'marketing_template_id' => $this->template()->id,
            ])
            ->assertSessionHasNoErrors();

        $campaign = MarketingCampaign::query()->latest('id')->firstOrFail();

        $this->assertSame($expected, $this->recipientLeadIds($campaign));
    }

    public function test_a_filter_target_cannot_be_narrowed_by_fields_the_panel_does_not_collect(): void
    {
        $mine = collect(range(1, 2))->map(fn () => $this->lead($this->rep, ['status' => 'new']));
        $oddCompany = $this->lead($this->rep, ['status' => 'new', 'company' => 'Nobody But Me']);

        // `company` and `created_by` are not leads-panel filters, so a
        // hand-built request cannot use them to redefine "this filter". The
        // audience stays exactly the four keys the resolver accepts, and the
        // data scope still decides the rest.
        $expected = $mine->pluck('id')->map(static fn ($id) => (int) $id)->all();
        $expected[] = (int) $oddCompany->id;
        sort($expected);

        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'audience_target' => 'filter',
                'filters' => ['status' => 'new', 'company' => 'Nobody But Me', 'created_by' => $this->outsider->id],
                'marketing_template_id' => $this->template()->id,
            ])
            ->assertSessionHasNoErrors();

        $campaign = MarketingCampaign::query()->latest('id')->firstOrFail();

        $this->assertSame($expected, $this->recipientLeadIds($campaign));
    }

    public function test_the_preview_names_the_count_and_says_whether_a_confirm_is_coming(): void
    {
        collect(range(1, 3))->map(fn () => $this->lead($this->rep, ['status' => 'new']));
        $this->lead($this->teammate, ['status' => 'new']);

        $template = $this->template();

        $small = $this->actingAs($this->rep)->postJson(route('leads.email.preview'), [
            'audience_target' => 'filter',
            'filters' => ['status' => 'new'],
            'marketing_template_id' => $template->id,
        ])->assertOk()->json();

        $this->assertSame(3, $small['total']);
        $this->assertSame(3, $small['sendable']);
        $this->assertFalse($small['confirm_required']);

        // Under a ceiling the audience does not fit under, the modal is told the
        // size (a SQL count) and that the per-lead filtering happens as the
        // queued send runs — not a number this request did not compute.
        config(['marketing.max_per_hour' => 2]);

        $big = $this->actingAs($this->rep)->postJson(route('leads.email.preview'), [
            'audience_target' => 'filter',
            'filters' => ['status' => 'new'],
            'marketing_template_id' => $template->id,
        ])->assertOk()->json();

        $this->assertSame(3, $big['total']);
        $this->assertNull($big['sendable']);
        $this->assertTrue($big['confirm_required']);
        $this->assertSame(2, $big['confirm_threshold']);
    }

    public function test_an_audience_larger_than_the_hour_carries_is_refused_until_confirmed_then_queued_not_mailed_inline(): void
    {
        $wanted = collect(range(1, 25))->map(fn () => $this->lead($this->rep, ['status' => 'new']));

        config(['marketing.max_per_hour' => 10]);

        $template = $this->template();

        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'audience_target' => 'filter',
                'filters' => ['status' => 'new'],
                'marketing_template_id' => $template->id,
            ])
            ->assertSessionHas('error', function (string $message) {
                return str_contains($message, 'This matches 25 leads')
                    && str_contains($message, 'Nothing was sent');
            });

        $this->assertSame(0, MarketingCampaign::query()->count());
        Mail::assertNothingSent();

        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'audience_target' => 'filter',
                'filters' => ['status' => 'new'],
                'marketing_template_id' => $template->id,
                'confirmed' => '1',
            ])
            ->assertSessionHas('success', function (string $message) {
                return str_contains($message, 'Queued 25 of 25');
            });

        $campaign = MarketingCampaign::query()->latest('id')->firstOrFail();
        $expected = $wanted->pluck('id')->map(static fn ($id) => (int) $id)->all();
        sort($expected);

        $this->assertSame(MarketingCampaign::STATUS_SENDING, $campaign->status);
        $this->assertSame($expected, $this->recipientLeadIds($campaign));

        // Nothing at all left this request: a partial inline send would be the
        // one thing the throttle exists to prevent.
        Mail::assertNothingSent();
    }

    public function test_the_confirm_guard_cannot_be_fooled_by_posting_a_smaller_selection_with_it(): void
    {
        collect(range(1, 25))->map(fn () => $this->lead($this->rep, ['status' => 'new']));
        $one = $this->lead($this->rep, ['status' => 'new']);

        config(['marketing.max_per_hour' => 10]);

        // `lead_ids` says one, `audience_target` says the whole filter. The
        // count is re-resolved server-side, so the small number buys nothing.
        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'audience_target' => 'filter',
                'filters' => ['status' => 'new'],
                'lead_ids' => [$one->id],
                'marketing_template_id' => $this->template()->id,
            ])
            ->assertSessionHas('error');

        $this->assertSame(0, MarketingCampaign::query()->count());
        Mail::assertNothingSent();
    }

    public function test_a_filter_target_is_still_counted_from_the_server_when_no_filter_is_applied(): void
    {
        $mine = collect(range(1, 3))->map(fn () => $this->lead($this->rep, ['status' => 'new']));
        $this->lead($this->teammate, ['status' => 'new']);

        config(['marketing.max_per_hour' => 100]);

        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'audience_target' => 'filter',
                'marketing_template_id' => $this->template()->id,
            ])
            ->assertSessionHasNoErrors();

        $campaign = MarketingCampaign::query()->latest('id')->firstOrFail();

        $expected = $mine->pluck('id')->map(static fn ($id) => (int) $id)->all();
        sort($expected);

        // No filters at all means "every lead I can see" — three, not four.
        $this->assertSame($expected, $this->recipientLeadIds($campaign));
    }

    public function test_the_segment_applied_to_the_list_travels_with_a_filter_target(): void
    {
        $segment = $this->segment($this->rep, [['field' => 'source', 'operator' => 'in', 'value' => ['referral']]]);

        $wanted = collect(range(1, 3))->map(fn () => $this->lead($this->rep, ['source' => 'referral']));
        $this->lead($this->rep, ['source' => 'website']);

        $listed = $this->listedLeadIds($this->rep, ['segment' => $segment->id]);
        $expected = $wanted->pluck('id')->map(static fn ($id) => (int) $id)->all();
        sort($expected);
        $this->assertSame($expected, $listed);

        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'audience_target' => 'filter',
                'filters' => [],
                'applied_segment_id' => $segment->id,
                'marketing_template_id' => $this->template()->id,
            ])
            ->assertSessionHasNoErrors();

        $campaign = MarketingCampaign::query()->latest('id')->firstOrFail();

        $this->assertSame($listed, $this->recipientLeadIds($campaign));
    }

    public function test_a_filter_target_cannot_borrow_a_segment_the_viewer_cannot_see(): void
    {
        $hidden = $this->segment($this->outsider, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]]);
        $this->lead($this->rep, ['status' => 'new']);

        $this->actingAs($this->rep)
            ->post(route('leads.email.send'), [
                'audience_target' => 'filter',
                'filters' => ['status' => 'new'],
                'applied_segment_id' => $hidden->id,
                'marketing_template_id' => $this->template()->id,
            ])
            ->assertForbidden();

        $this->assertSame(0, MarketingCampaign::query()->count());
    }

    public function test_the_list_offers_the_bulk_door_with_the_number_the_resolver_counted(): void
    {
        collect(range(1, 25))->map(fn () => $this->lead($this->rep, ['status' => 'new']));

        $this->actingAs($this->rep)
            ->get('/leads?status=new')
            ->assertOk()
            ->assertSee('match this view')
            ->assertSee('Email all 25')
            ->assertSee('Mail target');
    }
}
