<?php

namespace Tests\Feature\Tasks;

use App\Models\Project;
use App\Models\Task;
use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Rbac\RbacTestCase;

class TaskSubtaskChecklistTest extends RbacTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function taskFor(User $owner): Task
    {
        $project = Project::create([
            'title' => 'Checklist Board',
            'department' => 'development',
            'status' => 'active',
            'created_by' => $owner->id,
        ]);

        return Task::create([
            'project_id' => $project->id,
            'title' => 'Ship the board',
            'assigned_to' => $owner->id,
            'assigned_by' => $owner->id,
            'department' => 'development',
            'priority' => 'medium',
            'status' => 'open',
        ]);
    }

    public function test_checking_every_subtask_completes_the_task_and_unchecking_reopens_it(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $task = $this->taskFor($admin);

        $first = $this->postJson("/api/tasks/{$task->id}/subtasks", ['title' => 'Write spec'])
            ->assertCreated()
            ->json('data.subtask');

        $second = $this->postJson("/api/tasks/{$task->id}/subtasks", ['title' => 'Build UI'])
            ->assertCreated()
            ->json('data.subtask');

        $this->assertSame(0, $task->fresh()->progress);

        $this->patchJson("/api/tasks/{$task->id}/subtasks/{$first['id']}", ['is_completed' => true])
            ->assertOk()
            ->assertJsonPath('data.task.progress', 50)
            ->assertJsonPath('data.task.status', 'open');

        $this->patchJson("/api/tasks/{$task->id}/subtasks/{$second['id']}", ['is_completed' => true])
            ->assertOk()
            ->assertJsonPath('data.task.progress', 100)
            ->assertJsonPath('data.task.status', 'completed');

        $this->patchJson("/api/tasks/{$task->id}/subtasks/{$second['id']}", ['is_completed' => false])
            ->assertOk()
            ->assertJsonPath('data.task.status', 'in_progress');
    }

    public function test_toggling_the_parent_task_ticks_and_clears_every_subtask(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $task = $this->taskFor($admin);
        $task->subtasks()->create(['title' => 'Step one', 'sort_order' => 1]);
        $task->subtasks()->create(['title' => 'Step two', 'sort_order' => 2]);

        $this->postJson("/api/tasks/{$task->id}/toggle")
            ->assertOk()
            ->assertJsonPath('is_completed', true);

        $this->assertSame(2, $task->subtasks()->where('is_completed', true)->count());
        $this->assertSame(100, $task->fresh()->progress);

        $this->postJson("/api/tasks/{$task->id}/toggle")
            ->assertOk()
            ->assertJsonPath('is_completed', false);

        $this->assertSame(0, $task->subtasks()->where('is_completed', true)->count());
        $this->assertSame(0, $task->fresh()->progress);
    }

    public function test_removing_the_last_subtask_keeps_a_completed_task_at_full_progress(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $task = $this->taskFor($admin);
        $subtask = $this->postJson("/api/tasks/{$task->id}/subtasks", ['title' => 'Only step'])
            ->assertCreated()
            ->json('data.subtask');

        $this->patchJson("/api/tasks/{$task->id}/subtasks/{$subtask['id']}", ['is_completed' => true])->assertOk();
        $this->assertSame(100, $task->fresh()->progress);

        $this->deleteJson("/api/tasks/{$task->id}/subtasks/{$subtask['id']}")->assertOk();
        $this->assertSame('completed', $task->fresh()->status);
        $this->assertSame(100, $task->fresh()->progress);
    }

    public function test_removing_the_last_subtask_of_an_open_task_resets_progress(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $task = $this->taskFor($admin);
        $subtask = $this->postJson("/api/tasks/{$task->id}/subtasks", ['title' => 'Only step'])
            ->assertCreated()
            ->json('data.subtask');

        $this->assertSame(0, $task->fresh()->progress);

        $this->deleteJson("/api/tasks/{$task->id}/subtasks/{$subtask['id']}")->assertOk();
        $this->assertSame(0, $task->fresh()->progress);
    }

    public function test_subtasks_are_scoped_to_their_parent_task(): void
    {
        $admin = $this->admin();
        Sanctum::actingAs($admin);

        $taskA = $this->taskFor($admin);
        $taskB = $this->taskFor($admin);

        $subtask = $this->postJson("/api/tasks/{$taskA->id}/subtasks", ['title' => 'Belongs to A'])
            ->assertCreated()
            ->json('data.subtask');

        $this->patchJson("/api/tasks/{$taskB->id}/subtasks/{$subtask['id']}", ['is_completed' => true])
            ->assertNotFound();
    }

    public function test_user_without_task_permission_cannot_add_subtasks(): void
    {
        $task = $this->taskFor($this->admin());
        Sanctum::actingAs($this->rolelessUser());

        $this->postJson("/api/tasks/{$task->id}/subtasks", ['title' => 'Sneaky'])
            ->assertForbidden();
    }
}