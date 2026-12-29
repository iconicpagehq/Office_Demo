<?php

namespace Tests\Feature\ClientPortal;

use App\Models\Project;
use Laravel\Sanctum\Sanctum;

class PortalServiceProgressTest extends ClientPortalTestCase
{
    public function test_overview_reports_website_and_social_progress_separately(): void
    {
        $this->travelTo(now()->startOfMonth()->addDays(10));
        $client = $this->customer();
        $project = Project::create([
            'title' => 'Website Development',
            'customer_id' => $client->id,
            'client_visible' => true,
            'status' => 'in_progress',
            'created_by' => $this->staff->id,
        ]);
        $project->milestones()->create(['title' => 'Design sign-off', 'status' => 'completed', 'due_date' => now()->subDay()]);
        $project->milestones()->create(['title' => 'Build pages', 'status' => 'pending', 'due_date' => now()->addWeek()]);

        $this->contentPost($client, ['status' => 'published', 'published_at' => now()->subDay(), 'scheduled_at' => now()->subDay()]);
        $this->contentPost($client, ['scheduled_at' => now()->addDays(2)]);
        $this->contentPost($client, ['scheduled_at' => now()->addMonthNoOverflow()]);
        $this->contentPost($client, ['client_visible' => false]);
        $this->contentPost($this->customer());

        Sanctum::actingAs($this->portalUser([$client]));

        $this->getJson('/api/v1/client/overview')->assertOk()
            ->assertJsonPath('data.services.website.project.title', 'Website Development')
            ->assertJsonPath('data.services.website.project_count', 1)
            ->assertJsonPath('data.services.website.next_milestone.title', 'Build pages')
            ->assertJsonPath('data.services.social.published', 1)
            ->assertJsonPath('data.services.social.total', 2)
            ->assertJsonPath('data.services.social.next_post_at', now()->addDays(2)->startOfSecond()->toIso8601String());
    }

    public function test_a_service_the_client_does_not_have_is_left_out(): void
    {
        Sanctum::actingAs($this->portalUser([$this->customer()]));

        $this->getJson('/api/v1/client/overview')->assertOk()
            ->assertJsonPath('data.services.website', null)
            ->assertJsonPath('data.services.social', null);
    }
}
