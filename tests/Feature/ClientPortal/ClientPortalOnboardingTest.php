<?php

namespace Tests\Feature\ClientPortal;

use App\Models\ClientProfile;

class ClientPortalOnboardingTest extends ClientPortalTestCase
{
    public function test_first_time_portal_user_is_redirected_to_onboarding(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], [], onboarded: false);

        $this->actingAs($user)->get(route('portal.dashboard'))
            ->assertRedirect(route('portal.onboarding.show'));
    }

    public function test_onboarding_page_renders_the_stepper_for_first_login(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], ['name' => 'Riya Sharma'], onboarded: false);

        $this->actingAs($user)->get(route('portal.onboarding.show'))
            ->assertOk()
            ->assertSee('Welcome, Riya')
            ->assertSee('About you')
            ->assertSee('Business profile')
            ->assertSee('Goals & budget')
            ->assertSee('Brand & market')
            ->assertSee('Communication & review')
            ->assertSee('Type of business')
            ->assertSee('Business details')
            ->assertSee('Marketing objectives')
            ->assertSee('Top 3 priorities')
            ->assertSee('Marketing services required')
            ->assertSee('Continue')
            ->assertSee('Finish setup');
    }

    public function test_onboarding_page_offers_every_business_type(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], [], onboarded: false);

        $response = $this->actingAs($user)->get(route('portal.onboarding.show'))->assertOk();

        $response->assertSee('name="business_type"', false);

        foreach (config('client_onboarding.business_types') as $key => $type) {
            $response->assertSee($type['label']);
            $response->assertSee('value="' . $key . '"', false);
        }
    }

    public function test_onboarding_requires_the_essential_fields(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], [], onboarded: false);

        $this->actingAs($user)->post(route('portal.onboarding.store'), [])
            ->assertSessionHasErrors([
                'name', 'phone', 'company_name', 'billing_email', 'preferred_contact',
                'business_type', 'description', 'products_services', 'ideal_customers',
                'business_goals', 'objectives', 'priorities', 'services', 'primary_contact',
            ]);

        $this->assertDatabaseMissing('client_profiles', ['user_id' => $user->id]);
    }

    public function test_completing_onboarding_saves_the_profile_and_unlocks_the_portal(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], [], onboarded: false);

        $this->actingAs($user)->post(route('portal.onboarding.store'), $this->payload())
            ->assertRedirect(route('portal.dashboard'))
            ->assertSessionHas('success');

        $profile = ClientProfile::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('Acme Corp', $profile->company_name);
        $this->assertSame('+91 98765 43210', $profile->phone);
        $this->assertSame('billing@acme.test', $profile->billing_email);
        $this->assertSame('d2c', $profile->business_type);
        $this->assertNotNull($profile->completed_at);
        $this->assertSame('Riya Sharma', $user->fresh()->name);

        $answers = $profile->questionnaire;
        $this->assertSame('Acme Pvt Ltd', $answers['owner_name']);
        $this->assertSame('https://instagram.com/acme', $answers['instagram']);
        $this->assertSame(['increase_revenue', 'brand_awareness'], $answers['objectives']);
        $this->assertSame(['increase_revenue'], $answers['priorities']);
        $this->assertSame(['social_media', 'paid_ads'], $answers['services']);
        $this->assertSame('25k_50k', $answers['monthly_budget']);
        $this->assertSame('Acme Team', $answers['primary_contact']);

        $this->actingAs($user)->get(route('portal.dashboard'))->assertOk();
    }

    public function test_business_type_questions_are_validated_and_stored(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], [], onboarded: false);

        $this->actingAs($user)->post(route('portal.onboarding.store'), $this->payload([
            'business_type' => 'local',
            'business' => [
                'local_full_address' => '12 MG Road, Pune',
                'local_branches' => '2_3',
                'local_google_business' => 'yes',
            ],
        ]))->assertRedirect(route('portal.dashboard'));

        $profile = ClientProfile::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('local', $profile->business_type);
        $this->assertSame([
            'full_address' => '12 MG Road, Pune',
            'branches' => '2_3',
            'google_business' => 'yes',
        ], $profile->questionnaire['business']);
    }

    public function test_business_answers_for_another_type_are_ignored(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], [], onboarded: false);

        $this->actingAs($user)->post(route('portal.onboarding.store'), $this->payload([
            'business_type' => 'd2c',
            'business' => [
                'local_branches' => '2_3',
                'd2c_aov' => '₹1,200',
            ],
        ]))->assertRedirect(route('portal.dashboard'));

        $profile = ClientProfile::where('user_id', $user->id)->firstOrFail();
        $this->assertSame(['aov' => '₹1,200'], $profile->questionnaire['business']);
    }

    public function test_business_type_select_answers_must_match_the_configured_options(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], [], onboarded: false);

        $this->actingAs($user)->post(route('portal.onboarding.store'), $this->payload([
            'business_type' => 'local',
            'business' => ['local_branches' => 'not_a_real_option'],
        ]))->assertSessionHasErrors('business.local_branches');

        $this->assertDatabaseMissing('client_profiles', ['user_id' => $user->id]);
    }

    public function test_priorities_are_capped_at_three(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], [], onboarded: false);

        $this->actingAs($user)->post(route('portal.onboarding.store'), $this->payload([
            'objectives' => ['increase_revenue', 'generate_leads', 'brand_awareness', 'social_presence'],
            'priorities' => ['increase_revenue', 'generate_leads', 'brand_awareness', 'social_presence'],
        ]))->assertSessionHasErrors('priorities');

        $this->assertDatabaseMissing('client_profiles', ['user_id' => $user->id]);
    }

    public function test_priorities_must_come_from_the_selected_objectives(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], [], onboarded: false);

        $this->actingAs($user)->post(route('portal.onboarding.store'), $this->payload([
            'objectives' => ['increase_revenue'],
            'priorities' => ['generate_leads'],
        ]))->assertSessionHasErrors('priorities');

        $this->assertDatabaseMissing('client_profiles', ['user_id' => $user->id]);
    }

    public function test_other_business_type_requires_and_stores_a_manual_type(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], [], onboarded: false);

        $this->actingAs($user)->post(route('portal.onboarding.store'), $this->payload(['business_type' => 'other']))
            ->assertSessionHasErrors('business_type_other');

        $this->assertDatabaseMissing('client_profiles', ['user_id' => $user->id]);

        $this->actingAs($user)->post(route('portal.onboarding.store'), $this->payload([
            'business_type' => 'other',
            'business_type_other' => 'Agri-tech platform',
        ]))->assertRedirect(route('portal.dashboard'));

        $this->assertSame('Agri-tech platform', $user->fresh()->clientProfile->questionnaire['business_type_other']);
    }

    public function test_completed_user_skips_onboarding_and_lands_on_settings(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer]);

        $this->actingAs($user)->get(route('portal.onboarding.show'))
            ->assertRedirect(route('portal.settings.edit'));
    }

    public function test_settings_is_not_reachable_before_onboarding(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], [], onboarded: false);

        $this->actingAs($user)->get(route('portal.settings.edit'))
            ->assertRedirect(route('portal.onboarding.show'));

        $this->actingAs($user)->put(route('portal.settings.update'), $this->payload())
            ->assertRedirect(route('portal.onboarding.show'));
    }

    public function test_completed_client_can_update_profile_from_settings(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer]);
        $oldCompletedAt = $user->clientProfile->completed_at;

        $this->actingAs($user)->get(route('portal.settings.edit'))
            ->assertOk()
            ->assertSee('Profile settings')
            ->assertSee('Save changes');

        $this->actingAs($user)->put(route('portal.settings.update'), $this->payload([
            'name' => 'Riya S. Sharma',
            'phone' => '+91 90000 11111',
            'company_name' => 'Acme Holdings',
            'preferred_contact' => 'whatsapp',
            'business_type' => 'local',
        ]))
            ->assertRedirect(route('portal.settings.edit'))
            ->assertSessionHas('success');

        $profile = $user->fresh()->clientProfile;
        $this->assertSame('+91 90000 11111', $profile->phone);
        $this->assertSame('Acme Holdings', $profile->company_name);
        $this->assertSame('whatsapp', $profile->preferred_contact);
        $this->assertSame('local', $profile->business_type);
        $this->assertSame('Riya S. Sharma', $user->fresh()->name);
        $this->assertTrue($profile->completed_at->equalTo($oldCompletedAt));
    }

    public function test_each_client_only_ever_writes_their_own_profile(): void
    {
        $firstCustomer = $this->customer();
        $secondCustomer = $this->customer();

        $first = $this->portalUser([$firstCustomer], ['name' => 'First Client'], onboarded: false);
        $second = $this->portalUser([$secondCustomer], ['name' => 'Second Client'], onboarded: false);

        $this->actingAs($first)->post(route('portal.onboarding.store'), $this->payload(['company_name' => 'First Co']));
        $this->actingAs($second)->post(route('portal.onboarding.store'), $this->payload(['company_name' => 'Second Co']));

        $this->assertSame('First Co', $first->fresh()->clientProfile->company_name);
        $this->assertSame('Second Co', $second->fresh()->clientProfile->company_name);
        $this->assertSame(2, ClientProfile::count());
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Riya Sharma',
            'phone' => '+91 98765 43210',
            'designation' => 'Marketing Head',
            'business_type' => 'd2c',
            'company_name' => 'Acme Corp',
            'website' => 'https://acme.test',
            'gst_number' => '27AABCU9603R1ZM',
            'address' => '12 MG Road',
            'city' => 'Pune',
            'state' => 'Maharashtra',
            'postal_code' => '411001',
            'country' => 'India',
            'billing_name' => 'Accounts Team',
            'billing_email' => 'billing@acme.test',
            'billing_phone' => '+91 98765 00000',
            'preferred_contact' => 'email',
            'notes' => 'PO required on every invoice.',
            'owner_name' => 'Acme Pvt Ltd',
            'contact_person' => 'Riya Sharma',
            'business_email' => 'hello@acme.test',
            'whatsapp_number' => '+91 98765 43210',
            'instagram' => 'https://instagram.com/acme',
            'facebook' => 'https://facebook.com/acme',
            'linkedin' => 'https://linkedin.com/company/acme',
            'description' => 'Acme makes premium travel accessories for urban professionals.',
            'products_services' => 'Backpacks, luggage, and travel organisers.',
            'years_operating' => '4 years',
            'uniqueness' => 'Designed in-house with a lifetime warranty.',
            'ideal_customers' => 'Working professionals aged 25–40 in metro cities.',
            'business_goals' => 'Double online revenue and enter two new cities.',
            'objectives' => ['increase_revenue', 'brand_awareness'],
            'priorities' => ['increase_revenue'],
            'services' => ['social_media', 'paid_ads'],
            'monthly_budget' => '25k_50k',
            'ads_budget' => '25k_50k',
            'shoots' => 'yes',
            'previous_marketing' => 'yes',
            'previous_results' => 'Ran Meta ads at 2.4x ROAS for six months.',
            'expectations' => 'A clear plan with consistent execution.',
            'timeline' => '6 months',
            'success_90' => 'A predictable lead and sales pipeline.',
            'asset_logo' => 'https://drive.google.com/acme-logo',
            'competitors' => 'Brand A, Brand B',
            'competitor_websites' => 'branda.test, brandb.test',
            'competitor_instagram' => '@branda, @brandb',
            'inspiring_brands' => 'Brand C',
            'campaign_references' => 'Brand C travel campaign',
            'likes_about_brands' => 'Clean visuals and useful storytelling.',
            'dislikes' => 'Loud discount-led content.',
            'avoid_communication' => 'Avoid claiming we are the cheapest.',
            'primary_contact' => 'Acme Team',
            'approver' => 'Riya Sharma',
            'update_frequency' => 'weekly',
            'approval_turnaround' => '24_hours',
            'meeting_availability' => 'Weekdays after 4 PM',
            'upcoming_launches' => 'New luggage range in March.',
            'important_dates' => 'Founders Day in July.',
            'advertising_restrictions' => 'No celebrity endorsements.',
            'other_challenges' => 'Seasonality in sales.',
            'anything_else' => 'Excited to work together.',
        ], $overrides);
    }
}
