<?php

use App\Models\WaTemplate;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        $defaults = [
            [
                'name' => 'First Introduction',
                'category' => 'welcome',
                'shortcut' => 'intro',
                'body' => "Hi {{name}}, this is {{employee_name}} from IconicPages. Thanks for your enquiry! Let me know a good time to connect.",
            ],
            [
                'name' => 'Follow-up',
                'category' => 'follow-up',
                'shortcut' => 'followup',
                'body' => "Hi {{name}}, following up on our recent conversation regarding your website/project. Please let me know if you have any questions!",
            ],
            [
                'name' => 'Missed Call',
                'category' => 'follow-up',
                'shortcut' => 'missed',
                'body' => "Hi {{name}}, I tried calling you just now from IconicPages regarding your enquiry. Please reply or call back whenever you're free.",
            ],
            [
                'name' => 'Quotation Sent',
                'category' => 'sales',
                'shortcut' => 'quote',
                'body' => "Hi {{name}}, I've shared the quotation/proposal for your project. Please review it and let me know your thoughts!",
            ],
            [
                'name' => 'Demo / Zoom Meeting',
                'category' => 'sales',
                'shortcut' => 'demo',
                'body' => "Hi {{name}}, would you like to schedule a quick Zoom walkthrough this week? Share a convenient time and I'll send the invite.",
            ],
        ];

        foreach ($defaults as $item) {
            WaTemplate::query()->firstOrCreate(
                ['name' => $item['name']],
                [
                    'category' => $item['category'],
                    'shortcut' => $item['shortcut'],
                    'body' => $item['body'],
                    'is_active' => true,
                ],
            );
        }
    }

    public function down(): void
    {
        // Keep user-editable templates on rollback.
    }
};
