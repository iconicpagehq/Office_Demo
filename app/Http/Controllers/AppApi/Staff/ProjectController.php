<?php

namespace App\Http\Controllers\AppApi\Staff;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Http\Controllers\ProjectController as WebProjectController;
use App\Models\Project;
use App\Models\ProjectUpdate;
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
            ->with([
                'customer',
                'creator',
                'updates' => fn ($q) => $q->with('author:id,name,avatar')->latest('id'),
            ])
            ->withCount([
                'tasks as total_tasks_count',
                'tasks as completed_tasks_count' => fn ($inner) => $inner->where('status', 'completed'),
            ])
            ->findOrFail($project->id);

        $project->load(['tasks' => fn ($query) => $query->with('assignee')->latest('id')]);

        $payload = $this->projectPayload($project, true);
        $payload['updates'] = $project->updates->map(fn (ProjectUpdate $u) => [
            'id' => $u->id,
            'body' => $u->body,
            'client_visible' => (bool) $u->client_visible,
            'created_at' => $this->iso($u->created_at),
            'author' => $this->userBrief($u->author),
        ])->values()->all();

        return $this->sendResponse($payload, 'Project loaded.');
    }

    public function updates(Request $request, Project $project)
    {
        abort_unless($project->canBeAccessedBy($request->user()), 403, 'You do not have access to this project.');

        $updates = $project->updates()
            ->with('author:id,name,avatar')
            ->latest('id')
            ->paginate($this->perPage($request));

        return $this->paginated(
            $updates,
            $updates->getCollection()->map(fn (ProjectUpdate $u) => [
                'id' => $u->id,
                'body' => $u->body,
                'client_visible' => (bool) $u->client_visible,
                'created_at' => $this->iso($u->created_at),
                'author' => $this->userBrief($u->author),
            ])->values()->all(),
            'Project updates loaded.'
        );
    }

    public function storeUpdate(Request $request, Project $project, WebProjectController $webProjects)
    {
        return $webProjects->storeUpdate($request, $project);
    }

    public function destroyUpdate(Request $request, Project $project, ProjectUpdate $update, WebProjectController $webProjects)
    {
        return $webProjects->destroyUpdate($request, $project, $update);
    }
}
