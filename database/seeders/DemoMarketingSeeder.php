<?php

namespace Database\Seeders;

use App\Models\Brand;
use App\Models\ContentActivityLog;
use App\Models\ContentApproval;
use App\Models\ContentPost;
use App\Models\Lead;
use App\Models\LeadSegment;
use App\Models\MarketingCampaign;
use App\Models\MarketingCampaignRecipient;
use App\Models\MarketingTemplate;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class DemoMarketingSeeder extends Seeder
{
    public function run(): void
    {
        $managerId = User::where('email', DemoUserSeeder::email('marketing_manager'))->value('id') ?? 1;
        $execId = User::where('email', DemoUserSeeder::email('marketing_exec'))->value('id') ?? $managerId;
        $internId = User::where('email', DemoUserSeeder::email('marketing_intern'))->value('id') ?? $execId;

        $brands = $this->seedBrands($managerId);
        $this->seedSocialAccounts($brands, $managerId);
        $this->seedContent($brands, $managerId, $execId, $internId);
        $this->seedEmailMarketing($managerId);
    }

    /**
     * @return array<string, Brand>
     */
    protected function seedBrands(int $managerId): array
    {
        $definitions = [
            'nova' => ['name' => 'Nova Living', 'slug' => 'nova-living', 'website' => 'https://novaretail.example', 'industry' => 'Home & Lifestyle', 'color' => 'violet'],
            'apex' => ['name' => 'Apex Fitness', 'slug' => 'apex-fitness', 'website' => 'https://apexfitness.example', 'industry' => 'Fitness & Wellness', 'color' => 'sky'],
            'sunrise' => ['name' => 'Sunrise Kitchen', 'slug' => 'sunrise-kitchen', 'website' => 'https://sunrisefoods.example', 'industry' => 'Food & Beverage', 'color' => 'amber'],
            'bloom' => ['name' => 'Bloom Studio', 'slug' => 'bloom-studio', 'website' => 'https://bloominteriors.example', 'industry' => 'Interiors', 'color' => 'rose'],
            'urban' => ['name' => 'Urban Threads', 'slug' => 'urban-threads', 'website' => 'https://urbanthreads.example', 'industry' => 'Fashion', 'color' => 'indigo'],
        ];

        $brands = [];

        foreach ($definitions as $key => $brand) {
            $brands[$key] = Brand::updateOrCreate(
                ['slug' => $brand['slug']],
                [
                    'customer_id' => DemoSalesSeeder::customerId($key),
                    'name' => $brand['name'],
                    'website' => $brand['website'],
                    'industry' => $brand['industry'],
                    'description' => $brand['name'].' social media and content programme.',
                    'color' => $brand['color'],
                    'is_active' => true,
                    'created_by' => $managerId,
                ]
            );
        }

        return $brands;
    }

    /**
     * @param  array<string, Brand>  $brands
     */
    protected function seedSocialAccounts(array $brands, int $managerId): void
    {
        $accounts = [
            'nova' => [
                ['platform' => 'instagram', 'username' => '@novaliving'],
                ['platform' => 'facebook', 'username' => 'novaliving'],
                ['platform' => 'linkedin', 'username' => 'nova-retail'],
            ],
            'apex' => [
                ['platform' => 'instagram', 'username' => '@apexfitness'],
                ['platform' => 'facebook', 'username' => 'apexfitnessstudio'],
            ],
            'sunrise' => [
                ['platform' => 'instagram', 'username' => '@sunrisekitchen'],
                ['platform' => 'facebook', 'username' => 'sunrisekitchen'],
            ],
            'bloom' => [
                ['platform' => 'instagram', 'username' => '@bloomstudio'],
                ['platform' => 'linkedin', 'username' => 'bloom-interiors'],
            ],
            'urban' => [
                ['platform' => 'instagram', 'username' => '@urbanthreads'],
                ['platform' => 'facebook', 'username' => 'urbanthreads'],
            ],
        ];

        foreach ($accounts as $brandKey => $rows) {
            $brand = $brands[$brandKey] ?? null;

            if (! $brand) {
                continue;
            }

            foreach ($rows as $row) {
                $handle = ltrim($row['username'], '@');

                SocialAccount::updateOrCreate(
                    [
                        'brand_id' => $brand->id,
                        'platform' => $row['platform'],
                        'username' => $row['username'],
                    ],
                    [
                        'customer_id' => $brand->customer_id,
                        'account_name' => $brand->name,
                        'profile_url' => 'https://'.$row['platform'].'.com/'.$handle,
                        'connection_status' => 'connected',
                        'is_active' => true,
                        'created_by' => $managerId,
                    ]
                );
            }
        }
    }

    /**
     * @param  array<string, Brand>  $brands
     */
    protected function seedContent(array $brands, int $managerId, int $execId, int $internId): void
    {
        $posts = [
            ['brand' => 'nova', 'title' => 'Nova Living Diwali carousel', 'type' => 'carousel', 'status' => 'published', 'day' => -6, 'caption' => 'Light up your home with the Nova Living festive edit.', 'hashtags' => '#NovaLiving #DiwaliDecor #FestiveHome', 'owner' => 'marketing_exec', 'client' => true],
            ['brand' => 'nova', 'title' => 'Festive gifting reel', 'type' => 'reel_short', 'status' => 'scheduled', 'day' => 3, 'caption' => 'Five gifts under ₹2,000 that everyone will love.', 'hashtags' => '#GiftingIdeas #NovaLiving', 'owner' => 'marketing_intern', 'client' => true],
            ['brand' => 'nova', 'title' => 'Living room styling tips', 'type' => 'single_image', 'status' => 'pending_review', 'day' => 6, 'caption' => 'Three styling changes that make a room feel bigger.', 'hashtags' => '#HomeStyling #InteriorTips', 'owner' => 'marketing_exec', 'client' => false],
            ['brand' => 'nova', 'title' => 'Customer story: the Kapoor home', 'type' => 'carousel', 'status' => 'in_creation', 'day' => 10, 'caption' => 'A full home makeover with Nova Living.', 'hashtags' => '#NovaStories #HomeMakeover', 'owner' => 'marketing_intern', 'client' => false],
            ['brand' => 'nova', 'title' => 'Weekend sale announcement', 'type' => 'single_image', 'status' => 'published', 'day' => -12, 'caption' => '48 hours only — up to 30% off selected furniture.', 'hashtags' => '#WeekendSale #NovaLiving', 'owner' => 'marketing_exec', 'client' => true],

            ['brand' => 'apex', 'title' => 'New batch starting Monday', 'type' => 'single_image', 'status' => 'published', 'day' => -4, 'caption' => 'A new strength batch starts Monday. Six spots left.', 'hashtags' => '#ApexFitness #StrengthTraining', 'owner' => 'marketing_exec', 'client' => true],
            ['brand' => 'apex', 'title' => 'Transformation Tuesday', 'type' => 'reel_short', 'status' => 'scheduled', 'day' => 2, 'caption' => 'Twelve weeks of consistency — see the difference.', 'hashtags' => '#TransformationTuesday #ApexFitness', 'owner' => 'marketing_intern', 'client' => true],
            ['brand' => 'apex', 'title' => 'Trainer spotlight: James', 'type' => 'story', 'status' => 'changes_requested', 'day' => 5, 'caption' => 'Meet James — our head strength coach.', 'hashtags' => '#TrainerSpotlight #ApexFitness', 'owner' => 'marketing_intern', 'client' => false],

            ['brand' => 'sunrise', 'title' => 'Diwali sweets hamper', 'type' => 'carousel', 'status' => 'published', 'day' => -7, 'caption' => 'Traditional sweets, packed for gifting.', 'hashtags' => '#SunriseKitchen #DiwaliHamper', 'owner' => 'marketing_exec', 'client' => false],
            ['brand' => 'sunrise', 'title' => 'Recipe: 5-minute poha', 'type' => 'reel_short', 'status' => 'scheduled', 'day' => 4, 'caption' => 'Breakfast in five minutes with Sunrise Kitchen poha mix.', 'hashtags' => '#QuickRecipes #SunriseKitchen', 'owner' => 'marketing_intern', 'client' => false],
            ['brand' => 'sunrise', 'title' => 'Behind the kitchen', 'type' => 'video', 'status' => 'idea', 'day' => 12, 'caption' => 'A look inside the production kitchen.', 'hashtags' => '#BehindTheScenes #SunriseKitchen', 'owner' => 'marketing_intern', 'client' => false],

            ['brand' => 'bloom', 'title' => 'Before / after: Bandra apartment', 'type' => 'carousel', 'status' => 'published', 'day' => -9, 'caption' => 'A 2BHK transformed into a calm, light-filled home.', 'hashtags' => '#BloomStudio #BeforeAfter', 'owner' => 'marketing_exec', 'client' => false],
            ['brand' => 'bloom', 'title' => '5 lighting mistakes', 'type' => 'single_image', 'status' => 'pending_review', 'day' => 3, 'caption' => 'Five lighting mistakes that make interiors feel flat.', 'hashtags' => '#InteriorDesign #LightingTips', 'owner' => 'marketing_exec', 'client' => false],

            ['brand' => 'urban', 'title' => 'Winter collection drop', 'type' => 'carousel', 'status' => 'scheduled', 'day' => 1, 'caption' => 'The winter collection is here — layers, neutrals, comfort.', 'hashtags' => '#UrbanThreads #WinterCollection', 'owner' => 'marketing_intern', 'client' => false],
            ['brand' => 'urban', 'title' => 'Styling the Oversized Blazer', 'type' => 'reel_short', 'status' => 'in_creation', 'day' => 8, 'caption' => 'Three ways to style our oversized blazer.', 'hashtags' => '#StyleTips #UrbanThreads', 'owner' => 'marketing_exec', 'client' => false],
            ['brand' => 'urban', 'title' => 'Customer haul reel', 'type' => 'reel_short', 'status' => 'idea', 'day' => 14, 'caption' => 'Reposting our favourite customer haul.', 'hashtags' => '#CustomerLove #UrbanThreads', 'owner' => 'marketing_intern', 'client' => false],
        ];

        $ownerEmails = [
            'marketing_exec' => DemoUserSeeder::email('marketing_exec'),
            'marketing_intern' => DemoUserSeeder::email('marketing_intern'),
        ];

        foreach ($posts as $data) {
            $brand = $brands[$data['brand']] ?? null;

            if (! $brand) {
                continue;
            }

            $ownerId = User::where('email', $ownerEmails[$data['owner']] ?? '')->value('id') ?? $execId;
            $scheduledAt = now()->addDays($data['day'])->setTime(11, 0);
            $published = $data['status'] === 'published';

            $post = ContentPost::updateOrCreate(
                ['brand_id' => $brand->id, 'title' => $data['title']],
                [
                    'client_id' => $brand->customer_id,
                    'post_type' => $data['type'],
                    'caption' => $data['caption'],
                    'hashtags' => $data['hashtags'],
                    'scheduled_at' => $scheduledAt,
                    'timezone' => 'Asia/Kolkata',
                    'content_creator_id' => $execId,
                    'assigned_to' => $ownerId,
                    'reviewer_id' => $managerId,
                    'internal_notes' => 'Demo content item created by the seeder.',
                    'approval_required' => true,
                    'status' => $data['status'],
                    'client_visible' => $data['client'] && $published,
                    'published_at' => $published ? $scheduledAt : null,
                    'published_url' => $published ? 'https://instagram.com/p/demo-'.Str::slug($data['title']) : null,
                    'published_by' => $published ? $managerId : null,
                    'created_by' => $managerId,
                ]
            );

            ContentActivityLog::firstOrCreate(
                ['content_post_id' => $post->id, 'action' => 'created'],
                ['user_id' => $managerId, 'description' => 'Post created.', 'created_at' => now()->subDays(14)]
            );

            if ($published || in_array($data['status'], ['scheduled', 'approved'], true)) {
                ContentApproval::firstOrCreate(
                    ['content_post_id' => $post->id, 'action' => 'approved'],
                    [
                        'reviewer_id' => $managerId,
                        'comment' => 'Approved — ready to publish.',
                        'created_at' => now()->subDays(5),
                    ]
                );
            }

            if ($data['status'] === 'changes_requested') {
                ContentApproval::firstOrCreate(
                    ['content_post_id' => $post->id, 'action' => 'changes_requested'],
                    [
                        'reviewer_id' => $managerId,
                        'comment' => 'Please tighten the hook and add captions for silent viewing.',
                        'created_at' => now()->subDays(2),
                    ]
                );
            }

            if ($published) {
                ContentActivityLog::firstOrCreate(
                    ['content_post_id' => $post->id, 'action' => 'published'],
                    ['user_id' => $managerId, 'description' => 'Post published.', 'created_at' => $scheduledAt]
                );
            }
        }
    }

    protected function seedEmailMarketing(int $managerId): void
    {
        $salesManagerId = User::where('email', DemoUserSeeder::email('sales_manager'))->value('id') ?? $managerId;

        $templates = [
            'Meeting Invite' => [
                'description' => 'Sent when a follow-up meeting is booked from the lead screen.',
                'subject' => 'Quick call to take this forward, {{lead_name}}',
                'body' => '<p>Hi {{lead_name}},</p><p>Thanks for your time. I would like to walk you through how we can help {{company}} — would a 20-minute call this week work?</p><p>Best,<br>{{sender_name}}</p>',
                'event' => MarketingTemplate::EVENT_MEETING_INVITE,
            ],
            'Follow-up Nudge' => [
                'description' => 'A short nudge when a lead has gone quiet.',
                'subject' => 'Following up on our conversation',
                'body' => '<p>Hi {{lead_name}},</p><p>Just checking in on the proposal I shared. Happy to answer any questions or adjust the scope for {{company}}.</p><p>Best,<br>{{sender_name}}</p>',
                'event' => MarketingTemplate::EVENT_NUDGE,
            ],
            'Post-Meeting Thank You' => [
                'description' => 'Sent after a meeting with a short recap.',
                'subject' => 'Great speaking with you, {{lead_name}}',
                'body' => '<p>Hi {{lead_name}},</p><p>Thank you for the conversation today. I have noted the next steps and will share the updated plan shortly.</p><p>Best,<br>{{sender_name}}</p>',
                'event' => MarketingTemplate::EVENT_AFTER_MEETING,
            ],
        ];

        $templateModels = [];

        foreach ($templates as $name => $template) {
            $templateModels[$name] = MarketingTemplate::updateOrCreate(
                ['name' => $name],
                [
                    'description' => $template['description'],
                    'subject' => $template['subject'],
                    'html_body' => $template['body'],
                    'followup_type' => null,
                    'followup_event' => $template['event'],
                    'is_active' => true,
                    'created_by' => $salesManagerId,
                ]
            );
        }

        $highIntent = LeadSegment::where('name', 'High-intent qualified leads')
            ->where('created_by', $salesManagerId)
            ->first();
        $website = LeadSegment::where('name', 'Website enquiries')
            ->where('created_by', $salesManagerId)
            ->first();

        $campaigns = [
            [
                'name' => 'November qualified leads outreach',
                'template' => 'Meeting Invite',
                'segment' => $highIntent?->id,
                'status' => MarketingCampaign::STATUS_SENT,
                'scheduled_at' => now()->subDays(5)->setTime(10, 0),
                'started_at' => now()->subDays(5)->setTime(10, 0),
                'completed_at' => now()->subDays(5)->setTime(10, 20),
                'recurrence' => null,
            ],
            [
                'name' => 'December nurture — website enquiries',
                'template' => 'Follow-up Nudge',
                'segment' => $website?->id,
                'status' => MarketingCampaign::STATUS_SCHEDULED,
                'scheduled_at' => now()->addDays(6)->setTime(9, 30),
                'started_at' => null,
                'completed_at' => null,
                'recurrence' => null,
            ],
            [
                'name' => 'Weekly hot-lead follow-ups',
                'template' => 'Follow-up Nudge',
                'segment' => $highIntent?->id,
                'status' => MarketingCampaign::STATUS_SCHEDULED,
                'scheduled_at' => now()->addDays(2)->setTime(10, 0),
                'started_at' => null,
                'completed_at' => null,
                'recurrence' => MarketingCampaign::RECURRENCE_WEEKLY,
            ],
        ];

        foreach ($campaigns as $definition) {
            $template = $templateModels[$definition['template']];

            $campaign = MarketingCampaign::updateOrCreate(
                ['name' => $definition['name']],
                [
                    'kind' => MarketingCampaign::KIND_CAMPAIGN,
                    'marketing_template_id' => $template->id,
                    'template_snapshot' => $template->snapshot(),
                    'audience' => [
                        'segment_ids' => $definition['segment'] ? [$definition['segment']] : [],
                        'exclude_segment_ids' => [],
                        'filters' => [],
                    ],
                    'status' => $definition['status'],
                    'scheduled_at' => $definition['scheduled_at'],
                    'started_at' => $definition['started_at'],
                    'completed_at' => $definition['completed_at'],
                    'recurrence' => $definition['recurrence'],
                    'recurrence_time' => $definition['recurrence'] ? '10:00' : null,
                    'recurrence_next_at' => $definition['recurrence'] ? now()->addDays(2)->setTime(10, 0) : null,
                    'created_by' => $salesManagerId,
                    'notes' => 'Demo campaign created by the seeder.',
                    'open_tracking' => true,
                    'click_tracking' => false,
                ]
            );

            if ($definition['status'] === MarketingCampaign::STATUS_SENT) {
                $this->seedRecipients($campaign, $template);
                $campaign->refreshCounters();
            }
        }
    }

    protected function seedRecipients(MarketingCampaign $campaign, MarketingTemplate $template): void
    {
        $emails = [
            'ananya.rao@raotextiles.example',
            'manav@guptaelectronics.example',
            'sneha@pillaiwellness.example',
            'yash@agarwalcargo.example',
        ];

        foreach ($emails as $email) {
            $lead = Lead::where('email', $email)->first();

            if (! $lead) {
                continue;
            }

            MarketingCampaignRecipient::firstOrCreate(
                ['marketing_campaign_id' => $campaign->id, 'email' => $email],
                [
                    'marketing_template_id' => $template->id,
                    'lead_id' => $lead->id,
                    'name' => $lead->name,
                    'merge_payload' => [
                        'lead_name' => $lead->name,
                        'company' => $lead->company,
                        'sender_name' => 'Rahul Sharma',
                    ],
                    'status' => MarketingCampaignRecipient::STATUS_SENT,
                    'attempts' => 1,
                    'unsubscribe_token' => Str::random(40),
                    'sent_at' => now()->subDays(5),
                ]
            );
        }
    }
}