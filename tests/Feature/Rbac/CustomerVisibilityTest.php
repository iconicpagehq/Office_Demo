<?php

namespace Tests\Feature\Rbac;

use App\Models\Customer;
use App\Models\User;
use App\Rbac\Rbac;
use Laravel\Sanctum\Sanctum;

class CustomerVisibilityTest extends RbacTestCase
{
    private function userWithRole(string $role, array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->assignRbacRole($role);

        return $user;
    }

    public function test_only_admin_and_sales_see_customers_and_sales_see_only_their_own(): void
    {
        $this->seedRbac();

        $admin = $this->userWithRole(Rbac::ADMIN_ROLE);
        $manager = $this->userWithRole('sales_manager');
        $rep = $this->userWithRole('sales', ['manager_id' => $manager->id]);
        $otherRep = $this->userWithRole('sales');

        $created = Customer::factory()->create(['created_by' => $rep->id]);
        $assigned = Customer::factory()->create(['created_by' => $admin->id, 'assigned_to' => $rep->id]);
        $someoneElses = Customer::factory()->create(['created_by' => $otherRep->id]);

        $visible = function (User $user) {
            Sanctum::actingAs($user);

            return collect($this->getJson('/api/customers')->assertOk()->json('data.data'))
                ->pluck('id')->sort()->values()->all();
        };

        $this->assertSame([$created->id, $assigned->id, $someoneElses->id], $visible($admin));
        $this->assertSame([$created->id, $assigned->id], $visible($rep));
        $this->assertSame([$created->id, $assigned->id], $visible($manager));
        $this->assertSame([$someoneElses->id], $visible($otherRep));

        Sanctum::actingAs($rep);
        $this->getJson("/api/customers/{$assigned->id}")->assertOk();
        $this->getJson("/api/customers/{$someoneElses->id}")->assertForbidden();

        foreach (['marketing', 'development', 'hr'] as $role) {
            Sanctum::actingAs($this->userWithRole($role));
            $this->getJson('/api/customers')->assertForbidden();
        }
    }
}
