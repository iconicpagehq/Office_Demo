<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\AuthorizesByPermission;
use App\Http\Controllers\Concerns\SerializesAdmin;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreDepartmentRequest;
use App\Http\Requests\UpdateDepartmentRequest;
use App\Models\Department;
use App\Models\User;
use App\Rbac\Designation;
use App\Rbac\Rbac;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Departments: list, view the team, edit, and create.
 *
 * The list deliberately has no Manager column and no inline dropdown. Editing
 * happens on its own page so the table stays scannable, and the index only
 * needs the read permission.
 */
class DepartmentController extends Controller
{
    use AuthorizesByPermission;
    use SerializesAdmin;

    /**
     * List departments.
     */
    public function index(Request $request)
    {
        $this->authorizePermission('departments.view');

        $selectedDept = $request->string('dept')->trim()->value();

        $departments = Department::query()
            ->with([
                'manager:id,name,email,emp_id,is_active,designation',
                'users' => fn ($q) => $q->with(['roles:id,name', 'manager:id,name'])->orderBy('name'),
            ])
            ->withCount('users')
            ->orderBy('name')
            ->get();

        $totalMembers = $departments->sum('users_count');
        $departmentsWithoutManager = $departments->whereNull('manager_id')->count();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'departments' => $departments->map(fn (Department $department) => [
                    'id' => $department->id,
                    'name' => $department->name,
                    'description' => $department->description,
                    'is_active' => (bool) $department->is_active,
                    'manager' => $department->manager ? [
                        'id' => $department->manager->id,
                        'name' => $department->manager->name,
                        'email' => $department->manager->email,
                        'emp_id' => $department->manager->emp_id,
                        'designation' => $department->manager->designation,
                        'is_active' => (bool) $department->manager->is_active,
                    ] : null,
                    'users_count' => $department->users_count,
                    'designations' => $department->parsedDesignations(),
                    'designation_items' => $department->parsedDesignationItems(),
                    'levels' => $department->availableLevels(),
                    'members' => $department->users->map(fn (User $user) => $this->adminUserSummary($user))->values(),
                ])->values(),
                'total_members' => $totalMembers,
                'without_manager' => $departmentsWithoutManager,
                'managers' => $this->managersForForm($request),
                'abilities' => [
                    'create' => $request->user()->can('departments.create'),
                    'edit' => $request->user()->can('departments.edit'),
                ],
            ]]);
        }

        return view('admin.departments.index', [
            'departments' => $departments,
            'selectedDept' => $selectedDept,
            'totalMembers' => $totalMembers,
            'departmentsWithoutManager' => $departmentsWithoutManager,
            // Only needed for the create panel, and only for someone who can
            // create. A read-only page never needs the candidate list.
            'managers' => $this->canCreate() ? Department::managerCandidates() : collect(),
        ]);
    }

    /**
     * Show the department create form.
     */
    public function create(Request $request)
    {
        $this->authorizePermission('departments.create');

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'managers' => $this->managersForForm($request),
            ]]);
        }

        return view('admin.departments.create', [
            'managers' => Department::managerCandidates(),
        ]);
    }

    /**
     * Show one department and the team in it.
     */
    public function show(Request $request, Department $department)
    {
        $this->authorizePermission('departments.view');

        $department->load('manager:id,name,email,is_active');

        /*
         | The team is everyone whose users.department matches this department's
         | name. Ordered with the manager first so the page reads top-down, and
         | with inactive users kept but visibly marked rather than hidden: a
         | deactivated colleague is still part of the department.
         */
        $team = $department->users()
            ->with('roles:id,name')
            ->orderByRaw('case when id = ? then 0 else 1 end', [$department->manager_id])
            ->orderBy('name')
            ->get();

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'department' => [
                    'id' => $department->id,
                    'name' => $department->name,
                    'description' => $department->description,
                    'is_active' => (bool) $department->is_active,
                    'designations' => $department->parsedDesignations(),
                    'designation_items' => $department->parsedDesignationItems(),
                    'levels' => $department->availableLevels(),
                    'manager' => $department->manager ? [
                        'id' => $department->manager->id,
                        'name' => $department->manager->name,
                        'email' => $department->manager->email,
                        'is_active' => (bool) $department->manager->is_active,
                    ] : null,
                ],
                'team' => $team->map(fn (User $user) => $this->adminUserSummary($user) + [
                    'is_manager' => (int) $user->id === (int) $department->manager_id,
                ])->values(),
                'team_count' => $team->count(),
                'active_count' => $team->where('is_active', true)->count(),
                'abilities' => ['edit' => $request->user()->can('departments.edit')],
            ]]);
        }

        return view('admin.departments.show', [
            'department' => $department,
            'team' => $team,
            'teamCount' => $team->count(),
            'activeCount' => $team->where('is_active', true)->count(),
        ]);
    }

    /**
     * Show the edit form.
     */
    public function edit(Request $request, Department $department)
    {
        $this->authorizePermission('departments.edit');

        if ($request->wantsJson()) {
            return response()->json(['success' => true, 'data' => [
                'department' => [
                    'id' => $department->id,
                    'name' => $department->name,
                    'description' => $department->description,
                    'is_active' => (bool) $department->is_active,
                    'manager_id' => $department->manager_id,
                    'designations_text' => implode(', ', array_values($department->parsedDesignations())),
                    'designation_items' => $department->parsedDesignationItems(),
                    'levels' => $department->availableLevels(),
                ],
                'managers' => $this->managersForForm($request),
            ]]);
        }

        return view('admin.departments.edit', [
            'department' => $department,
            'managers' => Department::managerCandidates(),
        ]);
    }

    /**
     * Create a department and its corresponding Spatie role and designations.
     */
    public function store(StoreDepartmentRequest $request)
    {
        $this->authorizePermission('departments.create');

        $data = $request->validated();

        [$designations, $levels] = $this->resolveDesignationsAndLevels($request);

        $department = Department::create([
            'name' => $data['name'],
            'description' => $data['description'] ?? null,
            'manager_id' => $data['manager_id'] ?? null,
            'designations' => $designations,
            'levels' => $levels,
            'is_active' => $request->boolean('is_active', true),
        ]);

        // Automate role creation in Spatie Permission
        $role = $this->ensureDepartmentRoleExists($department);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Department '{$department->name}' created successfully with security role '{$role->name}'.",
                'data' => ['department' => ['id' => $department->id, 'name' => $department->name]],
            ], 201);
        }

        return redirect()->route('admin.departments.show', $department)
            ->with('success', "Department '{$department->name}' created successfully with security role '{$role->name}'.");
    }

    /**
     * Change a department's manager, description, designations, or active flag.
     *
     * The name is not editable: users.department stores it as a string, so
     * renaming would strand every member of the department.
     */
    public function update(UpdateDepartmentRequest $request, Department $department)
    {
        $this->authorizePermission('departments.edit');

        $data = $request->validated();
        $oldName = $department->name;

        $updateData = [
            'name' => $data['name'] ?? $department->name,
            'description' => $data['description'] ?? null,
            'manager_id' => $data['manager_id'] ?? null,
            'is_active' => $request->boolean('is_active', true),
        ];

        if ($request->has('designation_items') || $request->has('designations')) {
            [$designations, $levels] = $this->resolveDesignationsAndLevels($request);
            $updateData['designations'] = $designations;
            $updateData['levels'] = $levels;
        }

        DB::transaction(function () use ($department, $updateData, $oldName) {
            $department->fill($updateData)->save();

            if ($oldName !== $department->name) {
                $oldLower = strtolower($oldName);
                $newLower = strtolower($department->name);

                User::whereRaw('LOWER(department) = ?', [$oldLower])->update(['department' => $department->name]);
                \App\Models\Task::whereRaw('LOWER(department) = ?', [$oldLower])->update(['department' => $department->name]);
                \App\Models\Project::whereRaw('LOWER(department) = ?', [$oldLower])->update(['department' => $department->name]);

                if ($oldLower !== $newLower) {
                    Role::where('name', $oldLower)->where('guard_name', Rbac::GUARD)->update(['name' => $newLower]);
                    if (\Illuminate\Support\Facades\Schema::hasTable('role_module_scopes')) {
                        DB::table('role_module_scopes')->where('role_name', $oldLower)->update(['role_name' => $newLower]);
                    }
                    app(PermissionRegistrar::class)->forgetCachedPermissions();
                }
            }

            // Sync users.manager_id for members of this department when Department Head changes
            $newManagerId = $department->manager_id;
            User::where('department', $department->name)
                ->when($newManagerId, fn ($q) => $q->where('id', '!=', $newManagerId))
                ->update(['manager_id' => $newManagerId]);

            if ($newManagerId) {
                User::where('id', $newManagerId)
                    ->where('department', $department->name)
                    ->update(['manager_id' => null]);
            }
        });

        // Ensure the matching role exists in the roles table
        $this->ensureDepartmentRoleExists($department);

        if ($request->wantsJson()) {
            return response()->json([
                'success' => true,
                'message' => "Department '{$department->name}' updated successfully.",
            ]);
        }

        return redirect()->route('admin.departments.show', $department)
            ->with('success', "Department '{$department->name}' updated successfully.");
    }

    /**
     * Ensure a Spatie role matching the department exists and has base employee permissions.
     */
    private function ensureDepartmentRoleExists(Department $department): Role
    {
        $roleName = strtolower(trim($department->name));

        $role = Role::firstOrCreate([
            'name' => $roleName,
            'guard_name' => Rbac::GUARD,
        ]);

        // Give base permissions same as Development and Marketing
        $basePermissions = [
            'dashboard.view',
            'tasks.view',
            'my_attendance.view',
            'my_leaves.view',
            'my_leaves.create',
            'my_expenses.view',
            'my_expenses.create',
        ];

        $devRole = Role::where('name', 'development')->where('guard_name', Rbac::GUARD)->first();
        if ($devRole && $devRole->permissions->isNotEmpty()) {
            $permissions = array_unique(array_merge($basePermissions, $devRole->permissions->pluck('name')->all()));
        } else {
            $permissions = $basePermissions;
        }

        // Only assign if the role has no permissions yet, so we don't overwrite admin custom edits
        if ($role->permissions()->count() === 0) {
            $validPermissions = array_values(array_intersect($permissions, Rbac::permissions()));
            $role->syncPermissions($validPermissions);
        }

        // Seed default data scopes for this role if role_module_scopes table exists
        if (\Illuminate\Support\Facades\Schema::hasTable('role_module_scopes')) {
            $scopedModules = array_keys(config('rbac.owner_columns', []));
            foreach ($scopedModules as $module) {
                DB::table('role_module_scopes')->updateOrInsert(
                    ['role_name' => $roleName, 'module' => $module],
                    ['scope' => 'own', 'updated_at' => now(), 'created_at' => now()]
                );
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $role;
    }

    /**
     * Resolve structured designation_items (with levels) or legacy comma-separated designations.
     *
     * @return array{0: array<string, string>, 1: list<array{slug: string, title: string, level: string}>}
     */
    private function resolveDesignationsAndLevels(Request $request): array
    {
        $rawItems = $request->input('designation_items');

        if (is_array($rawItems) && count($rawItems) > 0) {
            $designations = [];
            $levels = [];

            foreach ($rawItems as $entry) {
                if (! is_array($entry)) {
                    continue;
                }
                $title = trim((string) ($entry['title'] ?? ''));
                $level = trim((string) ($entry['level'] ?? ''));
                if ($title === '') {
                    continue;
                }
                $slug = strtolower($title);
                if (isset($designations[$slug])) {
                    continue;
                }
                $designations[$slug] = $title;
                $levels[] = [
                    'slug' => $slug,
                    'title' => $title,
                    'level' => $level,
                ];
            }

            if (empty($designations)) {
                return $this->defaultDesignationsAndLevels();
            }

            if (! isset($designations['manager'])) {
                $designations = array_merge(['manager' => 'Manager'], $designations);
                array_unshift($levels, [
                    'slug' => 'manager',
                    'title' => 'Manager',
                    'level' => 'Manager',
                ]);
            }

            return [$designations, $levels];
        }

        $designations = $this->parseDesignationsInput($request->input('designations'));
        $levels = [];
        foreach ($designations as $slug => $title) {
            $levels[] = [
                'slug' => $slug,
                'title' => $title,
                'level' => $slug === 'manager' ? 'Manager' : '',
            ];
        }

        return [$designations, $levels];
    }

    /**
     * @return array{0: array<string, string>, 1: list<array{slug: string, title: string, level: string}>}
     */
    private function defaultDesignationsAndLevels(): array
    {
        $items = [
            ['slug' => 'manager', 'title' => 'Manager', 'level' => 'Manager'],
            ['slug' => 'team leader', 'title' => 'Team Leader', 'level' => 'Lead'],
            ['slug' => 'executive', 'title' => 'Executive', 'level' => 'Mid'],
            ['slug' => 'intern', 'title' => 'Intern', 'level' => 'Intern'],
        ];

        $designations = [];
        foreach ($items as $item) {
            $designations[$item['slug']] = $item['title'];
        }

        return [$designations, $items];
    }

    /**
     * Parse comma-separated designations into a slug => label array.
     * Always ensures 'manager' is included.
     *
     * @return array<string, string>
     */
    private function parseDesignationsInput(?string $input): array
    {
        $result = [];
        if ($input !== null && trim($input) !== '') {
            $parts = explode(',', $input);
            foreach ($parts as $part) {
                $trimmed = trim($part);
                if ($trimmed !== '') {
                    $slug = strtolower($trimmed);
                    $result[$slug] = $trimmed;
                }
            }
        }

        if (empty($result)) {
            $result = [
                'manager' => 'Manager',
                'team leader' => 'Team Leader',
                'executive' => 'Executive',
                'intern' => 'Intern',
            ];
        }

        if (! isset($result['manager'])) {
            $result = array_merge(['manager' => 'Manager'], $result);
        }

        return $result;
    }

    private function canCreate(): bool
    {
        return auth()->user()?->can('departments.create') ?? false;
    }

    /**
     * Manager dropdown payload: id, name and current department.
     */
    private function managersForForm(Request $request): array
    {
        if (! $this->canCreate() && ! $request->user()->can('departments.edit')) {
            return [];
        }

        return Department::managerCandidates()
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => $user->name,
                'department' => $user->department,
                'designation' => $user->designation,
            ])->values()->all();
    }
}