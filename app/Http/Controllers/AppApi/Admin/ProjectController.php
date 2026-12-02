<?php

namespace App\Http\Controllers\AppApi\Admin;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\Project;
use App\Models\Task;
use Illuminate\Http\Request;

class ProjectController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    public function index(Request $request)
    {
        $query = Project::query()
            ->forUser($request->user())
            ->with('customer')
            ->withCount([
                'tasks as total_tasks_count',
                'tasks as completed_tasks_count' => fn ($inner) => $inner->where('status', 'completed'),
            ]);

        if ($request->filled('status')) {
            $query->where('status', $request->query('status'));
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->integer('customer_id'));
        }

        if ($request->filled('department')) {
            $query->where('department', $request->query('department'));
        }

        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($inner) use ($search) {
                $inner->where('title', 'like', "%{$search}%")
                    ->orWhere('client_name', 'like', "%{$search}%")
                    ->orWhere('description', 'like', "%{$search}%");
            });
        }

        $projects = $query->latest()->paginate($this->perPage($request));

        return $this->paginated(
            $projects,
            $projects->getCollection()->map(fn (Project $project) => $this->projectPayload($project))->values()->all(),
            'Projects loaded.'
        );
    }

    public function show(Request $request, Project $project)
    {
        $project = Project::query()
            ->forUser($request->user())
            ->with(['customer', 'creator'])
            ->withCount([
                'tasks as total_tasks_count',
                'tasks as completed_tasks_count' => fn ($inner) => $inner->where('status', 'completed'),
            ])
            ->findOrFail($project->id);

        $project->load(['tasks' => fn ($query) => $query->with('assignee')->latest('id')]);

        return $this->sendResponse($this->projectPayload($project, true), 'Project loaded.');
    }

    public function store(Request $request)
    {
        $validated = $this->validateProject($request, false);

        $project = Project::create([
            'title' => $validated['title'],
            'description' => $validated['description'] ?? null,
            'client_name' => $validated['client_name'] ?? null,
            'customer_id' => $validated['customer_id'] ?? null,
            'client_visible' => (bool) ($validated['client_visible'] ?? false),
            'client_update' => $validated['client_update'] ?? null,
            'client_updated_at' => filled($validated['client_update'] ?? null) ? now() : null,
            'department' => $validated['department'] ?? null,
            'status' => $validated['status'] ?? 'active',
            'color' => $validated['color'] ?? 'indigo',
            'due_date' => $validated['due_date'] ?? null,
            'created_by' => $request->user()->id,
        ]);

        return $this->sendResponse($this->projectPayload($project->load('customer')), 'Project created.', 201);
    }

    public function update(Request $request, Project $project)
    {
        abort_unless($project->canBeManagedBy($request->user()), 403, 'You cannot manage this project.');

        $validated = $this->validateProject($request, true);

        if (array_key_exists('client_update', $validated)) {
            $validated['client_updated_at'] = filled($validated['client_update']) ? now() : null;
        }

        $project->update($validated);

        return $this->sendResponse($this->projectPayload($project->fresh()->load('customer')), 'Project updated.');
    }

    public function destroy(Request $request, Project $project)
    {
        abort_unless($project->canBeManagedBy($request->user()), 403, 'You cannot manage this project.');

        $project->tasks()->update(['project_id' => null]);
        $project->delete();

        return $this->sendResponse([], 'Project deleted.');
    }

    public function tasks(Request $request, Project $project)
    {
        $project = Project::query()->forUser($request->user())->findOrFail($project->id);

        $tasks = $project->tasks()
            ->with(['assignee', 'creator', 'project'])
            ->when($request->filled('status'), fn ($query) => $query->where('status', $request->query('status')))
            ->paginate($this->perPage($request));

        return $this->paginated(
            $tasks,
            $tasks->getCollection()->map(fn (Task $task) => $this->taskPayload($task))->values()->all(),
            'Project tasks loaded.'
        );
    }

    private function validateProject(Request $request, bool $partial): array
    {
        $required = $partial ? 'sometimes|required' : 'required';

        return $request->validate([
            'title' => $required . '|string|max:150',
            'description' => 'nullable|string',
            'client_name' => 'nullable|string|max:150',
            'customer_id' => 'nullable|integer|exists:customers,id',
            'client_visible' => 'nullable|boolean',
            'client_update' => 'nullable|string|max:5000',
            'department' => 'nullable|string|max:60',
            'status' => ($partial ? 'sometimes|' : 'nullable|') . 'in:active,completed,on_hold,archived',
            'color' => 'nullable|string|in:indigo,violet,emerald,amber,rose,sky',
            'due_date' => 'nullable|date',
        ]);
    }
}