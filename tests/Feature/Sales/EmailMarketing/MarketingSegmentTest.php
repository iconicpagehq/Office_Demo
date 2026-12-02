<?php

namespace Tests\Feature\Sales\EmailMarketing;

use App\Models\Lead;
use App\Models\LeadSegment;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingSuppression;
use App\Models\MarketingTemplate;
use App\Models\User;
use App\Services\MarketingAudienceResolver;
use App\Services\MarketingCampaignService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * A segment is a saved filter, so the only promise that matters is that the
 * number on screen, the list on the leads screen and the recipients a send
 * freezes are all the same set of leads — for that viewer, every time.
 */
class MarketingSegmentTest extends TestCase
{
    use RefreshDatabase;

    private User $rep;

    private User $teammate;

    private User $outsider;

    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        User::firstOrCreate(
            ['email' => RolePermissionSeeder::ADMIN_EMAILS[0]],
            ['name' => 'Admin', 'password' => bcrypt('password'), 'role' => 'admin']
        );

        $this->seed(RolePermissionSeeder::class);

        $this->manager = User::factory()->withRbacRole('sales_manager')->create(['name' => 'Meera Nair']);
        $this->rep = User::factory()->withRbacRole('sales')->create(['name' => 'Rahul Verma', 'manager_id' => $this->manager->id]);
        $this->teammate = User::factory()->withRbacRole('sales')->create(['name' => 'Sana Khan', 'manager_id' => $this->manager->id]);
        $this->outsider = User::factory()->withRbacRole('sales')->create(['name' => 'Vikram Rao']);

        config([
            'marketing.enabled' => true,
            'marketing.sync_send_max' => 10,
            'marketing.sleep_ms' => 0,
            'marketing.cooldown_hours' => 24,
        ]);

        Mail::fake();
    }

    private function lead(User $owner, array $attributes = []): Lead
    {
        return Lead::factory()->create(array_merge([
            'email' => 'lead'.str_pad((string) Lead::query()->count(), 3, '0', STR_PAD_LEFT).'@example.com',
            'status' => 'new',
            'source' => 'website',
            'company' => 'Rao Textiles',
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
            'name' => 'Segment '.$owner->id.' '.uniqid(),
            'rules' => ['groups' => [$rules]],
            'is_shared' => $shared,
            'created_by' => $owner->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $query
     * @return list<int>
     */
    private function listedTo(User $user, array $query = []): array
    {
        $response = $this->actingAs($user)->get(route('leads.index', $query));

        return $response->assertOk()->viewData('leads')->pluck('id')->sort()->values()->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function previewAs(User $user, array $payload): array
    {
        return $this->actingAs($user)
            ->postJson(route('lead_segments.preview'), $payload)
            ->assertOk()
            ->json();
    }

    public function test_a_rule_naming_a_column_outside_the_whitelist_never_reaches_the_database(): void
    {
        $this->lead($this->rep);

        $statements = [];

        DB::listen(static function ($query) use (&$statements): void {
            $statements[] = strtolower($query->sql);
        });

        $response = $this->actingAs($this->rep)->post(route('lead_segments.store'), [
            'name' => 'Snooping',
            'rules' => ['groups' => [[['field' => 'password', 'operator' => 'raw', 'value' => 'leads.id']]]],
        ]);

        // Rejected by the validator, so nothing was ever asked of the leads
        // table: the only statements logged are RBAC, sessions and the
        // lead_segments name check.
        $response->assertSessionHasErrors('rules');
        $this->assertDatabaseMissing('lead_segments', ['name' => 'Snooping']);
        $this->assertSame([], array_values(array_filter(
            $statements,
            static fn (string $sql) => str_contains($sql, '"leads"') || str_contains($sql, 'from leads'),
        )));
    }

    public function test_a_shared_segment_matches_one_set_of_leads_for_a_rep_and_another_for_the_manager(): void
    {
        $mine = $this->lead($this->rep);
        $this->lead($this->rep, ['status' => 'lost']);
        $theirs = $this->lead($this->teammate);
        $alsoTheirs = $this->lead($this->teammate);
        $notOnTheTeam = $this->lead($this->outsider);

        $segment = $this->segment($this->manager, [
            ['field' => 'status', 'operator' => 'in', 'value' => ['new']],
        ], shared: true);

        // Same rules, same segment row, different answers: the scope is applied
        // last, so a shared filter is a template rather than a leak.
        $this->assertSame([$mine->id], $this->listedTo($this->rep, ['segment' => $segment->id]));
        $this->assertSame(
            [$mine->id, $theirs->id, $alsoTheirs->id],
            $this->listedTo($this->manager, ['segment' => $segment->id]),
        );

        $this->assertSame(1, $this->previewAs($this->rep, ['segment_id' => $segment->id])['count']);
        $this->assertSame(3, $this->previewAs($this->manager, ['segment_id' => $segment->id])['count']);

        $this->assertNotContains($notOnTheTeam->id, $this->listedTo($this->manager));
    }

    public function test_the_mailable_figure_is_exactly_the_recipient_rows_a_send_creates(): void
    {
        $a = $this->lead($this->rep, ['email' => 'a@example.com', 'name' => 'Asha Rao']);
        $b = $this->lead($this->rep, ['email' => 'b@example.com', 'name' => 'Bilal Sen']);
        $optedOut = $this->lead($this->rep, ['email' => 'c@example.com']);
        $noAddress = $this->lead($this->rep, ['email' => '', 'name' => 'No Address']);

        MarketingSuppression::suppress('c@example.com', MarketingSuppression::REASON_UNSUBSCRIBED);

        $segment = $this->segment($this->rep, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]]);

        $preview = $this->previewAs($this->rep, ['segment_id' => $segment->id]);

        $this->assertSame(4, $preview['count']);
        $this->assertSame(2, $preview['mailable']);
        $this->assertStringContainsString('2 can be mailed', $preview['note']);

        $result = app(MarketingCampaignService::class)
            ->quickSend(MarketingTemplate::factory()->create(), [], $this->rep, true, ['segment_ids' => [$segment->id]]);

        $emailed = MarketingCampaignRecipient::query()
            ->where('marketing_campaign_id', $result['campaign']->id)
            ->pluck('email')
            ->sort()
            ->values()
            ->all();

        $this->assertSame(['a@example.com', 'b@example.com'], $emailed);
        $this->assertSame($preview['mailable'], count($emailed));
        $this->assertSame(2, $result['sendable']);

        $this->assertEqualsCanonicalizing(
            [$a->id, $b->id],
            MarketingCampaignRecipient::query()
                ->where('marketing_campaign_id', $result['campaign']->id)
                ->pluck('lead_id')
                ->all(),
        );

        $reasons = collect($result['skipped'])->mapWithKeys(
            static fn (array $row) => [$row['lead_id'] => $row['reason']],
        );

        $this->assertSame(MarketingCampaignRecipient::SKIP_SUPPRESSED, $reasons[$optedOut->id]);
        $this->assertSame(MarketingCampaignRecipient::SKIP_INVALID_EMAIL, $reasons[$noAddress->id]);
    }

    public function test_never_emailed_matches_leads_without_recipient_rows(): void
    {
        $mailed = $this->lead($this->rep, ['email' => 'mailed@example.com']);
        $untouched = $this->lead($this->rep, ['email' => 'untouched@example.com']);

        app(MarketingCampaignService::class)->quickSend(
            MarketingTemplate::factory()->create(),
            [$mailed->id],
            $this->rep,
            true,
        );

        $rules = [
            ['field' => 'never_emailed', 'operator' => 'eq', 'value' => '1'],
            ['field' => 'status', 'operator' => 'in', 'value' => ['new']],
        ];

        $segment = $this->segment($this->rep, $rules);

        // "Never been emailed — Yes" is the never-emailed set, not the whole
        // list, and the AND inside the group still holds.
        $this->assertSame([$untouched->id], $this->listedTo($this->rep, ['segment' => $segment->id]));
        $this->assertSame(1, $this->previewAs($this->rep, ['segment_id' => $segment->id])['count']);

        $this->assertSame(
            [$mailed->id],
            $this->listedTo($this->rep, [
                'segment' => $this->segment($this->rep, [['field' => 'never_emailed', 'operator' => 'eq', 'value' => '0']])->id,
            ]),
        );
    }

    public function test_editing_or_deleting_a_segment_leaves_the_recipients_a_send_already_froze(): void
    {
        $a = $this->lead($this->rep, ['email' => 'a@example.com']);
        $b = $this->lead($this->rep, ['email' => 'b@example.com']);
        $c = $this->lead($this->rep, ['email' => 'c@example.com']);

        $segment = $this->segment($this->rep, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]]);

        $campaign = app(MarketingCampaignService::class)
            ->quickSend(MarketingTemplate::factory()->create(), [], $this->rep, true, ['segment_ids' => [$segment->id]])['campaign'];

        $frozen = MarketingCampaignRecipient::query()
            ->where('marketing_campaign_id', $campaign->id)
            ->pluck('lead_id')
            ->sort()
            ->values()
            ->all();

        $this->assertSame([$a->id, $b->id, $c->id], $frozen);

        $segment->update(['rules' => ['groups' => [[['field' => 'status', 'operator' => 'in', 'value' => ['lost']]]]]]);

        // D11: the send read the audience once. Re-pointing the filter cannot
        // reach back into a queue that is already being drained.
        $this->assertSame([$a->id, $b->id, $c->id], MarketingCampaignRecipient::query()
            ->where('marketing_campaign_id', $campaign->id)
            ->pluck('lead_id')
            ->sort()
            ->values()
            ->all());

        $this->assertSame(3, (int) $campaign->fresh()->recipient_count);
        $this->assertSame([$segment->id], $campaign->fresh()->audience['segment_ids']);

        $segment->delete();

        $this->assertSame(3, MarketingCampaignRecipient::query()->where('marketing_campaign_id', $campaign->id)->count());
    }

    public function test_a_segment_on_the_leads_list_narrows_with_the_filters_that_already_exist(): void
    {
        $rao = $this->lead($this->rep, ['company' => 'Rao Textiles', 'email' => 'rao1@example.com']);
        $this->lead($this->rep, ['company' => 'Acme Steel', 'email' => 'acme1@example.com']);
        $this->lead($this->rep, ['company' => 'Acme Steel', 'email' => 'acme2@example.com', 'source' => 'referral']);
        $lostAcme = $this->lead($this->rep, ['company' => 'Acme Steel', 'email' => 'acme3@example.com', 'status' => 'lost']);

        $segment = $this->segment($this->rep, [
            ['field' => 'status', 'operator' => 'in', 'value' => ['new']],
            ['field' => 'source', 'operator' => 'in', 'value' => ['website']],
        ]);

        // The segment is the hand-built filter, so the two must agree exactly.
        $this->assertSame(
            $this->listedTo($this->rep, ['status' => 'new', 'source' => 'website']),
            $this->listedTo($this->rep, ['segment' => $segment->id]),
        );

        // Search and source narrow inside the segment, exactly as they narrow
        // the hand-built filter they stand in for.
        $this->assertSame([$rao->id], $this->listedTo($this->rep, ['segment' => $segment->id, 'search' => 'Rao']));
        $this->assertNotContains($lostAcme->id, $this->listedTo($this->rep, ['segment' => $segment->id]));
        $this->assertSame(
            $this->listedTo($this->rep, ['status' => 'new', 'source' => 'website', 'search' => 'Acme']),
            $this->listedTo($this->rep, ['segment' => $segment->id, 'search' => 'Acme']),
        );
    }

    public function test_a_segment_paginates_the_same_way_a_hand_built_filter_does(): void
    {
        for ($i = 1; $i <= 18; $i++) {
            $this->lead($this->rep, ['email' => sprintf('lead%02d@example.com', $i)]);
        }

        $this->lead($this->rep, ['email' => 'lost@example.com', 'status' => 'lost']);

        $segment = $this->segment($this->rep, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]]);

        $page = $this->actingAs($this->rep)
            ->get(route('leads.index', ['segment' => $segment->id]))
            ->assertOk()
            ->viewData('leads');

        // The list is still the stock 15-per-page leads table; the segment only
        // decides which rows are in it, so page 2 exists and stays filtered.
        $this->assertSame(18, $page->total());
        $this->assertSame(15, $page->count());

        $links = (string) $page->links();

        $this->assertStringContainsString('segment='.$segment->id, $links);

        $second = $this->actingAs($this->rep)
            ->get(route('leads.index', ['segment' => $segment->id, 'page' => 2]))
            ->assertOk()
            ->viewData('leads');

        $this->assertSame(3, $second->count());
        $this->assertEmpty(array_intersect($page->pluck('id')->all(), $second->pluck('id')->all()));
    }

    public function test_a_segment_the_viewer_may_not_see_empties_the_list_instead_of_opening_it(): void
    {
        $this->lead($this->rep);
        $this->lead($this->outsider);

        $private = $this->segment($this->outsider, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]]);

        $this->assertSame([], $this->listedTo($this->rep, ['segment' => $private->id]));

        $deleted = $this->segment($this->rep, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]]);
        $deleted->delete();

        $this->assertSame([], $this->listedTo($this->rep, ['segment' => $deleted->id]));
    }

    public function test_a_salesperson_cannot_publish_a_segment_to_the_team(): void
    {
        $payload = [
            'name' => 'Cold list',
            'is_shared' => '1',
            'rules' => ['groups' => [[['field' => 'status', 'operator' => 'in', 'value' => ['new']]]]],
        ];

        $this->actingAs($this->rep)->post(route('lead_segments.store'), $payload)
            ->assertSessionHasErrors('is_shared');

        $this->assertDatabaseCount('lead_segments', 0);

        $this->actingAs($this->manager)->post(route('lead_segments.store'), $payload)
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('lead_segments', ['name' => 'Cold list', 'is_shared' => true]);
    }

    public function test_the_share_toggle_publishes_without_touching_the_rules(): void
    {
        $own = $this->segment($this->manager, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]]);

        $this->actingAs($this->manager)->patch(route('lead_segments.share', $own))->assertRedirect();

        $own->refresh();
        $this->assertTrue($own->is_shared);
        $this->assertSame([['field' => 'status', 'operator' => 'in', 'value' => ['new']]], $own->rules['groups'][0]);

        $this->actingAs($this->manager)->patch(route('lead_segments.share', $own));

        $this->assertFalse($own->fresh()->is_shared);

        // A salesperson keeps their own filters to themselves: publishing is a
        // team permission, not a side effect of owning the row.
        $this->actingAs($this->rep)
            ->patch(route('lead_segments.share', $this->segment($this->rep, [['field' => 'company', 'operator' => 'eq', 'value' => 'Acme Steel']])))
            ->assertForbidden();
    }

    public function test_only_the_owner_or_a_team_publisher_can_change_a_segment(): void
    {
        $private = $this->segment($this->rep, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]]);
        $published = $this->segment($this->rep, [['field' => 'source', 'operator' => 'in', 'value' => ['website']]]);
        $published->update(['is_shared' => true]);

        // Not visible to a teammate while private, so not editable either.
        $this->actingAs($this->teammate)->get(route('lead_segments.edit', $private))->assertForbidden();
        $this->actingAs($this->teammate)->put(route('lead_segments.update', $private), [
            'name' => 'Renamed by someone else',
            'rules' => ['groups' => [[['field' => 'status', 'operator' => 'in', 'value' => ['lost']]]]],
        ])->assertForbidden();

        // A shared segment is visible to the team, but only its owner or a
        // publisher may change it.
        $this->actingAs($this->teammate)->get(route('lead_segments.edit', $published))->assertOk();
        $this->actingAs($this->teammate)->put(route('lead_segments.update', $published), [
            'name' => $published->name,
            'rules' => ['groups' => [[['field' => 'source', 'operator' => 'in', 'value' => ['referral']]]]],
        ])->assertForbidden();

        $this->assertSame([['field' => 'source', 'operator' => 'in', 'value' => ['website']]], $published->fresh()->rules['groups'][0]);

        $this->actingAs($this->manager)->delete(route('lead_segments.destroy', $published))->assertSessionHas('success');
        $this->assertDatabaseMissing('lead_segments', ['id' => $published->id]);

        // The manager may not reach into a private segment that is not theirs.
        $this->actingAs($this->manager)->get(route('lead_segments.edit', $private))->assertForbidden();
    }

    public function test_the_segment_list_shows_mine_and_the_shared_ones_and_nothing_else(): void
    {
        $this->segment($this->rep, [['field' => 'status', 'operator' => 'in', 'value' => ['new']]])->update(['name' => 'My Monday list']);
        $this->segment($this->manager, [['field' => 'source', 'operator' => 'in', 'value' => ['website']]], shared: true)->update(['name' => 'Team website']);
        $this->segment($this->teammate, [['field' => 'company', 'operator' => 'eq', 'value' => 'Acme Steel']])->update(['name' => 'Sana private']);

        $response = $this->actingAs($this->rep)->get(route('lead_segments.index'))->assertOk();

        $response->assertSee('My Monday list')->assertSee('Team website')->assertDontSee('Sana private');

        $this->assertEqualsCanonicalizing(
            ['My Monday list', 'Team website'],
            $response->viewData('segments')->pluck('name')->all(),
        );
    }

    public function test_a_two_group_segment_is_the_union_of_its_groups(): void
    {
        $interested = $this->lead($this->rep, ['email' => 'i@example.com', 'status' => 'interested']);
        $qualified = $this->lead($this->rep, ['email' => 'q@example.com', 'status' => 'qualified']);
        $this->lead($this->rep, ['email' => 'n@example.com', 'status' => 'new']);

        $segment = LeadSegment::create([
            'name' => 'Interested or qualified',
            'rules' => ['groups' => [
                [['field' => 'status', 'operator' => 'in', 'value' => ['interested']]],
                [['field' => 'status', 'operator' => 'in', 'value' => ['qualified']]],
            ]],
            'is_shared' => false,
            'created_by' => $this->rep->id,
        ]);

        $this->assertSame([$interested->id, $qualified->id], $this->listedTo($this->rep, ['segment' => $segment->id]));
        $this->assertSame(2, $this->previewAs($this->rep, ['segment_id' => $segment->id])['count']);
    }

    public function test_an_excluded_segment_takes_leads_out_of_an_included_one(): void
    {
        $kept = $this->lead($this->rep, ['email' => 'kept@example.com', 'source' => 'website']);
        $this->lead($this->rep, ['email' => 'dropped@example.com', 'source' => 'referral']);
        $stale = $this->lead($this->rep, ['email' => 'stale@example.com', 'status' => 'lost']);

        $everyone = $this->segment($this->rep, [['field' => 'status', 'operator' => 'in', 'value' => ['new', 'lost']]]);
        $referrals = $this->segment($this->rep, [['field' => 'source', 'operator' => 'in', 'value' => ['referral']]]);

        $ids = app(MarketingAudienceResolver::class)->leadIds([
            'segment_ids' => [$everyone->id],
            'exclude_segment_ids' => [$referrals->id],
        ], $this->rep);

        // The excluded rules are negated as one block, so the lost lead — which
        // matches none of them — stays in the audience rather than being dropped.
        $this->assertSame([$kept->id, $stale->id], $ids);
    }

    public function test_the_do_not_mail_rule_reads_the_suppression_list(): void
    {
        $optedOut = $this->lead($this->rep, ['email' => 'optedout@example.com']);
        $reachable = $this->lead($this->rep, ['email' => 'reachable@example.com']);

        MarketingSuppression::suppress('optedout@example.com', MarketingSuppression::REASON_UNSUBSCRIBED);

        $on = $this->segment($this->rep, [['field' => 'unsubscribed', 'operator' => 'eq', 'value' => '1']]);
        $off = $this->segment($this->rep, [['field' => 'unsubscribed', 'operator' => 'eq', 'value' => '0']]);

        $this->assertSame([$optedOut->id], $this->listedTo($this->rep, ['segment' => $on->id]));
        $this->assertSame([$reachable->id], $this->listedTo($this->rep, ['segment' => $off->id]));
    }

    public function test_the_has_email_rule_also_reads_the_blank_addresses_an_import_leaves_behind(): void
    {
        $mailable = $this->lead($this->rep, ['email' => 'mailable@example.com']);
        $blank = $this->lead($this->rep, ['email' => '']);

        $without = $this->segment($this->rep, [['field' => 'has_email', 'operator' => 'eq', 'value' => '0']]);
        $with = $this->segment($this->rep, [['field' => 'has_email', 'operator' => 'eq', 'value' => '1']]);

        // Leads.email is NOT NULL, so '' is the shape a missing address actually
        // takes. The negative rule used to compare the column to '=' itself, which
        // matched nothing and made "no address" segments quietly empty.
        $this->assertSame([$blank->id], $this->listedTo($this->rep, ['segment' => $without->id]));
        $this->assertSame([$mailable->id], $this->listedTo($this->rep, ['segment' => $with->id]));
    }

    public function test_the_custom_field_rule_matches_the_imported_json_key(): void
    {
        $rich = $this->lead($this->rep, ['email' => 'rich@example.com', 'extra_fields' => ['Budget range' => '5-10L']]);
        $this->lead($this->rep, ['email' => 'poor@example.com', 'extra_fields' => ['Budget range' => '1-2L']]);
        $this->lead($this->rep, ['email' => 'blank@example.com']);

        $segment = $this->segment($this->rep, [['field' => 'extra.Budget range', 'operator' => 'eq', 'value' => '5-10L']]);

        $this->assertSame([$rich->id], $this->listedTo($this->rep, ['segment' => $segment->id]));
    }

    public function test_the_builder_offers_only_the_fields_and_people_this_viewer_can_use(): void
    {
        $managerPage = $this->actingAs($this->manager)->get(route('lead_segments.create'))->assertOk()->getContent();
        $repPage = $this->actingAs($this->rep)->get(route('lead_segments.create'))->assertOk()->getContent();

        // What the builder draws is the whitelist described, so a field cannot
        // appear in the UI that the validator would then refuse.
        $this->assertStringContainsString('Never been emailed', $managerPage);
        $this->assertStringContainsString('Custom field', $managerPage);
        $this->assertStringNotContainsString('"password"', $managerPage);

        // "Assigned to" only offers people this viewer may filter by, so the
        // control cannot express a rule the data scope would then empty.
        $this->assertStringContainsString($this->teammate->name, $managerPage);
        $this->assertStringNotContainsString($this->teammate->name, $repPage);
        $this->assertStringContainsString($this->rep->name, $repPage);
    }

    public function test_preview_refuses_a_rule_set_that_does_not_validate(): void
    {
        $this->actingAs($this->rep)->postJson(route('lead_segments.preview'), [
            'rules' => ['groups' => [[['field' => 'status', 'operator' => 'raw', 'value' => 'new']]]],
        ])->assertStatus(422)->assertJsonValidationErrors('rules');

        $this->actingAs($this->rep)->postJson(route('lead_segments.preview'), [
            'rules' => ['groups' => []],
        ])->assertStatus(422)->assertJsonValidationErrors('rules');

        // A half-filled builder row is the common case, not an attack.
        $this->actingAs($this->rep)->postJson(route('lead_segments.preview'), [
            'rules' => ['groups' => [[['field' => 'status', 'operator' => 'in', 'value' => []]]]],
        ])->assertStatus(422);
    }

    public function test_what_is_stored_is_the_normalised_definition_not_the_raw_input(): void
    {
        $this->actingAs($this->rep)->post(route('lead_segments.store'), [
            'name' => ' New ones ',
            'description' => 'Monday calling list',
            'rules' => ['groups' => [[['field' => ' Status ', 'operator' => ' IN', 'value' => ['new']]]]],
        ])->assertSessionHasNoErrors();

        $segment = LeadSegment::query()->firstOrFail();

        $this->assertSame('status', $segment->rules['groups'][0][0]['field']);
        $this->assertSame('in', $segment->rules['groups'][0][0]['operator']);
        $this->assertSame($this->rep->id, $segment->created_by);
    }

    public function test_saving_two_people_with_the_same_segment_name_is_allowed(): void
    {
        $payload = [
            'name' => 'Cold list',
            'rules' => ['groups' => [[['field' => 'status', 'operator' => 'in', 'value' => ['new']]]]],
        ];

        $this->actingAs($this->rep)->post(route('lead_segments.store'), $payload)->assertSessionHasNoErrors();
        $this->actingAs($this->teammate)->post(route('lead_segments.store'), $payload)->assertSessionHasNoErrors();

        // The same person still gets told, before the unique index does it for them.
        $this->actingAs($this->rep)->post(route('lead_segments.store'), $payload)
            ->assertSessionHasErrors(['name' => 'You already have a segment with that name.']);

        $this->assertDatabaseCount('lead_segments', 2);
    }
}
