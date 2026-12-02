<?php

namespace Tests\Feature\ClientPortal;

use App\Models\User;
use App\Rbac\Rbac;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as GoogleUser;

class ClientPortalGoogleAuthTest extends ClientPortalTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('services.google.enabled', true);
        config()->set('services.google.client_id', 'test-client-id');
        config()->set('services.google.client_secret', 'test-client-secret');
    }

    public function test_verified_provisioned_google_user_is_linked_and_authenticated_without_token_storage(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], [
            'name' => 'Portal Client',
            'email' => 'Client@Example.com',
            'email_verified_at' => null,
        ]);

        $this->fakeGoogle([
            'id' => 'google-subject-123',
            'email' => 'client@example.com',
            'email_verified' => true,
            'token' => 'secret-access-token',
            'refreshToken' => 'secret-refresh-token',
        ]);

        $this->get(route('portal.auth.google.callback'))
            ->assertRedirect(route('portal.dashboard'));

        $this->assertAuthenticatedAs($user);
        $user->refresh();
        $this->assertSame('google-subject-123', $user->google_id);
        $this->assertNotNull($user->email_verified_at);
        $this->assertFalse(Schema::hasColumn('users', 'google_token'));
        $this->assertFalse(Schema::hasColumn('users', 'google_refresh_token'));
        $this->assertDatabaseHas('audit_logs', [
            'user_id' => $user->id,
            'action' => 'portal_google_login',
            'module' => 'auth',
        ]);
    }

    public function test_unknown_google_email_never_creates_an_account(): void
    {
        $userCount = User::count();
        $this->fakeGoogle([
            'id' => 'unknown-subject',
            'email' => 'unknown@example.com',
            'email_verified' => true,
        ]);

        $this->get(route('portal.auth.google.callback'))
            ->assertRedirect(route('portal.login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertSame($userCount, User::count());
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'portal_google_login_failed',
            'module' => 'auth',
        ]);
    }

    public function test_unverified_google_email_cannot_link_or_sign_in(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer], ['email_verified_at' => null]);
        $this->fakeGoogle([
            'id' => 'unverified-subject',
            'email' => $user->email,
            'email_verified' => false,
        ]);

        $this->get(route('portal.auth.google.callback'))
            ->assertRedirect(route('portal.login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertNull($user->refresh()->google_id);
        $this->assertNull($user->email_verified_at);
    }

    public function test_google_identity_conflict_is_rejected(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer]);
        $user->forceFill(['google_id' => 'different-subject'])->save();
        $this->fakeGoogle([
            'id' => 'new-subject',
            'email' => $user->email,
            'email_verified' => true,
        ]);

        $this->get(route('portal.auth.google.callback'))
            ->assertRedirect(route('portal.login'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertSame('different-subject', $user->refresh()->google_id);
    }

    public function test_staff_inactive_and_disabled_customer_accounts_cannot_use_google_portal_login(): void
    {
        $disabledCustomer = $this->customer(['portal_enabled' => false]);
        $users = [
            $this->staff,
            $this->portalUser([$disabledCustomer]),
            $this->portalUser([$this->customer()], ['is_active' => false]),
            $this->portalUser([]),
        ];

        foreach ($users as $index => $user) {
            $this->fakeGoogle([
                'id' => 'denied-subject-' . $index,
                'email' => $user->email,
                'email_verified' => true,
            ]);

            $this->get(route('portal.auth.google.callback'))
                ->assertRedirect(route('portal.login'))
                ->assertSessionHasErrors('email');

            $this->assertGuest();
            $this->assertNull($user->refresh()->google_id);
        }
    }

    public function test_client_password_login_lands_on_portal_while_staff_routes_stay_blocked(): void
    {
        $customer = $this->customer();
        $user = $this->portalUser([$customer]);

        $this->post(route('login'), [
            'email' => $user->email,
            'password' => 'password',
            'account_type' => 'client',
        ])->assertRedirect(route('portal.dashboard'));

        $this->assertAuthenticatedAs($user);

        $this->actingAs($user)->get(route('profile.show'))
            ->assertRedirect(route('portal.dashboard'));
        $this->actingAs($user)->getJson(route('notifications.index'))
            ->assertForbidden();
    }

    public function test_inactive_portal_session_is_logged_out_and_no_membership_returns_404(): void
    {
        $inactive = $this->portalUser([$this->customer()], ['is_active' => false]);

        $this->actingAs($inactive)->get(route('portal.dashboard'))
            ->assertRedirect(route('portal.login'));
        $this->assertGuest();

        $unassigned = $this->portalUser([]);
        $this->actingAs($unassigned)->get(route('portal.dashboard'))
            ->assertNotFound()
            ->assertPrivateHeader();
    }

    public function test_staff_login_page_offers_staff_and_client_sign_in_choices(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee('How would you like to sign in?')
            ->assertSee('Staff member')
            ->assertSee('Client')
            ->assertSee('Continue with Google')
            ->assertSee(route('portal.auth.google.redirect'), false);
    }

    public function test_portal_login_offers_email_password_and_hides_google_when_unconfigured(): void
    {
        config()->set('services.google.enabled', false);

        $this->get(route('portal.login'))
            ->assertOk()
            ->assertSee('name="email"', false)
            ->assertSee('name="password"', false)
            ->assertSee('Google sign-in is currently unavailable')
            ->assertDontSee(route('portal.auth.google.redirect'), false);
    }

    public function test_client_reporting_role_contains_only_the_portal_view_permission(): void
    {
        $role = \Spatie\Permission\Models\Role::findByName(Rbac::CLIENT_REPORTING_ROLE);

        $this->assertSame(['client_reporting.view'], $role->permissions->pluck('name')->sort()->values()->all());
    }

    private function fakeGoogle(array $attributes): void
    {
        Socialite::fake('google', GoogleUser::fake(array_merge([
            'id' => 'google-subject',
            'name' => 'Google Client',
            'email' => 'client@example.com',
            'email_verified' => true,
        ], $attributes)));
    }
}
