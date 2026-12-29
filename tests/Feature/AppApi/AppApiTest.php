<?php

namespace Tests\Feature\AppApi;

use App\Models\Invoice;
use App\Models\User;
use App\Rbac\Rbac;
use Tests\Feature\ClientPortal\ClientPortalTestCase;

class AppApiTest extends ClientPortalTestCase
{
    public function test_admin_can_login_and_read_every_admin_module(): void
    {
        $admin = $this->admin();

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $admin->email,
            'password' => 'password',
            'device_name' => 'phpunit',
        ])->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.role', 'admin');

        $token = $login->json('data.token');
        $this->assertNotEmpty($token);

        $headers = ['Authorization' => 'Bearer ' . $token];

        foreach ([
            '/api/v1/me',
            '/api/v1/admin/lookups',
            '/api/v1/admin/leads',
            '/api/v1/admin/customers',
            '/api/v1/admin/projects',
            '/api/v1/admin/tasks',
            '/api/v1/admin/invoices',
            '/api/v1/admin/expenses',
            '/api/v1/admin/content',
            '/api/v1/notifications',
        ] as $uri) {
            $this->withHeaders($headers)->getJson($uri)
                ->assertOk()
                ->assertJsonPath('success', true);
        }
    }

    public function test_staff_without_admin_or_client_role_cannot_use_the_app(): void
    {
        $user = User::factory()->create(['password' => bcrypt('password')]);

        $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertStatus(403)->assertJsonPath('success', false);
    }

    public function test_client_is_gated_until_onboarding_is_complete_then_can_browse(): void
    {
        $customer = $this->customer();
        $client = $this->portalUser([$customer], ['password' => bcrypt('password')], onboarded: false);

        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $client->email,
            'password' => 'password',
            'device_name' => 'android',
        ])->assertOk()
            ->assertJsonPath('data.role', 'client')
            ->assertJsonPath('data.onboarding_complete', false);

        $headers = ['Authorization' => 'Bearer ' . $login->json('data.token')];

        $this->withHeaders($headers)->getJson('/api/v1/client/overview')
            ->assertStatus(403)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'ONBOARDING_REQUIRED');

        $this->withHeaders($headers)->getJson('/api/v1/client/onboarding')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->withHeaders($headers)->postJson('/api/v1/client/onboarding', [
            'name' => 'Portal Client',
            'phone' => '+91 90000 00000',
            'business_type' => 'local',
            'company_name' => 'Portal Client Co',
            'billing_email' => 'billing@example.com',
            'preferred_contact' => 'email',
            'instagram' => 'https://instagram.com/portalclient',
            'facebook' => 'https://facebook.com/portalclient',
            'description' => 'We sell things locally.',
            'products_services' => 'Retail goods',
            'ideal_customers' => 'Neighbourhood shoppers',
            'business_goals' => 'Grow footfall and sales.',
            'objectives' => ['generate_leads'],
            'priorities' => ['generate_leads'],
            'services' => ['social_media'],
            'primary_contact' => 'Portal Client',
        ])->assertOk()
            ->assertJsonPath('data.onboarding_complete', true);

        $this->withHeaders($headers)->getJson('/api/v1/client/overview')
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->withHeaders($headers)->getJson('/api/v1/client/invoices')
            ->assertOk()
            ->assertJsonPath('success', true);
    }

    public function test_client_cannot_reach_admin_routes(): void
    {
        $customer = $this->customer();
        $client = $this->portalUser([$customer], ['password' => bcrypt('password')]);

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $client->email,
            'password' => 'password',
        ])->json('data.token');

        $this->withHeaders(['Authorization' => 'Bearer ' . $token])
            ->getJson('/api/v1/admin/leads')
            ->assertStatus(403);
    }

    public function test_client_only_sees_their_own_invoices(): void
    {
        $ownCustomer = $this->customer();
        $otherCustomer = $this->customer();
        $client = $this->portalUser([$ownCustomer], ['password' => bcrypt('password')]);

        $invoice = Invoice::create([
            'invoice_number' => 'INV-APP-0001',
            'customer_id' => $ownCustomer->id,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal' => 1000,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'total_amount' => 1000,
            'status' => 'sent',
            'created_by' => $this->staff->id,
        ]);
        $foreign = Invoice::create([
            'invoice_number' => 'INV-APP-0002',
            'customer_id' => $otherCustomer->id,
            'invoice_date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'subtotal' => 5000,
            'tax_amount' => 0,
            'discount_amount' => 0,
            'total_amount' => 5000,
            'status' => 'sent',
            'created_by' => $this->staff->id,
        ]);

        $token = $this->postJson('/api/v1/auth/login', [
            'email' => $client->email,
            'password' => 'password',
        ])->json('data.token');

        $headers = ['Authorization' => 'Bearer ' . $token];

        $this->withHeaders($headers)->getJson('/api/v1/client/invoices')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 1);

        $this->withHeaders($headers)->getJson('/api/v1/client/invoices/' . $invoice->id)->assertOk();
        $this->withHeaders($headers)->getJson('/api/v1/client/invoices/' . $foreign->id)->assertNotFound();
    }

    public function test_unauthenticated_requests_get_json_401(): void
    {
        $this->getJson('/api/v1/me')->assertStatus(401);
    }
}