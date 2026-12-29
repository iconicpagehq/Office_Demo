<?php

namespace Tests\Feature\Tasks;

use App\Models\Task;
use App\Models\User;
use Tests\Feature\Rbac\RbacTestCase;

class TaskListRangeTest extends RbacTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRbac();
    }

    private function employeeWithTasks(int $count): User
    {
        $user = User::factory()->create(['is_active' => true, 'department' => 'marketing']);
        $user->givePermissionTo(['tasks.view']);

        for ($day = 1; $day <= $count; $day++) {
            Task::create([
                'title' => "Task {$day}", 'assigned_to' => $user->id, 'priority' => 'medium',
                'status' => 'pending', 'due_date' => sprintf('2026-12-%02d', $day),
            ]);
        }

        return $user->fresh();
    }

    public function test_due_date_range_includes_both_ends_and_either_may_be_open(): void
    {
        $user = $this->employeeWithTasks(10);
        $total = fn (string $query) => $this->actingAs($user)->getJson("/api/tasks?tab=my&{$query}")->assertOk()->json('data.tasks.total');

        $this->assertSame(3, $total('due_from=2026-12-03&due_to=2026-12-05'));
        $this->assertSame(2, $total('due_from=2026-12-09'));
        $this->assertSame(4, $total('due_to=2026-12-04'));
        $this->assertSame(10, $total('due_from=nonsense'));
    }

    public function test_show_more_can_ask_for_a_longer_list(): void
    {
        $user = $this->employeeWithTasks(28);

        $this->actingAs($user)->getJson('/api/tasks?tab=my&per_page=20')->assertOk()->assertJsonCount(20, 'data.tasks.data');
        $this->actingAs($user)->getJson('/api/tasks?tab=my&per_page=13')->assertOk()->assertJsonCount(10, 'data.tasks.data');
    }
}
