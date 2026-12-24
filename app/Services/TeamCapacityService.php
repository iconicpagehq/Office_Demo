<?php

namespace App\Services;

use App\Models\Task;
use App\Models\User;
use App\Rbac\Rbac;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Open tasks per active non-admin employee, busiest first. Shared by the admin
 * dashboard and the assistant.
 */
class TeamCapacityService
{
    /**
     * @return Collection<int, array{id: int, name: string, department: string, open_tasks: int, in_progress_tasks: int, overdue_tasks: int}>
     */
    public function members(string $todayDate): Collection
    {
        $openTaskRows = Task::query()
            ->whereNotNull('assigned_to')
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->select(
                'assigned_to',
                DB::raw('COUNT(*) as open_tasks'),
                DB::raw("SUM(CASE WHEN status = 'in_progress' THEN 1 ELSE 0 END) as in_progress_tasks"),
                DB::raw('SUM(CASE WHEN due_date IS NOT NULL AND due_date < ? THEN 1 ELSE 0 END) as overdue_tasks')
            )
            ->addBinding($todayDate, 'select')
            ->groupBy('assigned_to')
            ->get()
            ->keyBy('assigned_to');

        $employees = User::active()
            ->whereDoesntHave('roles', fn ($q) => $q->where('name', Rbac::ADMIN_ROLE))
            ->select('id', 'name', 'department', 'designation')
            ->get();

        return $employees->map(function (User $emp) use ($openTaskRows) {
            $row = $openTaskRows->get($emp->id);

            return [
                'id' => $emp->id,
                'name' => $emp->name,
                'department' => $emp->department ?: ($emp->designation ?: 'Team'),
                'open_tasks' => (int) ($row->open_tasks ?? 0),
                'in_progress_tasks' => (int) ($row->in_progress_tasks ?? 0),
                'overdue_tasks' => (int) ($row->overdue_tasks ?? 0),
            ];
        })
            ->sort(function (array $a, array $b) {
                if ($a['open_tasks'] !== $b['open_tasks']) {
                    return $b['open_tasks'] <=> $a['open_tasks'];
                }
                if ($a['overdue_tasks'] !== $b['overdue_tasks']) {
                    return $b['overdue_tasks'] <=> $a['overdue_tasks'];
                }

                return strcasecmp($a['name'], $b['name']);
            })
            ->values();
    }
}
