<?php

namespace App\Http\Controllers\ClientPortal;

use App\Http\Controllers\Controller;
use App\Models\ClientProfile;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OnboardingController extends Controller
{
    /**
     * Questionnaire-only answers stored in the JSON column, in display order.
     *
     * @var array<int, string>
     */
    private const TEXT_ANSWERS = [
        'owner_name',
        'contact_person',
        'business_email',
        'whatsapp_number',
        'business_type_other',
        'instagram',
        'facebook',
        'linkedin',
        'youtube',
        'description',
        'products_services',
        'years_operating',
        'uniqueness',
        'ideal_customers',
        'business_goals',
        'monthly_budget',
        'ads_budget',
        'shoots',
        'previous_marketing',
        'previous_results',
        'expectations',
        'timeline',
        'success_90',
        'asset_logo',
        'asset_brand_guidelines',
        'asset_company_profile',
        'asset_catalogue',
        'asset_product_images',
        'asset_previous_creatives',
        'asset_campaign_reports',
        'asset_testimonials',
        'competitors',
        'competitor_websites',
        'competitor_instagram',
        'inspiring_brands',
        'campaign_references',
        'likes_about_brands',
        'dislikes',
        'avoid_communication',
        'primary_contact',
        'approver',
        'update_frequency',
        'approval_turnaround',
        'meeting_availability',
        'upcoming_launches',
        'important_dates',
        'advertising_restrictions',
        'other_challenges',
        'anything_else',
    ];

    public function show(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if ($user->clientProfile?->completed_at !== null) {
            return redirect()->route('portal.settings.edit');
        }

        return view('client_portal.onboarding.show', $this->viewData($user, 'onboarding'));
    }

    public function store(Request $request): RedirectResponse
    {
        $user = $request->user();

        $this->persist($request, $user, markComplete: true);

        return redirect()
            ->route('portal.dashboard')
            ->with('success', 'Your profile is ready. Welcome to your client portal.');
    }

    public function settings(Request $request): View
    {
        return view('client_portal.onboarding.show', $this->viewData($request->user(), 'settings'));
    }

    public function update(Request $request): RedirectResponse
    {
        $this->persist($request, $request->user(), markComplete: false);

        return redirect()
            ->route('portal.settings.edit')
            ->with('success', 'Profile updated.');
    }

    /**
     * Reusable for the mobile app API: validates and saves the full profile.
     */
    /**
     * Questionnaire options and saved answers for the mobile onboarding form.
     *
     * @return array<string, mixed>
     */
    public function options(User $user): array
    {
        $profile = $user->clientProfile;

        return [
            'business_types' => config('client_onboarding.business_types'),
            'objectives' => config('client_onboarding.objectives'),
            'services' => config('client_onboarding.services'),
            'budgets' => config('client_onboarding.budgets'),
            'channels' => config('client_onboarding.channels'),
            'update_frequencies' => config('client_onboarding.update_frequencies'),
            'approval_turnarounds' => config('client_onboarding.approval_turnarounds'),
            'shoots' => config('client_onboarding.shoots'),
            'previous_marketing' => config('client_onboarding.previous_marketing'),
            'completed' => $profile?->completed_at !== null,
            'current_step' => (int) ($profile?->current_step ?? 0),
            'answers' => $profile?->questionnaire ?? [],
            'profile' => $profile ? [
                'phone' => $profile->phone,
                'designation' => $profile->designation,
                'business_type' => $profile->business_type,
                'company_name' => $profile->company_name,
                'website' => $profile->website,
                'gst_number' => $profile->gst_number,
                'address' => $profile->address,
                'city' => $profile->city,
                'state' => $profile->state,
                'postal_code' => $profile->postal_code,
                'country' => $profile->country,
                'billing_name' => $profile->billing_name,
                'billing_email' => $profile->billing_email,
                'billing_phone' => $profile->billing_phone,
                'preferred_contact' => $profile->preferred_contact,
                'notes' => $profile->notes,
            ] : null,
        ];
    }

    public function persist(Request $request, User $user, bool $markComplete): void
    {
        $types = array_keys(config('client_onboarding.business_types'));
        $objectives = array_keys(config('client_onboarding.objectives'));
        $services = array_keys(config('client_onboarding.services'));

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'phone' => ['required', 'string', 'max:30'],
            'designation' => ['nullable', 'string', 'max:100'],
            'business_type' => ['required', Rule::in($types)],
            'business_type_other' => ['nullable', 'string', 'max:150', 'required_if:business_type,other'],
            'company_name' => ['required', 'string', 'max:150'],
            'website' => ['nullable', 'string', 'max:255'],
            'gst_number' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
            'billing_name' => ['nullable', 'string', 'max:150'],
            'billing_email' => ['required', 'email', 'max:255'],
            'billing_phone' => ['nullable', 'string', 'max:30'],
            'preferred_contact' => ['required', Rule::in(array_keys(config('client_onboarding.channels')))],
            'notes' => ['nullable', 'string', 'max:1000'],

            'owner_name' => ['nullable', 'string', 'max:150'],
            'contact_person' => ['nullable', 'string', 'max:150'],
            'business_email' => ['nullable', 'email', 'max:255'],
            'whatsapp_number' => ['nullable', 'string', 'max:30'],
            'instagram' => ['required', 'string', 'max:255'],
            'facebook' => ['required', 'string', 'max:255'],
            'linkedin' => ['nullable', 'string', 'max:255'],
            'youtube' => ['nullable', 'string', 'max:255'],
            'description' => ['required', 'string', 'max:2000'],
            'products_services' => ['required', 'string', 'max:2000'],
            'years_operating' => ['nullable', 'string', 'max:100'],
            'uniqueness' => ['nullable', 'string', 'max:1000'],
            'ideal_customers' => ['required', 'string', 'max:2000'],
            'business_goals' => ['required', 'string', 'max:2000'],
            'objectives' => ['required', 'array', 'min:1'],
            'objectives.*' => [Rule::in($objectives)],
            'priorities' => ['required', 'array', 'min:1', 'max:3'],
            'priorities.*' => [Rule::in($objectives)],
            'services' => ['required', 'array', 'min:1'],
            'services.*' => [Rule::in($services)],
            'monthly_budget' => ['nullable', Rule::in(array_keys(config('client_onboarding.budgets')))],
            'ads_budget' => ['nullable', Rule::in(array_keys(config('client_onboarding.budgets')))],
            'shoots' => ['nullable', Rule::in(array_keys(config('client_onboarding.shoots')))],
            'previous_marketing' => ['nullable', Rule::in(array_keys(config('client_onboarding.previous_marketing')))],
            'previous_results' => ['nullable', 'string', 'max:2000'],
            'expectations' => ['nullable', 'string', 'max:2000'],
            'timeline' => ['nullable', 'string', 'max:150'],
            'success_90' => ['nullable', 'string', 'max:2000'],
            'asset_logo' => ['nullable', 'string', 'max:500'],
            'asset_brand_guidelines' => ['nullable', 'string', 'max:500'],
            'asset_company_profile' => ['nullable', 'string', 'max:500'],
            'asset_catalogue' => ['nullable', 'string', 'max:500'],
            'asset_product_images' => ['nullable', 'string', 'max:500'],
            'asset_previous_creatives' => ['nullable', 'string', 'max:500'],
            'asset_campaign_reports' => ['nullable', 'string', 'max:500'],
            'asset_testimonials' => ['nullable', 'string', 'max:500'],
            'competitors' => ['nullable', 'string', 'max:1000'],
            'competitor_websites' => ['nullable', 'string', 'max:1000'],
            'competitor_instagram' => ['nullable', 'string', 'max:1000'],
            'inspiring_brands' => ['nullable', 'string', 'max:1000'],
            'campaign_references' => ['nullable', 'string', 'max:1000'],
            'likes_about_brands' => ['nullable', 'string', 'max:1000'],
            'dislikes' => ['nullable', 'string', 'max:1000'],
            'avoid_communication' => ['nullable', 'string', 'max:1000'],
            'primary_contact' => ['required', 'string', 'max:150'],
            'approver' => ['nullable', 'string', 'max:150'],
            'update_frequency' => ['nullable', Rule::in(array_keys(config('client_onboarding.update_frequencies')))],
            'approval_turnaround' => ['nullable', Rule::in(array_keys(config('client_onboarding.approval_turnarounds')))],
            'meeting_availability' => ['nullable', 'string', 'max:500'],
            'upcoming_launches' => ['nullable', 'string', 'max:1000'],
            'important_dates' => ['nullable', 'string', 'max:1000'],
            'advertising_restrictions' => ['nullable', 'string', 'max:1000'],
            'other_challenges' => ['nullable', 'string', 'max:1000'],
            'anything_else' => ['nullable', 'string', 'max:2000'],
        ]);

        if (array_diff($validated['priorities'], $validated['objectives']) !== []) {
            throw ValidationException::withMessages([
                'priorities' => 'Choose your top priorities from the objectives you selected.',
            ]);
        }

        $questions = config("client_onboarding.business_types.{$validated['business_type']}.questions", []);
        $businessRules = [];

        foreach ($questions as $key => $definition) {
            $businessRules["business.{$validated['business_type']}_{$key}"] = $definition['type'] === 'select'
                ? ['nullable', Rule::in(array_keys($definition['options']))]
                : ['nullable', 'string', 'max:1000'];
        }

        $request->validate($businessRules);

        $business = [];
        foreach (array_keys($questions) as $key) {
            $value = $request->input("business.{$validated['business_type']}_{$key}");
            if (filled($value)) {
                $business[$key] = trim((string) $value);
            }
        }

        $questionnaire = [];
        foreach (self::TEXT_ANSWERS as $key) {
            $value = $validated[$key] ?? null;
            $questionnaire[$key] = is_string($value) && trim($value) === '' ? null : $value;
        }
        $questionnaire['business'] = $business;
        $questionnaire['objectives'] = array_values(array_unique($validated['objectives']));
        $questionnaire['priorities'] = array_values(array_unique($validated['priorities']));
        $questionnaire['services'] = array_values(array_unique($validated['services']));

        if ($validated['name'] !== $user->name) {
            $user->forceFill(['name' => $validated['name']])->save();
        }

        $profile = ClientProfile::firstOrNew(['user_id' => $user->id]);
        $profile->fill([
            'phone' => $validated['phone'],
            'designation' => $validated['designation'] ?? null,
            'business_type' => $validated['business_type'],
            'company_name' => $validated['company_name'],
            'website' => $validated['website'] ?? null,
            'gst_number' => $validated['gst_number'] ?? null,
            'address' => $validated['address'] ?? null,
            'city' => $validated['city'] ?? null,
            'state' => $validated['state'] ?? null,
            'postal_code' => $validated['postal_code'] ?? null,
            'country' => $validated['country'] ?? null,
            'billing_name' => $validated['billing_name'] ?? null,
            'billing_email' => $validated['billing_email'],
            'billing_phone' => $validated['billing_phone'] ?? null,
            'preferred_contact' => $validated['preferred_contact'],
            'notes' => $validated['notes'] ?? null,
            'questionnaire' => $questionnaire,
        ]);

        if ($markComplete && $profile->completed_at === null) {
            $profile->completed_at = now();
            $profile->cooldown_until = now()->addDays(7);
            $profile->current_step = 6;
        }

        $profile->save();
    }

    /**
     * Save partial onboarding progress and the client's current step without requiring all fields.
     */
    public function persistDraft(Request $request, User $user): ClientProfile
    {
        $types = array_keys(config('client_onboarding.business_types'));
        $objectives = array_keys(config('client_onboarding.objectives'));
        $services = array_keys(config('client_onboarding.services'));

        $validated = $request->validate([
            'current_step' => ['nullable', 'integer', 'min:0', 'max:6'],
            'name' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30'],
            'designation' => ['nullable', 'string', 'max:100'],
            'business_type' => ['nullable', Rule::in($types)],
            'business_type_other' => ['nullable', 'string', 'max:150'],
            'company_name' => ['nullable', 'string', 'max:150'],
            'website' => ['nullable', 'string', 'max:255'],
            'gst_number' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'state' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],
            'billing_name' => ['nullable', 'string', 'max:150'],
            'billing_email' => ['nullable', 'string', 'max:255'],
            'billing_phone' => ['nullable', 'string', 'max:30'],
            'preferred_contact' => ['nullable', Rule::in(array_keys(config('client_onboarding.channels')))],
            'notes' => ['nullable', 'string', 'max:1000'],

            'owner_name' => ['nullable', 'string', 'max:150'],
            'contact_person' => ['nullable', 'string', 'max:150'],
            'business_email' => ['nullable', 'string', 'max:255'],
            'whatsapp_number' => ['nullable', 'string', 'max:30'],
            'instagram' => ['nullable', 'string', 'max:255'],
            'facebook' => ['nullable', 'string', 'max:255'],
            'linkedin' => ['nullable', 'string', 'max:255'],
            'youtube' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'products_services' => ['nullable', 'string', 'max:2000'],
            'years_operating' => ['nullable', 'string', 'max:100'],
            'uniqueness' => ['nullable', 'string', 'max:1000'],
            'ideal_customers' => ['nullable', 'string', 'max:2000'],
            'business_goals' => ['nullable', 'string', 'max:2000'],
            'objectives' => ['nullable', 'array'],
            'objectives.*' => [Rule::in($objectives)],
            'priorities' => ['nullable', 'array', 'max:3'],
            'priorities.*' => [Rule::in($objectives)],
            'services' => ['nullable', 'array'],
            'services.*' => [Rule::in($services)],
            'monthly_budget' => ['nullable', Rule::in(array_keys(config('client_onboarding.budgets')))],
            'ads_budget' => ['nullable', Rule::in(array_keys(config('client_onboarding.budgets')))],
            'shoots' => ['nullable', Rule::in(array_keys(config('client_onboarding.shoots')))],
            'previous_marketing' => ['nullable', Rule::in(array_keys(config('client_onboarding.previous_marketing')))],
            'previous_results' => ['nullable', 'string', 'max:2000'],
            'expectations' => ['nullable', 'string', 'max:2000'],
            'timeline' => ['nullable', 'string', 'max:150'],
            'success_90' => ['nullable', 'string', 'max:2000'],
            'asset_logo' => ['nullable', 'string', 'max:500'],
            'asset_brand_guidelines' => ['nullable', 'string', 'max:500'],
            'asset_company_profile' => ['nullable', 'string', 'max:500'],
            'asset_catalogue' => ['nullable', 'string', 'max:500'],
            'asset_product_images' => ['nullable', 'string', 'max:500'],
            'asset_previous_creatives' => ['nullable', 'string', 'max:500'],
            'asset_campaign_reports' => ['nullable', 'string', 'max:500'],
            'asset_testimonials' => ['nullable', 'string', 'max:500'],
            'competitors' => ['nullable', 'string', 'max:1000'],
            'competitor_websites' => ['nullable', 'string', 'max:1000'],
            'competitor_instagram' => ['nullable', 'string', 'max:1000'],
            'inspiring_brands' => ['nullable', 'string', 'max:1000'],
            'campaign_references' => ['nullable', 'string', 'max:1000'],
            'likes_about_brands' => ['nullable', 'string', 'max:1000'],
            'dislikes' => ['nullable', 'string', 'max:1000'],
            'avoid_communication' => ['nullable', 'string', 'max:1000'],
            'primary_contact' => ['nullable', 'string', 'max:150'],
            'approver' => ['nullable', 'string', 'max:150'],
            'update_frequency' => ['nullable', Rule::in(array_keys(config('client_onboarding.update_frequencies')))],
            'approval_turnaround' => ['nullable', Rule::in(array_keys(config('client_onboarding.approval_turnarounds')))],
            'meeting_availability' => ['nullable', 'string', 'max:500'],
            'upcoming_launches' => ['nullable', 'string', 'max:1000'],
            'important_dates' => ['nullable', 'string', 'max:1000'],
            'advertising_restrictions' => ['nullable', 'string', 'max:1000'],
            'other_challenges' => ['nullable', 'string', 'max:1000'],
            'anything_else' => ['nullable', 'string', 'max:2000'],
        ]);

        $businessType = $validated['business_type'] ?? null;
        $business = [];

        if ($businessType) {
            $questions = config("client_onboarding.business_types.{$businessType}.questions", []);
            $businessRules = [];

            foreach ($questions as $key => $definition) {
                $businessRules["business.{$businessType}_{$key}"] = $definition['type'] === 'select'
                    ? ['nullable', Rule::in(array_keys($definition['options']))]
                    : ['nullable', 'string', 'max:1000'];
            }

            $request->validate($businessRules);

            foreach (array_keys($questions) as $key) {
                $value = $request->input("business.{$businessType}_{$key}");
                if (filled($value)) {
                    $business[$key] = trim((string) $value);
                }
            }
        }

        $profile = ClientProfile::firstOrNew(['user_id' => $user->id]);
        $existingQuestionnaire = is_array($profile->questionnaire) ? $profile->questionnaire : [];

        $questionnaire = $existingQuestionnaire;
        foreach (self::TEXT_ANSWERS as $key) {
            if (array_key_exists($key, $validated)) {
                $value = $validated[$key];
                $questionnaire[$key] = is_string($value) && trim($value) === '' ? null : $value;
            }
        }

        if ($businessType) {
            $questionnaire['business'] = $business;
        }

        if (array_key_exists('objectives', $validated)) {
            $questionnaire['objectives'] = array_values(array_unique($validated['objectives'] ?? []));
        }
        if (array_key_exists('priorities', $validated)) {
            $selectedObjectives = $questionnaire['objectives'] ?? [];
            $questionnaire['priorities'] = array_values(array_intersect(
                array_unique($validated['priorities'] ?? []),
                $selectedObjectives
            ));
        }
        if (array_key_exists('services', $validated)) {
            $questionnaire['services'] = array_values(array_unique($validated['services'] ?? []));
        }

        $name = trim((string) ($validated['name'] ?? ''));
        if ($name !== '' && $name !== $user->name) {
            $user->forceFill(['name' => $name])->save();
        }

        $profile->fill([
            'phone' => $validated['phone'] ?? $profile->phone,
            'designation' => $validated['designation'] ?? $profile->designation,
            'business_type' => $businessType ?? $profile->business_type,
            'company_name' => $validated['company_name'] ?? $profile->company_name,
            'website' => $validated['website'] ?? $profile->website,
            'gst_number' => $validated['gst_number'] ?? $profile->gst_number,
            'address' => $validated['address'] ?? $profile->address,
            'city' => $validated['city'] ?? $profile->city,
            'state' => $validated['state'] ?? $profile->state,
            'postal_code' => $validated['postal_code'] ?? $profile->postal_code,
            'country' => $validated['country'] ?? $profile->country,
            'billing_name' => $validated['billing_name'] ?? $profile->billing_name,
            'billing_email' => $validated['billing_email'] ?? $profile->billing_email,
            'billing_phone' => $validated['billing_phone'] ?? $profile->billing_phone,
            'preferred_contact' => $validated['preferred_contact'] ?? $profile->preferred_contact,
            'notes' => $validated['notes'] ?? $profile->notes,
            'questionnaire' => $questionnaire,
        ]);

        if (array_key_exists('current_step', $validated) && $validated['current_step'] !== null) {
            $profile->current_step = (int) $validated['current_step'];
        } elseif ($profile->current_step === null) {
            $profile->current_step = 0;
        }

        $profile->save();

        return $profile;
    }

    /**
     * @return array<string, mixed>
     */
    private function viewData(User $user, string $mode): array
    {
        $profile = $user->clientProfile ?? new ClientProfile(['user_id' => $user->id]);
        $questionnaire = $profile->questionnaire ?? [];

        return [
            'mode' => $mode,
            'user' => $user,
            'profile' => $profile,
            'answers' => $questionnaire,
            'savedBusinessType' => $profile->business_type,
            'businessAnswers' => $questionnaire['business'] ?? [],
            'businessTypes' => config('client_onboarding.business_types'),
            'objectives' => config('client_onboarding.objectives'),
            'services' => config('client_onboarding.services'),
            'budgets' => config('client_onboarding.budgets'),
            'channels' => config('client_onboarding.channels'),
            'updateFrequencies' => config('client_onboarding.update_frequencies'),
            'approvalTurnarounds' => config('client_onboarding.approval_turnarounds'),
            'shootsOptions' => config('client_onboarding.shoots'),
            'previousMarketingOptions' => config('client_onboarding.previous_marketing'),
            'steps' => [
                ['title' => 'About you', 'caption' => 'Your contact details'],
                ['title' => 'Business', 'caption' => 'Brand, links & type'],
                ['title' => 'Goals & budget', 'caption' => 'Objectives & services'],
                ['title' => 'Brand & market', 'caption' => 'Assets & competitors'],
                ['title' => 'Review', 'caption' => 'Communication & finish'],
            ],
        ];
    }
}
