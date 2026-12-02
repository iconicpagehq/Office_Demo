<?php

namespace Database\Seeders;

use App\Models\InternalTicket;
use App\Models\Project;
use App\Models\Service;
use App\Models\Task;
use App\Models\TaskActivityLog;
use App\Models\TaskAssignment;
use App\Models\TaskComment;
use App\Models\User;
use Illuminate\Database\Seeder;

class DemoProjectSeeder extends Seeder
{
    /**
     * @var array<string, array{rate: float, frequency: string, description: string}>
     */
    public const SERVICES = [
        'Social Media Management' => ['rate' => 25000.00, 'frequency' => 'monthly', 'description' => 'Monthly content calendar, design, publishing and engagement.'],
        'SEO Retainer' => ['rate' => 30000.00, 'frequency' => 'monthly', 'description' => 'Technical SEO, keyword clusters and on-page optimisation.'],
        'Website Development' => ['rate' => 150000.00, 'frequency' => 'one-time', 'description' => 'Design-to-code website build with CMS and analytics.'],
        'Brand Identity Design' => ['rate' => 75000.00, 'frequency' => 'one-time', 'description' => 'Logo, colour palette, typography and brand guidelines.'],
        'Content Writing' => ['rate' => 20000.00, 'frequency' => 'monthly', 'description' => 'Blogs, captions, email copy and landing page content.'],
        'Paid Ads Management' => ['rate' => 18000.00, 'frequency' => 'monthly', 'description' => 'Meta and Google Ads setup, optimisation and reporting.'],
        'Monthly Performance Report' => ['rate' => 5000.00, 'frequency' => 'monthly', 'description' => 'Consolidated channel performance and next-month plan.'],
    ];

    public static function serviceId(string $name): ?int
    {
        return Service::where('name', $name)->value('id');
    }

    public static function projectId(string $title): ?int
    {
        return Project::where('title', $title)->value('id');
    }

    private const CUSTOMER_NAMES = [
        'nova' => 'Nova Retail Pvt Ltd',
        'apex' => 'Apex Fitness Studio',
        'sunrise' => 'Sunrise Foods',
        'bloom' => 'Bloom Interiors',
        'technova' => 'TechNova Solutions',
        'urban' => 'Urban Threads',
        'greenleaf' => 'GreenLeaf Organics',
        'skyline' => 'Skyline Realty',
    ];

    public function run(): void
    {
        $adminId = User::where('email', 'admin@iconicpages.com')->value('id') ?? 1;

        foreach (self::SERVICES as $name => $service) {
            Service::updateOrCreate(
                ['name' => $name],
                [
                    'description' => $service['description'],
                    'rate' => $service['rate'],
                    'frequency' => $service['frequency'],
                    'is_active' => true,
                    'created_by' => $adminId,
                ]
            );
        }

        $projects = [
            'Nova Social Growth' => ['customer' => 'nova', 'department' => 'marketing', 'status' => 'active', 'color' => 'violet', 'due' => 20, 'client_visible' => true],
            'Apex Website Redesign' => ['customer' => 'apex', 'department' => 'development', 'status' => 'active', 'color' => 'sky', 'due' => 35, 'client_visible' => true],
            'Sunrise Brand Refresh' => ['customer' => 'sunrise', 'department' => 'marketing', 'status' => 'active', 'color' => 'amber', 'due' => 15, 'client_visible' => false],
            'TechNova SEO Sprint' => ['customer' => 'technova', 'department' => 'sales', 'status' => 'active', 'color' => 'emerald', 'due' => 10, 'client_visible' => false],
            'Bloom Lead Gen Campaign' => ['customer' => 'bloom', 'department' => 'sales', 'status' => 'active', 'color' => 'rose', 'due' => 25, 'client_visible' => false],
            'Urban Store Launch' => ['customer' => 'urban', 'department' => 'development', 'status' => 'on_hold', 'color' => 'indigo', 'due' => 40, 'client_visible' => false],
            'GreenLeaf Website Revamp' => ['customer' => 'greenleaf', 'department' => 'development', 'status' => 'completed', 'color' => 'emerald', 'due' => -20, 'client_visible' => false],
        ];

        $managerByDepartment = [
            'sales' => 'sales_manager',
            'marketing' => 'marketing_manager',
            'development' => 'development_manager',
            'hr' => 'hr_manager',
        ];

        foreach ($projects as $title => $project) {
            $managerId = User::where('email', DemoUserSeeder::email($managerByDepartment[$project['department']]))->value('id') ?? $adminId;

            Project::updateOrCreate(
                ['title' => $title],
                [
                    'description' => $title.' — managed by the '.ucfirst($project['department']).' team.',
                    'client_name' => self::CUSTOMER_NAMES[$project['customer']] ?? ucfirst($project['customer']),
                    'customer_id' => DemoSalesSeeder::customerId($project['customer']),
                    'department' => $project['department'],
                    'status' => $project['status'],
                    'color' => $project['color'],
                    'due_date' => now()->addDays($project['due'])->toDateString(),
                    'client_visible' => $project['client_visible'],
                    'client_update' => $project['client_visible'] ? 'Work is on track. Latest update shared with the client.' : null,
                    'client_updated_at' => $project['client_visible'] ? now()->subDay() : null,
                    'created_by' => $managerId,
                ]
            );
        }

        $this->seedTasks();
        $this->seedTaskDetails();
        $this->seedTickets();
    }

    protected function seedTasks(): void
    {
        $adminId = User::where('email', 'admin@iconicpages.com')->value('id') ?? 1;

        $tasks = [
            // Nova Social Growth (marketing)
            ['project' => 'Nova Social Growth', 'title' => 'Plan November content calendar', 'owner' => 'marketing_exec', 'priority' => 'high', 'status' => 'completed', 'start' => -20, 'due' => -12, 'progress' => 100],
            ['project' => 'Nova Social Growth', 'title' => 'Design Diwali carousel creatives', 'owner' => 'marketing_exec', 'priority' => 'high', 'status' => 'in_review', 'start' => -8, 'due' => -1, 'progress' => 90, 'review' => true],
            ['project' => 'Nova Social Growth', 'title' => 'Shoot product reel for Nova Living', 'owner' => 'marketing_intern', 'priority' => 'medium', 'status' => 'in_progress', 'start' => -5, 'due' => 4, 'progress' => 45],
            ['project' => 'Nova Social Growth', 'title' => 'Publish weekly Instagram stories', 'owner' => 'marketing_intern', 'priority' => 'low', 'status' => 'open', 'start' => 0, 'due' => 7, 'progress' => 0],

            // Apex Website Redesign (development)
            ['project' => 'Apex Website Redesign', 'title' => 'Wireframe booking flow', 'owner' => 'dev_senior', 'priority' => 'high', 'status' => 'completed', 'start' => -30, 'due' => -18, 'progress' => 100],
            ['project' => 'Apex Website Redesign', 'title' => 'Build responsive homepage', 'owner' => 'dev_mid', 'priority' => 'critical', 'status' => 'in_progress', 'start' => -12, 'due' => 6, 'progress' => 60],
            ['project' => 'Apex Website Redesign', 'title' => 'Integrate Razorpay checkout', 'owner' => 'dev_senior', 'priority' => 'high', 'status' => 'in_progress', 'start' => -8, 'due' => 10, 'progress' => 35],
            ['project' => 'Apex Website Redesign', 'title' => 'QA on mobile browsers', 'owner' => 'dev_intern', 'priority' => 'medium', 'status' => 'open', 'start' => 2, 'due' => 14, 'progress' => 0],

            // Sunrise Brand Refresh (marketing)
            ['project' => 'Sunrise Brand Refresh', 'title' => 'Logo exploration round 2', 'owner' => 'marketing_exec', 'priority' => 'high', 'status' => 'rework', 'start' => -14, 'due' => -2, 'progress' => 70, 'review' => true, 'rework_notes' => 'Client wants a warmer palette and a simpler mark.'],
            ['project' => 'Sunrise Brand Refresh', 'title' => 'Packaging mockups', 'owner' => 'marketing_intern', 'priority' => 'medium', 'status' => 'in_review', 'start' => -6, 'due' => 3, 'progress' => 85, 'review' => true],
            ['project' => 'Sunrise Brand Refresh', 'title' => 'Brand guidelines document', 'owner' => 'marketing_exec', 'priority' => 'low', 'status' => 'open', 'start' => -3, 'due' => -4, 'progress' => 10],

            // TechNova SEO Sprint (sales + development)
            ['project' => 'TechNova SEO Sprint', 'title' => 'Technical SEO audit', 'owner' => 'dev_senior', 'priority' => 'high', 'status' => 'completed', 'start' => -18, 'due' => -9, 'progress' => 100],
            ['project' => 'TechNova SEO Sprint', 'title' => 'Keyword cluster mapping', 'owner' => 'sales_exec', 'priority' => 'medium', 'status' => 'completed', 'start' => -15, 'due' => -7, 'progress' => 100],
            ['project' => 'TechNova SEO Sprint', 'title' => 'On-page optimisation batch 1', 'owner' => 'dev_mid', 'priority' => 'high', 'status' => 'blocked', 'start' => -5, 'due' => 5, 'progress' => 20],

            // Bloom Lead Gen Campaign (sales)
            ['project' => 'Bloom Lead Gen Campaign', 'title' => 'Launch Meta lead ads', 'owner' => 'sales_exec', 'priority' => 'critical', 'status' => 'in_progress', 'start' => -6, 'due' => -2, 'progress' => 55],
            ['project' => 'Bloom Lead Gen Campaign', 'title' => 'Weekly lead quality review', 'owner' => 'sales_manager', 'priority' => 'medium', 'status' => 'open', 'start' => 0, 'due' => 5, 'progress' => 0],
            ['project' => 'Bloom Lead Gen Campaign', 'title' => 'Landing page copy approval', 'owner' => 'sales_tl', 'priority' => 'medium', 'status' => 'on_hold', 'start' => -2, 'due' => 8, 'progress' => 25],

            // Urban Store Launch (development)
            ['project' => 'Urban Store Launch', 'title' => 'Set up Shopify theme', 'owner' => 'dev_mid', 'priority' => 'high', 'status' => 'in_progress', 'start' => -10, 'due' => 12, 'progress' => 40],
            ['project' => 'Urban Store Launch', 'title' => 'Payment gateway test', 'owner' => 'dev_senior', 'priority' => 'high', 'status' => 'open', 'start' => 5, 'due' => 20, 'progress' => 0],
            ['project' => 'Urban Store Launch', 'title' => 'Go-live checklist', 'owner' => 'dev_senior', 'priority' => 'low', 'status' => 'cancelled', 'start' => 10, 'due' => 25, 'progress' => 0],

            // GreenLeaf Website Revamp (completed project)
            ['project' => 'GreenLeaf Website Revamp', 'title' => 'Final client handover', 'owner' => 'dev_senior', 'priority' => 'medium', 'status' => 'completed', 'start' => -35, 'due' => -22, 'progress' => 100],
        ];

        foreach ($tasks as $data) {
            $project = Project::where('title', $data['project'])->first();

            if (! $project) {
                continue;
            }

            $ownerId = User::where('email', DemoUserSeeder::email($data['owner']))->value('id') ?? $adminId;
            $creatorId = $project->created_by ?? $adminId;

            $dueDate = now()->addDays($data['due'])->toDateString();

            $task = Task::updateOrCreate(
                ['project_id' => $project->id, 'title' => $data['title']],
                [
                    'assigned_to' => $ownerId,
                    'assigned_by' => $creatorId,
                    'department' => $project->department,
                    'description' => $data['title'].' for '.$project->title.'.',
                    'expected_outcomes' => 'Deliverable reviewed and approved by the project owner.',
                    'priority' => $data['priority'],
                    'status' => $data['status'],
                    'start_date' => now()->addDays($data['start'])->toDateString(),
                    'due_date' => $dueDate,
                    'progress' => $data['progress'],
                    'review_required' => $data['review'] ?? false,
                    'rework_notes' => $data['rework_notes'] ?? null,
                    'rework_count' => isset($data['rework_notes']) ? 1 : 0,
                    'completed_at' => $data['status'] === 'completed' ? now()->addDays($data['due'])->toDateTimeString() : null,
                ]
            );

            TaskAssignment::firstOrCreate(
                ['task_id' => $task->id, 'assigned_to' => $ownerId],
                [
                    'assigned_by' => $creatorId,
                    'notes' => 'Initial assignment',
                    'assigned_at' => now()->subDays(15),
                ]
            );

            TaskActivityLog::firstOrCreate(
                ['task_id' => $task->id, 'action' => 'created'],
                ['user_id' => $creatorId, 'comment' => 'Task created from the demo dataset.']
            );
        }
    }

    protected function seedTaskDetails(): void
    {
        $comments = [
            ['task' => 'Design Diwali carousel creatives', 'user' => 'marketing_manager', 'comment' => 'Slides 3 and 4 need the offer callout in a stronger colour.'],
            ['task' => 'Build responsive homepage', 'user' => 'development_manager', 'comment' => 'Please test the hero section at 360px before moving to the pricing block.'],
            ['task' => 'Logo exploration round 2', 'user' => 'marketing_manager', 'comment' => 'Client feedback added to the task notes — warmer palette, simpler mark.'],
            ['task' => 'Launch Meta lead ads', 'user' => 'sales_manager', 'comment' => 'Bump the daily budget to ₹1,500 once the first 20 leads are verified.'],
            ['task' => 'On-page optimisation batch 1', 'user' => 'dev_mid', 'comment' => 'Waiting on CMS access from the client before the meta templates can go live.'],
        ];

        foreach ($comments as $comment) {
            $task = Task::where('title', $comment['task'])->first();
            $user = User::where('email', DemoUserSeeder::email($comment['user']))->first();

            if (! $task || ! $user) {
                continue;
            }

            TaskComment::firstOrCreate(
                ['task_id' => $task->id, 'comment' => $comment['comment']],
                ['user_id' => $user->id]
            );
        }
    }

    protected function seedTickets(): void
    {
        $adminId = User::where('email', 'admin@iconicpages.com')->value('id') ?? 1;

        $tickets = [
            [
                'subject' => 'Need staging server credentials',
                'user' => 'dev_intern',
                'task' => 'QA on mobile browsers',
                'category' => 'missing_resources',
                'priority' => 'high',
                'status' => 'in_review',
                'description' => 'I cannot start mobile QA without access to the Apex staging server. The credentials shared last week have expired.',
            ],
            [
                'subject' => 'Diwali creatives approval pending for five days',
                'user' => 'marketing_intern',
                'task' => 'Design Diwali carousel creatives',
                'category' => 'manager_blocker',
                'priority' => 'urgent',
                'status' => 'open',
                'description' => 'The carousel has been in review since Monday. The publishing window closes this week, so I need a decision or written feedback.',
            ],
            [
                'subject' => 'Laptop replacement request',
                'user' => 'sales_intern',
                'task' => null,
                'category' => 'other',
                'priority' => 'medium',
                'status' => 'resolved',
                'description' => 'My assigned laptop battery lasts under an hour, which makes client calls difficult.',
                'response' => 'Approved. HR has arranged a replacement laptop; collect it from the IT desk.',
                'resolved_at' => now()->subDays(7),
            ],
        ];

        foreach ($tickets as $ticket) {
            $user = User::where('email', DemoUserSeeder::email($ticket['user']))->first();

            if (! $user) {
                continue;
            }

            $taskId = $ticket['task'] ? Task::where('title', $ticket['task'])->value('id') : null;

            InternalTicket::updateOrCreate(
                ['subject' => $ticket['subject']],
                [
                    'user_id' => $user->id,
                    'task_id' => $taskId,
                    'category' => $ticket['category'],
                    'priority' => $ticket['priority'],
                    'description' => $ticket['description'],
                    'status' => $ticket['status'],
                    'is_confidential' => true,
                    'admin_response' => $ticket['response'] ?? null,
                    'resolved_by' => $ticket['status'] === 'resolved' ? $adminId : null,
                    'resolved_at' => $ticket['resolved_at'] ?? null,
                ]
            );
        }
    }
}

