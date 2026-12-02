<?php

namespace Database\Seeders;

use App\Models\ClientProfile;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DemoPortalSeeder extends Seeder
{
    /**
     * Client contacts that can sign in to the portal.
     *
     * @var array<string, array{name: string, email: string, customer: string, designation: string, phone: string, company: string, website: string}>
     */
    public const CLIENTS = [
        'nova' => [
            'name' => 'Meera Shah',
            'email' => 'meera.portal@novaretail.example',
            'customer' => 'nova',
            'designation' => 'Marketing Head',
            'phone' => '+91 98200 11001',
            'company' => 'Nova Retail Pvt Ltd',
            'website' => 'https://novaretail.example',
        ],
        'apex' => [
            'name' => 'James Wilson',
            'email' => 'james.portal@apexfitness.example',
            'customer' => 'apex',
            'designation' => 'Founder',
            'phone' => '+91 98111 22002',
            'company' => 'Apex Fitness Studio',
            'website' => 'https://apexfitness.example',
        ],
    ];

    public function run(): void
    {
        foreach (self::CLIENTS as $client) {
            $user = User::updateOrCreate(
                ['email' => $client['email']],
                [
                    'name' => $client['name'],
                    'password' => Hash::make(DemoUserSeeder::PASSWORD),
                    'department' => null,
                    'designation' => null,
                    'manager_id' => null,
                    'is_active' => true,
                ]
            );

            if (empty($user->emp_id)) {
                $user->forceFill(['emp_id' => User::nextEmpId()])->saveQuietly();
            }

            if ($user->rbacRoleName() !== 'client_reporting') {
                $user->assignRbacRole('client_reporting');
            }

            ClientProfile::updateOrCreate(
                ['user_id' => $user->id],
                [
                    'phone' => $client['phone'],
                    'designation' => $client['designation'],
                    'business_type' => 'corporate',
                    'company_name' => $client['company'],
                    'website' => $client['website'],
                    'gst_number' => '27AABCD1234E1Z5',
                    'address' => 'Mumbai, Maharashtra',
                    'city' => 'Mumbai',
                    'state' => 'Maharashtra',
                    'postal_code' => '400069',
                    'country' => 'India',
                    'billing_name' => $client['company'],
                    'billing_email' => $client['email'],
                    'billing_phone' => $client['phone'],
                    'preferred_contact' => 'email',
                    'notes' => 'Demo client account created by the demo seeder.',
                    'completed_at' => now()->subDays(10),
                ]
            );

            $customer = Customer::where('email', DemoSalesSeeder::CUSTOMER_EMAILS[$client['customer']])->first();

            if ($customer) {
                $customer->forceFill(['portal_enabled' => true])->save();
                $customer->portalUsers()->syncWithoutDetaching([$user->id]);
            }
        }
    }
}