<?php

namespace Tests\Feature\Tasks;

use App\Models\Task;
use App\Models\TaskAttachment;
use App\Models\User;
use App\Notifications\TaskAssignedNotification;
use App\Notifications\TaskOverdueNotification;
use App\Services\TaskOverdueService;
use App\Services\TaskService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Rbac\RbacTestCase;

class TaskRulesTest extends RbacTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function person(string $role = 'development', string $department = 'development'): User
    {
        $user = User::factory()->create(['is_active' => true, 'department' => $department]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function task(User $creator, User $assignee, array $extra = []): Task
    {
        return Task::create(array_merge([
            'title' => 'Work', 'assigned_by' => $creator->id, 'assigned_to' => $assignee->id,
            'department' => 'development', 'status' => 'in_progress',
        ], $extra));
    }

    public function test_review_required_task_cannot_be_completed_by_the_assignee_by_any_route(): void
    {
        $boss = $this->person('manager');
        $dev = $this->person();
        $task = $this->task($boss, $dev, ['review_required' => true]);
        $item = $task->subtasks()->create(['title' => 'One', 'assigned_to' => $dev->id]);

        $this->actingAs($dev)->patchJson("/api/tasks/{$task->id}/status", ['status' => 'completed'])->assertStatus(422);
        $this->actingAs($dev)->postJson("/api/tasks/{$task->id}/toggle")->assertStatus(422);
        $this->actingAs($dev)->putJson("/api/tasks/{$task->id}", ['status' => 'completed'])->assertStatus(422);
        $this->actingAs($dev)->patchJson("/api/tasks/{$task->id}/subtasks/{$item->id}", ['is_completed' => true])->assertOk();
        $this->assertSame('in_progress', $task->fresh()->status);

        $this->actingAs($dev)->postJson("/api/tasks/{$task->id}/review/submit")->assertOk();
        $this->actingAs($boss)->postJson("/api/tasks/{$task->id}/review/decide", ['decision' => 'approved'])->assertOk();
        $this->assertSame('completed', $task->fresh()->status);
    }

    public function test_reviewer_can_complete_directly_and_it_counts_as_approved(): void
    {
        $boss = $this->person('manager');
        $task = $this->task($boss, $this->person(), ['review_required' => true]);

        $this->actingAs($boss)->patchJson("/api/tasks/{$task->id}/status", ['status' => 'completed'])->assertOk();
        $this->assertSame('approved', $task->reviewActions()->first()->action);
    }

    public function test_review_decision_needs_a_task_in_review(): void
    {
        $boss = $this->person('manager');
        $task = $this->task($boss, $this->person(), ['status' => 'cancelled']);

        $this->actingAs($boss)->postJson("/api/tasks/{$task->id}/review/decide", ['decision' => 'approved'])->assertStatus(422);
        $this->actingAs($boss)->postJson("/api/tasks/{$task->id}/review/submit")->assertStatus(422);
        $this->assertSame('cancelled', $task->fresh()->status);
    }

    public function test_rework_task_can_be_edited_and_a_rename_does_not_close_it(): void
    {
        $boss = $this->person('manager');
        $dev = $this->person();
        $task = $this->task($boss, $dev);
        $item = $task->subtasks()->create(['title' => 'One', 'assigned_to' => $dev->id, 'is_completed' => true]);
        app(TaskService::class)->requestRework($task, $boss, 'Redo it');

        $this->actingAs($dev)->putJson("/api/tasks/{$task->id}", ['title' => 'New name', 'status' => 'rework'])->assertOk();
        $this->actingAs($boss)->patchJson("/api/tasks/{$task->id}/subtasks/{$item->id}", ['title' => 'Renamed'])->assertOk();
        $this->assertSame('rework', $task->fresh()->status);

        $this->actingAs($dev)->patchJson("/api/tasks/{$task->id}/status", ['status' => 'in_progress'])->assertOk();
    }

    public function test_assignee_cannot_change_due_date_priority_or_review_flag(): void
    {
        $boss = $this->person('manager');
        $dev = $this->person();
        $task = $this->task($boss, $dev, ['due_date' => '2026-12-01', 'priority' => 'urgent', 'review_required' => true]);

        foreach (['due_date' => '2027-01-01', 'priority' => 'low', 'review_required' => false] as $field => $value) {
            $this->actingAs($dev)->putJson("/api/tasks/{$task->id}", [$field => $value])->assertStatus(422);
        }
        // The edit form sends every field back; unchanged values are fine
        $this->actingAs($dev)->putJson("/api/tasks/{$task->id}", [
            'title' => 'Renamed', 'due_date' => '2026-12-01', 'priority' => 'urgent', 'review_required' => true,
        ])->assertOk();
        $this->actingAs($boss)->putJson("/api/tasks/{$task->id}", ['due_date' => '2027-01-01'])->assertOk();
    }

    public function test_reassigning_through_edit_notifies_the_new_owner(): void
    {
        $boss = $this->person('manager');
        $task = $this->task($boss, $this->person());
        $next = $this->person();

        $this->actingAs($boss)->putJson("/api/tasks/{$task->id}", ['assigned_to' => $next->id])->assertOk();
        $this->assertSame(1, $next->notifications()->where('type', TaskAssignedNotification::class)->count());
    }

    public function test_attachment_is_only_reachable_through_its_own_task(): void
    {
        Storage::fake('local');
        $boss = $this->person('manager');
        $dev = $this->person();
        $mine = $this->task($boss, $dev);
        $other = $this->task($boss, $this->person('development', 'design'), ['department' => 'design']);
        Storage::disk('local')->put('x.txt', 'secret');
        $file = TaskAttachment::create([
            'task_id' => $other->id, 'user_id' => $boss->id, 'file_name' => 'x.txt',
            'file_path' => 'x.txt', 'file_size' => 6, 'mime_type' => 'text/plain',
        ]);

        $this->actingAs($dev)->get("/api/tasks/{$mine->id}/attachments/{$file->id}/download")->assertNotFound();
        $this->actingAs($dev)->deleteJson("/api/tasks/{$mine->id}/attachments/{$file->id}")->assertNotFound();
        $this->assertNotNull($file->fresh());
    }

    public function test_manager_of_another_department_cannot_tick_subtasks(): void
    {
        $task = $this->task($this->person('manager'), $this->person());
        $item = $task->subtasks()->create(['title' => 'One']);

        $this->actingAs($this->person('manager', 'design'))
            ->patchJson("/api/tasks/{$task->id}/subtasks/{$item->id}", ['is_completed' => true])
            ->assertForbidden();
    }

    public function test_overdue_alert_is_not_confused_between_ids_and_repeats_for_a_new_deadline(): void
    {
        $dev = $this->person();
        $first = $this->task($dev, $dev, ['due_date' => Carbon::today()->subDay()]);
        $first->forceFill(['id' => $first->id])->save();
        // Another task whose id starts with the same digits
        $longer = $this->task($dev, $dev, ['due_date' => Carbon::today()->subDay()]);
        Task::whereKey($longer->id)->update(['id' => (int) ($first->id.'9')]);
        $service = app(TaskOverdueService::class);

        $this->assertSame(2, $service->checkAndDispatchOverdueNotifications()['portal_notifications']);
        $this->assertSame(0, $service->checkAndDispatchOverdueNotifications()['portal_notifications']);

        Carbon::setTestNow(Carbon::now()->addDays(10));
        $first->update(['due_date' => Carbon::today()->subDay()]);
        $this->assertSame(1, $service->checkAndDispatchOverdueNotifications()['portal_notifications']);
        $this->assertSame(3, $dev->notifications()->where('type', TaskOverdueNotification::class)->count());
        Carbon::setTestNow();
    }

    public function test_timer_pauses_at_punch_out_and_resumes_at_punch_in(): void
    {
        $dev = $this->person();
        Carbon::setTestNow('2026-12-01 10:00:00');
        $task = $this->task($dev, $dev);
        $service = app(TaskService::class);

        Carbon::setTestNow('2026-12-01 12:00:00');
        $service->pauseTimers($dev, Carbon::now());
        Carbon::setTestNow('2026-12-02 10:00:00');
        $this->assertSame(7200, $task->fresh()->currentSecondsSpent());

        $service->resumeTimers($dev);
        Carbon::setTestNow('2026-12-02 11:00:00');
        $this->assertSame(10800, $task->fresh()->currentSecondsSpent());
        Carbon::setTestNow();
    }

    public function test_disallowed_status_move_is_refused(): void
    {
        $boss = $this->person('manager');
        $task = $this->task($boss, $this->person(), ['status' => 'cancelled']);

        $this->expectException(ValidationException::class);
        app(TaskService::class)->updateStatus($task, $boss, 'completed');
    }

    public function test_employee_works_only_on_own_tasks_while_manager_can_delegate(): void
    {
        $boss = $this->person('manager');
        $dev = $this->person();
        $peer = $this->person();

        $this->actingAs($dev)->postJson('/api/tasks', ['title' => 'Mine'])->assertSuccessful();
        $own = Task::where('title', 'Mine')->firstOrFail();
        $this->assertSame($dev->id, (int) $own->assigned_to);

        $this->actingAs($dev)->postJson('/api/tasks', ['title' => 'Theirs', 'assigned_to' => $peer->id])->assertStatus(422);
        $this->actingAs($dev)->postJson("/api/tasks/{$own->id}/delegate", ['assigned_to' => $peer->id])->assertForbidden();
        $this->actingAs($dev)->putJson("/api/tasks/{$own->id}", ['assigned_to' => $peer->id])->assertStatus(422);
        $this->actingAs($dev)->postJson("/api/tasks/{$own->id}/subtasks", ['title' => 'x', 'assigned_to' => $peer->id])->assertStatus(422);
        $this->assertSame($dev->id, (int) $own->fresh()->assigned_to);

        $this->actingAs($boss)->postJson("/api/tasks/{$own->id}/delegate", ['assigned_to' => $peer->id])->assertSuccessful();
        $this->assertSame($peer->id, (int) $own->fresh()->assigned_to);
    }

    public function test_mobile_app_lets_the_department_head_tick_a_team_subtask(): void
    {
        $head = $this->person('manager');
        $dev = $this->person();
        $task = $this->task($dev, $dev);
        $item = $task->subtasks()->create(['title' => 'One', 'assigned_to' => $dev->id]);
        $task->subtasks()->create(['title' => 'Two', 'assigned_to' => $dev->id]);
        $url = "/api/v1/staff/tasks/{$task->id}/subtasks/{$item->id}";

        Sanctum::actingAs($this->person('manager', 'design'), ['*']);
        $this->patchJson($url, ['is_completed' => true])->assertForbidden();

        Sanctum::actingAs($this->person(), ['*']);
        $this->patchJson($url, ['is_completed' => true])->assertForbidden();

        Sanctum::actingAs($head, ['*']);
        $this->patchJson($url, ['is_completed' => true])->assertOk();
        $this->assertTrue((bool) $item->fresh()->is_completed);
    }

    public function test_head_can_tick_own_team_member_on_another_departments_task(): void
    {
        $head = $this->person('manager');
        $dev = $this->person();
        $dev->forceFill(['manager_id' => $head->id])->save();
        $owner = $this->person('manager', 'design');
        $task = $this->task($owner, $owner, ['department' => 'design']);
        $theirs = $task->subtasks()->create(['title' => 'Team item', 'assigned_to' => $dev->id]);
        $others = $task->subtasks()->create(['title' => 'Not theirs', 'assigned_to' => $owner->id]);
        $base = "/api/tasks/{$task->id}/subtasks";

        $this->actingAs($head)->patchJson("{$base}/{$others->id}", ['is_completed' => true])->assertForbidden();
        $this->actingAs($head)->patchJson("{$base}/{$theirs->id}", ['is_completed' => true])->assertOk();
        $this->assertTrue((bool) $theirs->fresh()->is_completed);
        // Ticking is allowed; editing the other department's item is not
        $this->actingAs($head)->patchJson("{$base}/{$theirs->id}", ['title' => 'Changed'])->assertOk();
        $this->assertSame('Team item', $theirs->fresh()->title);
    }
}
