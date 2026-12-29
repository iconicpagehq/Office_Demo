<?php

namespace Tests\Feature\ClientPortal;

use App\Mail\ResetPasswordOtpMail;
use App\Models\User;
use App\Rbac\Rbac;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

class ClientPortalPasswordLoginTest extends ClientPortalTestCase
{
    public function test_client_can_sign_in_with_email_and_password(): void
    {
        $customer = $this->customer();
        $client = $this->portalUser([$customer], [
            'email' => 'client@example.com',
            'password' => Hash::make('ClientPass123!'),
        ]);

        $response = $this->post(route('login'), [
            'email' => 'client@example.com',
            'password' => 'ClientPass123!',
            'account_type' => 'client',
        ]);

        $response->assertRedirect(route('portal.dashboard'));
        $this->assertAuthenticatedAs($client);
    }

    public function test_client_without_onboarding_is_sent_to_the_stepper(): void
    {
        $customer = $this->customer();
        $this->portalUser([$customer], [
            'email' => 'fresh-client@example.com',
            'password' => Hash::make('ClientPass123!'),
        ], onboarded: false);

        $this->post(route('login'), [
            'email' => 'fresh-client@example.com',
            'password' => 'ClientPass123!',
            'account_type' => 'client',
        ])->assertRedirect(route('portal.dashboard'));

        $this->get(route('portal.dashboard'))
            ->assertRedirect(route('portal.onboarding.show'));
    }

    public function test_inactive_client_cannot_sign_in(): void
    {
        $customer = $this->customer();
        $this->portalUser([$customer], [
            'email' => 'inactive-client@example.com',
            'password' => Hash::make('ClientPass123!'),
            'is_active' => false,
        ]);

        $response = $this->post(route('login'), [
            'email' => 'inactive-client@example.com',
            'password' => 'ClientPass123!',
            'account_type' => 'client',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    public function test_client_signs_in_with_username_and_no_email(): void
    {
        $this->portalUser([$this->customer()], [
            'username' => 'acme.client',
            'email' => null,
            'password' => Hash::make('Client@12345'),
        ]);

        $this->postJson('/api/v1/auth/login', ['email' => 'Acme.Client', 'password' => 'Client@12345'])
            ->assertOk()
            ->assertJsonPath('data.role', 'client')
            ->assertJsonPath('data.user.username', 'acme.client');

        $this->post(route('login'), ['email' => 'acme.client', 'password' => 'Client@12345'])
            ->assertRedirect(route('portal.dashboard'));
    }

    public function test_a_wrong_password_gets_no_token(): void
    {
        $this->portalUser([$this->customer()], [
            'email' => 'client@example.com',
            'password' => Hash::make('ClientPass123!'),
        ]);

        $this->postJson('/api/v1/auth/login', ['email' => 'client@example.com', 'password' => 'wrong-password'])
            ->assertUnauthorized()
            ->assertJsonPath('message', 'The provided credentials do not match our records.')
            ->assertJsonMissingPath('data.token');
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    public function test_client_signs_in_to_the_app_with_email_and_password(): void
    {
        $this->portalUser([$this->customer()], [
            'email' => 'client@example.com',
            'password' => Hash::make('ClientPass123!'),
        ]);

        $response = $this->postJson('/api/v1/auth/login', ['email' => 'client@example.com', 'password' => 'ClientPass123!'])
            ->assertOk()
            ->assertJsonPath('data.role', 'client')
            ->assertJsonPath('data.onboarding_complete', true);
        $this->assertNotEmpty($response->json('data.token'));
    }

    public function test_client_can_reset_password_with_email_otp(): void
    {
        Mail::fake();

        $customer = $this->customer();
        $client = $this->portalUser([$customer], [
            'email' => 'reset-client@example.com',
            'password' => Hash::make('OldClientPass123!'),
        ]);

        $this->post(route('password.email'), ['email' => $client->email])
            ->assertRedirect(route('password.reset', ['email' => $client->email]));

        $otp = null;
        Mail::assertSent(ResetPasswordOtpMail::class, function (ResetPasswordOtpMail $mail) use ($client, &$otp) {
            $mail->build();
            $otp = $mail->otp;

            return $mail->hasTo($client->email) && $mail->hasFrom('no-reply@iconicpages.com');
        });

        $this->assertNotNull($otp);

        $this->post(route('password.update'), [
            'email' => $client->email,
            'otp' => $otp,
            'password' => 'BrandNewClientPass999!',
            'password_confirmation' => 'BrandNewClientPass999!',
        ])->assertRedirect(route('portal.login'))->assertSessionHas('status');

        $this->get(route('portal.login'))
            ->assertSee('Your password has been successfully reset!');

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $client->email]);
        $this->assertTrue(Hash::check('BrandNewClientPass999!', $client->fresh()->password));

        $this->post(route('login'), [
            'email' => $client->email,
            'password' => 'BrandNewClientPass999!',
            'account_type' => 'client',
        ])->assertRedirect(route('portal.dashboard'));

        $this->assertAuthenticatedAs($client);
    }

    public function test_authenticated_client_is_redirected_to_portal_from_password_pages(): void
    {
        $customer = $this->customer();
        $client = $this->portalUser([$customer]);

        $this->actingAs($client)
            ->get(route('password.request'))
            ->assertRedirect(route('portal.dashboard'));

        $this->actingAs($client)
            ->get(route('password.reset'))
            ->assertRedirect(route('portal.dashboard'));
    }

    public function test_staff_login_still_lands_on_the_dashboard(): void
    {
        $staff = User::factory()->create([
            'email' => 'staff@example.com',
            'password' => Hash::make('StaffPass123!'),
        ]);
        $staff->assignRbacRole(Rbac::ADMIN_ROLE);

        $this->post(route('login'), [
            'email' => 'staff@example.com',
            'password' => 'StaffPass123!',
            'account_type' => 'staff',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($staff);
    }
}
