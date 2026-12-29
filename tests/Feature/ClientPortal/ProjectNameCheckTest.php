<?php

namespace Tests\Feature\ClientPortal;

use App\Models\Project;

class ProjectNameCheckTest extends ClientPortalTestCase
{
    public function test_name_check_counts_existing_projects_ignoring_case_and_spaces(): void
    {
        Project::create(['title' => 'Stylist Priya', 'created_by' => $this->staff->id]);
        $this->staff->assignRbacRole('admin');

        $this->actingAs($this->staff, 'sanctum')
            ->getJson('/api/projects/name-check?title=%20stylist%20priya%20')
            ->assertOk()->assertJsonPath('data.matches', 1);
        $this->actingAs($this->staff, 'sanctum')
            ->getJson('/api/projects/name-check?title=Something%20Else')
            ->assertOk()->assertJsonPath('data.matches', 0);
    }
}
