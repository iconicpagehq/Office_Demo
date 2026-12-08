<?php

namespace App\Services;

use App\Models\Lead;
use App\Models\User;
use App\Rbac\DataScope;
use App\Rbac\Rbac;
use Illuminate\Support\Collection;

/**
 * Enforces the 3-tier lead distribution hierarchy:
 *   Admin => Manager => Employee
 *
 * Visibility flows top-down:
 *   - Admin sees ALL leads, sheets, follow-ups, activities, and notes (even those added by Employees).
 *   - Manager sees their own leads + all leads assigned to or created by their direct-report Employees.
 *   - Employee sees their own leads (assigned to them, or created by them).
 *
 * Distribution flows one tier down:
 *   - Admin distributes / assigns leads to active Managers.
 *   - Manager distributes / assigns leads to their active direct-report Employees.
 *   - Employee works their leads (and may add leads, which auto-assign to themselves and are visible to Manager & Admin).
 */
class LeadHierarchyService
{
    /**
     * Users that $actor is allowed to distribute or assign leads to.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function distributableUsers(User $actor): Collection
    {
        if ($actor->isAdmin()) {
            $candidates = User::query()
                ->where('is_active', true)
                ->where('id', '!=', $actor->id)
                ->with('roles:id,name')
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role', 'department', 'designation', 'manager_id']);

            // Prefer active Sales Managers; fall back to any active non-admin Manager if none tagged sales
            $salesManagers = $candidates->filter(
                fn (User $u) => ! $u->isAdmin() && $u->isManager() && $u->isSales()
            )->values();

            $managers = $salesManagers->isNotEmpty()
                ? $salesManagers
                : $candidates->filter(fn (User $u) => ! $u->isAdmin() && $u->isManager())->values();

            return $managers->map(fn (User $u) => $this->formatUser($u, 'manager'));
        }

        if ($actor->isManager()) {
            $employees = User::query()
                ->where('is_active', true)
                ->where('manager_id', $actor->id)
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role', 'department', 'designation', 'manager_id']);

            return $employees->map(fn (User $u) => $this->formatUser($u, 'employee'));
        }

        return collect();
    }

    /**
     * Users that $actor can filter leads/sheets by (full oversight for Admin; team for Manager).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public function filterableUsers(User $actor): Collection
    {
        if ($actor->isAdmin()) {
            $assignedIds = Lead::query()->whereNotNull('assigned_to')->distinct()->pluck('assigned_to')->all();
            $creatorIds = Lead::query()->whereNotNull('created_by')->distinct()->pluck('created_by')->all();
            $leadUserIds = array_values(array_unique(array_map('intval', array_merge($assignedIds, $creatorIds))));

            $all = User::query()
                ->where('is_active', true)
                ->with(['roles:id,name', 'manager:id,name'])
                ->where(function ($q) use ($leadUserIds) {
                    $q->whereRaw('LOWER(department) = ?', ['sales'])
                        ->orWhereIn('role', ['sales', 'sales_manager'])
                        ->orWhereHas('roles', fn ($rq) => $rq->whereIn('name', ['sales', 'sales_manager']));
                    if (! empty($leadUserIds)) {
                        $q->orWhereIn('id', $leadUserIds);
                    }
                })
                ->whereDoesntHave('roles', fn ($q) => $q->where('name', Rbac::CLIENT_REPORTING_ROLE))
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role', 'department', 'designation', 'manager_id']);

            return $all
                ->filter(fn (User $u) => ! $u->isAdmin())
                ->map(function (User $u) {
                    $tier = $u->isManager() ? 'manager' : 'employee';
                    $item = $this->formatUser($u, $tier);
                    $item['manager_name'] = $u->manager?->name;

                    return $item;
                })
                ->sortBy(fn (array $u) => ($u['tier'] === 'manager' ? '0-' : '1-').strtolower($u['name']))
                ->values();
        }

        if ($actor->isManager()) {
            $teamIds = DataScope::teamIds($actor);
            $team = User::query()
                ->whereIn('id', $teamIds)
                ->where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'email', 'role', 'department', 'designation', 'manager_id']);

            return $team
                ->map(fn (User $u) => $this->formatUser($u, (int) $u->id === (int) $actor->id ? 'manager' : 'employee'))
                ->sortBy(fn (array $u) => ($u['tier'] === 'manager' ? '0-' : '1-').strtolower($u['name']))
                ->values();
        }

        return collect();
    }

    /**
     * Check whether $actor is permitted to assign or distribute a lead to $target.
     */
    public function canAssignTarget(User $actor, User $target, bool $allowManagerSelf = false): bool
    {
        if (! $target->is_active) {
            return false;
        }

        if ($actor->isAdmin()) {
            return $this->distributableUsers($actor)->contains('id', (int) $target->id);
        }

        if ($actor->isManager()) {
            if ($allowManagerSelf && (int) $target->id === (int) $actor->id) {
                return true;
            }

            return (int) $target->manager_id === (int) $actor->id;
        }

        return false;
    }

    /**
     * Friendly error message when an assignment violates Admin => Manager => Employee.
     */
    public function hierarchyRejectionMessage(User $actor): string
    {
        if ($actor->isAdmin()) {
            return 'Admin can only assign or distribute leads to Managers (Admin → Manager → Employee).';
        }

        if ($actor->isManager()) {
            return 'Managers can only distribute leads to their own team Employees.';
        }

        return 'Only Admins and Managers can assign or distribute leads.';
    }

    /**
     * Metadata for the frontend Leads UI to render role-aware hierarchy labels.
     *
     * @return array<string, mixed>
     */
    public function hierarchyMeta(User $actor): array
    {
        if ($actor->isAdmin()) {
            return [
                'actor_tier' => 'admin',
                'target_tier' => 'manager',
                'flow_label' => 'Admin → Manager',
                'single_assign_label' => 'Assign to Manager…',
                'distribute_button_label' => 'Distribute to Managers',
                'distribute_title' => 'Distribute Leads to Managers (Round-Robin)',
                'distribute_hint' => 'Distributes the selected leads evenly among the checked Managers. Managers then distribute them to their Employees.',
            ];
        }

        if ($actor->isManager()) {
            return [
                'actor_tier' => 'manager',
                'target_tier' => 'employee',
                'flow_label' => 'Manager → Employee',
                'single_assign_label' => 'Assign to Employee…',
                'distribute_button_label' => 'Distribute to Employees',
                'distribute_title' => 'Distribute Leads to Employees (Round-Robin)',
                'distribute_hint' => 'Distributes the selected leads evenly among your checked Sales Employees.',
            ];
        }

        return [
            'actor_tier' => 'employee',
            'target_tier' => null,
            'flow_label' => 'Employee',
            'single_assign_label' => null,
            'distribute_button_label' => null,
            'distribute_title' => null,
            'distribute_hint' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatUser(User $user, string $tier): array
    {
        return [
            'id' => (int) $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'designation' => $user->designation ?: ($tier === 'manager' ? 'Manager' : 'Employee'),
            'department' => $user->department,
            'manager_id' => $user->manager_id ? (int) $user->manager_id : null,
            'tier' => $tier,
        ];
    }
}
