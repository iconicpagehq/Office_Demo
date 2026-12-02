<?php

namespace Database\Seeders;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\LeadActivity;
use App\Models\LeadFollowup;
use App\Models\LeadNote;
use App\Models\LeadSegment;
use App\Models\LeadStatusLog;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoSalesSeeder extends Seeder
{
    /**
     * @var array<string, string>
     */
    public const CUSTOMER_EMAILS = [
        'nova' => 'meera.shah@novaretail.example',
        'apex' => 'james.wilson@apexfitness.example',
        'sunrise' => 'kavita.rao@sunrisefoods.example',
        'bloom' => 'ritesh.jain@bloominteriors.example',
        'technova' => 'sanjay.kulkarni@technova.example',
        'urban' => 'fatima.sheikh@urbanthreads.example',
        'greenleaf' => 'aditya.deshmukh@greenleaf.example',
        'skyline' => 'neha.bansal@skylinerealty.example',
    ];

    public static function customerId(string $key): int
    {
        return (int) Customer::where('email', self::CUSTOMER_EMAILS[$key])->value('id');
    }

    public function run(): void
    {
        $salesManagerId = User::where('email', DemoUserSeeder::email('sales_manager'))->value('id') ?? 1;
        $adminId = User::where('email', 'admin@iconicpages.com')->value('id') ?? $salesManagerId;

        $customers = [
            'nova' => [
                'name' => 'Nova Retail Pvt Ltd',
                'email' => self::CUSTOMER_EMAILS['nova'],
                'phone' => '+91 98200 11001',
                'company' => 'Nova Retail',
                'brands' => 'Nova Living',
                'address' => '304, Lotus Corporate Park, Andheri East, Mumbai 400069',
                'designated_person' => 'Meera Shah',
                'portal_enabled' => true,
                'assigned' => 'sales_manager',
            ],
            'apex' => [
                'name' => 'Apex Fitness Studio',
                'email' => self::CUSTOMER_EMAILS['apex'],
                'phone' => '+91 98111 22002',
                'company' => 'Apex Fitness',
                'brands' => 'Apex Fitness',
                'address' => '12, Galleria Market, DLF Phase 4, Gurugram 122009',
                'designated_person' => 'James Wilson',
                'portal_enabled' => true,
                'assigned' => 'sales_exec',
            ],
            'sunrise' => [
                'name' => 'Sunrise Foods',
                'email' => self::CUSTOMER_EMAILS['sunrise'],
                'phone' => '+91 99000 33003',
                'company' => 'Sunrise Foods',
                'brands' => 'Sunrise Kitchen',
                'address' => 'Plot 8, MIDC Industrial Area, Pune 411019',
                'designated_person' => 'Kavita Rao',
                'portal_enabled' => false,
                'assigned' => 'sales_tl',
            ],
            'bloom' => [
                'name' => 'Bloom Interiors',
                'email' => self::CUSTOMER_EMAILS['bloom'],
                'phone' => '+91 98700 44004',
                'company' => 'Bloom Interiors',
                'brands' => 'Bloom Studio',
                'address' => '22, Linking Road, Bandra West, Mumbai 400050',
                'designated_person' => 'Ritesh Jain',
                'portal_enabled' => false,
                'assigned' => 'sales_exec',
            ],
            'technova' => [
                'name' => 'TechNova Solutions',
                'email' => self::CUSTOMER_EMAILS['technova'],
                'phone' => '+91 90900 55005',
                'company' => 'TechNova',
                'brands' => 'TechNova',
                'address' => '7th Floor, Cyber Hub, DLF Phase 2, Gurugram 122002',
                'designated_person' => 'Sanjay Kulkarni',
                'portal_enabled' => false,
                'assigned' => 'sales_tl',
            ],
            'urban' => [
                'name' => 'Urban Threads',
                'email' => self::CUSTOMER_EMAILS['urban'],
                'phone' => '+91 99880 66006',
                'company' => 'Urban Threads',
                'brands' => 'Urban Threads',
                'address' => '14, Commercial Street, Bengaluru 560001',
                'designated_person' => 'Fatima Sheikh',
                'portal_enabled' => false,
                'assigned' => 'sales_exec',
            ],
            'greenleaf' => [
                'name' => 'GreenLeaf Organics',
                'email' => self::CUSTOMER_EMAILS['greenleaf'],
                'phone' => '+91 97650 77007',
                'company' => 'GreenLeaf Organics',
                'brands' => 'GreenLeaf',
                'address' => 'Survey 45, Baner Road, Pune 411045',
                'designated_person' => 'Aditya Deshmukh',
                'portal_enabled' => false,
                'assigned' => 'sales_intern',
            ],
            'skyline' => [
                'name' => 'Skyline Realty',
                'email' => self::CUSTOMER_EMAILS['skyline'],
                'phone' => '+91 98990 88008',
                'company' => 'Skyline Realty',
                'brands' => 'Skyline Homes',
                'address' => '3rd Floor, Sector 44, Gurugram 122003',
                'designated_person' => 'Neha Bansal',
                'portal_enabled' => false,
                'assigned' => 'sales_exec',
            ],
        ];

        foreach ($customers as $customer) {
            $assignedId = User::where('email', DemoUserSeeder::email($customer['assigned']))->value('id') ?? $salesManagerId;

            Customer::updateOrCreate(
                ['email' => $customer['email']],
                [
                    'name' => $customer['name'],
                    'phone' => $customer['phone'],
                    'company' => $customer['company'],
                    'brands' => $customer['brands'],
                    'address' => $customer['address'],
                    'status' => 'active',
                    'portal_enabled' => $customer['portal_enabled'],
                    'designated_person' => $customer['designated_person'],
                    'assigned_to' => $assignedId,
                    'created_by' => $salesManagerId,
                ]
            );
        }

        $this->seedLeads($salesManagerId);
        $this->seedSegments($salesManagerId);
    }

    protected function seedLeads(int $salesManagerId): void
    {
        $leads = [
            ['key' => 'Ananya Rao', 'email' => 'ananya.rao@raotextiles.example', 'phone' => '+91 98200 10101', 'company' => 'Rao Textiles', 'source' => 'Website', 'status' => 'qualified', 'owner' => 'sales_exec', 'extra' => ['Interested In' => 'Social Media Management', 'Monthly Budget' => '25,000']],
            ['key' => 'Kabir Malhotra', 'email' => 'kabir@brightlabs.example', 'phone' => '+91 98200 10102', 'company' => 'Bright Labs', 'source' => 'Meta Ads', 'status' => 'new', 'owner' => 'sales_intern', 'extra' => ['Interested In' => 'Website Development']],
            ['key' => 'Isha Nair', 'email' => 'isha@nairdental.example', 'phone' => '+91 98200 10103', 'company' => 'Nair Dental Clinic', 'source' => 'Referral', 'status' => 'contacted', 'owner' => 'sales_exec', 'extra' => ['Referral By' => 'Nova Retail']],
            ['key' => 'Manav Gupta', 'email' => 'manav@guptaelectronics.example', 'phone' => '+91 98200 10104', 'company' => 'Gupta Electronics', 'source' => 'Google Ads', 'status' => 'qualified', 'owner' => 'sales_tl', 'extra' => ['Interested In' => 'Paid Ads Management', 'Monthly Budget' => '40,000']],
            ['key' => 'Tara Singh', 'email' => 'tara@tarastudio.example', 'phone' => '+91 98200 10105', 'company' => 'Tara Studio', 'source' => 'Instagram', 'status' => 'contacted', 'owner' => 'sales_exec', 'extra' => ['Interested In' => 'Brand Identity Design']],
            ['key' => 'Aditya Kulkarni', 'email' => 'aditya@kulkarniproducts.example', 'phone' => '+91 98200 10106', 'company' => 'Kulkarni Products', 'source' => 'Cold Call', 'status' => 'new', 'owner' => 'sales_intern', 'extra' => ['Interested In' => 'SEO Retainer']],
            ['key' => 'Riya Mehta', 'email' => 'riya@mehtaboutique.example', 'phone' => '+91 98200 10107', 'company' => 'Mehta Boutique', 'source' => 'Website', 'status' => 'converted', 'owner' => 'sales_tl', 'converted_to' => 'sunrise', 'extra' => ['Interested In' => 'Content Writing', 'Converted' => 'Yes']],
            ['key' => 'Harsh Vora', 'email' => 'harsh@voracafe.example', 'phone' => '+91 98200 10108', 'company' => 'Vora Cafe', 'source' => 'Meta Ads', 'status' => 'lost', 'owner' => 'sales_exec', 'extra' => ['Lost Reason' => 'Budget']],
            ['key' => 'Sneha Pillai', 'email' => 'sneha@pillaiwellness.example', 'phone' => '+91 98200 10109', 'company' => 'Pillai Wellness', 'source' => 'LinkedIn', 'status' => 'qualified', 'owner' => 'sales_tl', 'extra' => ['Interested In' => 'Social Media Management', 'Monthly Budget' => '30,000']],
            ['key' => 'Nikhil Bansal', 'email' => 'nikhil@bansalrealtors.example', 'phone' => '+91 98200 10110', 'company' => 'Bansal Realtors', 'source' => 'Referral', 'status' => 'contacted', 'owner' => 'sales_intern', 'extra' => ['Interested In' => 'Paid Ads Management']],
            ['key' => 'Farhan Sheikh', 'email' => 'farhan@sheikhgarments.example', 'phone' => '+91 98200 10111', 'company' => 'Sheikh Garments', 'source' => 'Google Ads', 'status' => 'new', 'owner' => 'sales_exec', 'extra' => ['Interested In' => 'Content Writing']],
            ['key' => 'Divya Menon', 'email' => 'divya@menonfoods.example', 'phone' => '+91 98200 10112', 'company' => 'Menon Foods', 'source' => 'Website', 'status' => 'lost', 'owner' => 'sales_tl', 'extra' => ['Lost Reason' => 'Chose in-house team']],
            ['key' => 'Yash Agarwal', 'email' => 'yash@agarwalcargo.example', 'phone' => '+91 98200 10113', 'company' => 'Agarwal Cargo', 'source' => 'Cold Call', 'status' => 'qualified', 'owner' => 'sales_exec', 'extra' => ['Interested In' => 'Website Development', 'Monthly Budget' => '1,50,000']],
            ['key' => 'Simran Kaur', 'email' => 'simran@kaurbeauty.example', 'phone' => '+91 98200 10114', 'company' => 'Kaur Beauty', 'source' => 'Instagram', 'status' => 'contacted', 'owner' => 'sales_tl', 'extra' => ['Interested In' => 'Social Media Management']],
            ['key' => 'Vivek Joshi', 'email' => 'vivek@joshipharma.example', 'phone' => '+91 98200 10115', 'company' => 'Joshi Pharma', 'source' => 'Meta Ads', 'status' => 'new', 'owner' => 'sales_intern', 'extra' => ['Interested In' => 'SEO Retainer']],
            ['key' => 'Alok Verma', 'email' => 'alok@vermahardware.example', 'phone' => '+91 98200 10116', 'company' => 'Verma Hardware', 'source' => 'Website', 'status' => 'converted', 'owner' => 'sales_exec', 'converted_to' => 'technova', 'extra' => ['Interested In' => 'SEO Retainer', 'Converted' => 'Yes']],
        ];

        $created = [];

        foreach ($leads as $data) {
            $ownerId = User::where('email', DemoUserSeeder::email($data['owner']))->value('id') ?? $salesManagerId;

            $lead = Lead::updateOrCreate(
                ['email' => $data['email']],
                [
                    'name' => $data['key'],
                    'phone' => $data['phone'],
                    'company' => $data['company'],
                    'source' => $data['source'],
                    'status' => $data['status'],
                    'assigned_to' => $ownerId,
                    'created_by' => $salesManagerId,
                    'extra_fields' => $data['extra'] ?? [],
                    'converted_to_customer_id' => isset($data['converted_to'])
                        ? self::customerId($data['converted_to'])
                        : null,
                ]
            );

            $created[$data['email']] = $lead->id;

            if (in_array($data['status'], ['contacted', 'qualified', 'converted'], true)) {
                LeadActivity::firstOrCreate(
                    ['lead_id' => $lead->id, 'activity_type' => 'status_changed', 'description' => 'Lead moved to '.ucfirst($data['status']).'.'],
                    ['user_id' => $ownerId, 'old_value' => 'new', 'new_value' => $data['status']]
                );
            }

            if ($data['status'] === 'converted') {
                LeadStatusLog::firstOrCreate(
                    ['lead_id' => $lead->id, 'new_status' => 'converted'],
                    ['changed_by' => $ownerId, 'old_status' => 'qualified', 'notes' => 'Converted into a customer account.']
                );
            }
        }

        $this->seedLeadNotes($created);
        $this->seedFollowups($created);
    }

    protected function seedLeadNotes(array $leadIds): void
    {
        $salesExecId = User::where('email', DemoUserSeeder::email('sales_exec'))->value('id');
        $salesTlId = User::where('email', DemoUserSeeder::email('sales_tl'))->value('id');

        $notes = [
            ['email' => 'ananya.rao@raotextiles.example', 'user' => $salesExecId, 'text' => 'Wants a 3-month social media pilot starting December. Shared the proposal deck.', 'internal' => false],
            ['email' => 'manav@guptaelectronics.example', 'user' => $salesTlId, 'text' => 'Decision maker is the founder. Budget confirmed at 40k/month; waiting on GST details.', 'internal' => true],
            ['email' => 'isha@nairdental.example', 'user' => $salesExecId, 'text' => 'Prefers calls after 6 PM. Interested in local SEO plus Instagram.', 'internal' => false],
            ['email' => 'sneha@pillaiwellness.example', 'user' => $salesTlId, 'text' => 'Asked for a fitness-studio case study. Shared the Apex results summary.', 'internal' => false],
            ['email' => 'yash@agarwalcargo.example', 'user' => $salesExecId, 'text' => 'Needs a website revamp before their January trade show. Timeline is tight.', 'internal' => true],
        ];

        foreach ($notes as $note) {
            $leadId = $leadIds[$note['email']] ?? null;

            if (! $leadId || ! $note['user']) {
                continue;
            }

            LeadNote::firstOrCreate(
                ['lead_id' => $leadId, 'note' => $note['text']],
                ['user_id' => $note['user'], 'is_internal' => $note['internal']]
            );

            LeadActivity::firstOrCreate(
                ['lead_id' => $leadId, 'activity_type' => 'note_added', 'description' => 'Note added on the lead.'],
                ['user_id' => $note['user']]
            );
        }
    }

    protected function seedFollowups(array $leadIds): void
    {
        $salesExecId = User::where('email', DemoUserSeeder::email('sales_exec'))->value('id');
        $salesTlId = User::where('email', DemoUserSeeder::email('sales_tl'))->value('id');
        $salesInternId = User::where('email', DemoUserSeeder::email('sales_intern'))->value('id');

        $followups = [
            ['email' => 'riya@mehtaboutique.example', 'user' => $salesTlId, 'date' => '2026-11-24 15:00:00', 'type' => 'call', 'status' => 'completed', 'description' => 'Closing call — confirmed content writing scope for December.', 'completed_at' => '2026-11-24 15:35:00'],
            ['email' => 'isha@nairdental.example', 'user' => $salesExecId, 'date' => '2026-12-01 11:30:00', 'type' => 'call', 'status' => 'pending', 'description' => 'Discuss local SEO package and Instagram calendar.'],
            ['email' => 'manav@guptaelectronics.example', 'user' => $salesTlId, 'date' => '2026-12-02 16:00:00', 'type' => 'meeting', 'status' => 'pending', 'description' => 'Proposal walkthrough with the founder.', 'meeting_link' => 'https://meet.google.com/demo-gupta-elect'],
            ['email' => 'sneha@pillaiwellness.example', 'user' => $salesTlId, 'date' => '2026-11-26 12:00:00', 'type' => 'call', 'status' => 'completed', 'description' => 'Shared case study and pricing. Follow up next week.', 'completed_at' => '2026-11-26 12:20:00'],
            ['email' => 'nikhil@bansalrealtors.example', 'user' => $salesInternId, 'date' => '2026-12-03 10:00:00', 'type' => 'email', 'status' => 'pending', 'description' => 'Send the paid-ads audit template.'],
            ['email' => 'simran@kaurbeauty.example', 'user' => $salesTlId, 'date' => '2026-12-01 17:00:00', 'type' => 'visit', 'status' => 'pending', 'description' => 'Studio visit to review current Instagram grid.'],
        ];

        foreach ($followups as $followup) {
            $leadId = $leadIds[$followup['email']] ?? null;

            if (! $leadId || ! $followup['user']) {
                continue;
            }

            $values = [
                'user_id' => $followup['user'],
                'description' => $followup['description'],
                'status' => $followup['status'],
                'completed_at' => $followup['completed_at'] ?? null,
                'meeting_link' => $followup['meeting_link'] ?? null,
            ];

            if ($followup['type'] === 'meeting') {
                $values['meeting_platform'] = 'meet';
            }

            LeadFollowup::updateOrCreate(
                [
                    'lead_id' => $leadId,
                    'followup_date' => $followup['date'],
                    'followup_type' => $followup['type'],
                ],
                $values
            );
        }
    }

    protected function seedSegments(int $salesManagerId): void
    {
        $segments = [
            [
                'name' => 'High-intent qualified leads',
                'description' => 'Qualified leads the sales team is actively closing.',
                'rules' => [
                    'groups' => [[
                        ['field' => 'status', 'operator' => 'in', 'value' => ['qualified']],
                    ]],
                ],
            ],
            [
                'name' => 'Website enquiries',
                'description' => 'Leads that arrived through the website contact form.',
                'rules' => [
                    'groups' => [[
                        ['field' => 'source', 'operator' => 'in', 'value' => ['Website']],
                    ]],
                ],
            ],
        ];

        foreach ($segments as $segment) {
            LeadSegment::updateOrCreate(
                ['name' => $segment['name'], 'created_by' => $salesManagerId],
                [
                    'description' => $segment['description'],
                    'rules' => $segment['rules'],
                    'is_shared' => true,
                    'last_count' => null,
                ]
            );
        }
    }
}