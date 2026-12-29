<?php

namespace App\Http\Controllers\AppApi\Client;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Controllers\AppApi\Concerns\ApiHelpers;
use App\Http\Controllers\AppApi\Concerns\SerializesDomain;
use App\Models\Project;
use App\Services\ClientPortalQueryService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProjectController extends BaseApiController
{
    use ApiHelpers, SerializesDomain;

    public function index(Request $request, ClientPortalQueryService $portal)
    {
        $validated = $request->validate([
            'customer' => 'nullable',
            'search' => 'nullable|string|max:100',
            'status' => ['nullable', Rule::in(['planning', 'in_progress', 'active', 'on_hold', 'completed', 'cancelled'])],
            'sort' => 'nullable|in:newest,oldest',
        ]);

        $user = $request->user();
        $customerId = $portal->resolveCustomerId($user, $validated['customer'] ?? null);
        $search = trim((string) ($validated['search'] ?? ''));
        $status = $validated['status'] ?? null;

        $query = $portal->projects($user, $customerId)
            ->when($search !== '', function (Builder $builder) use ($search) {
                $builder->where(function (Builder $inner) use ($search) {
                    $inner->where('projects.title', 'like', "%{$search}%")
                        ->orWhere('projects.client_update', 'like', "%{$search}%")
                        ->orWhereHas('customer', fn (Builder $customer) => $customer->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($status !== null, fn (Builder $builder) => $builder->where('projects.status', $status));

        $sort = $validated['sort'] ?? 'newest';
        $sort === 'oldest'
            ? $query->orderBy('projects.client_updated_at')->orderBy('projects.id')
            : $query->orderByDesc('projects.client_updated_at')->orderByDesc('projects.id');

        $projects = $query->paginate($this->perPage($request));

        return $this->paginated(
            $projects,
            $projects->getCollection()->map(fn (Project $project) => $this->projectPayload($project))->values()->all(),
            'Projects loaded.'
        );
    }

    public function show(Request $request, int $project, ClientPortalQueryService $portal)
    {
        $record = $portal->findProject($request->user(), $project);
        $record->load([
            'customer:id,name',
            'tasks' => fn ($query) => $query
                ->select(['id', 'project_id', 'title', 'status', 'progress', 'due_date'])
                ->where('status', '!=', 'cancelled')
                ->orderByRaw("CASE
                    WHEN status = 'in_progress' THEN 1
                    WHEN status = 'in_review' THEN 2
                    WHEN status IN ('open', 'pending') THEN 3
                    WHEN status = 'completed' THEN 4
                    ELSE 5 END")
                ->orderBy('due_date'),
            'milestones' => fn ($query) => $query
                ->select(['id', 'project_id', 'title', 'due_date', 'status', 'completed_at'])
                ->orderBy('due_date')
                ->orderBy('id'),
            'deliverables' => fn ($query) => $query
                ->select(['id', 'project_id', 'title', 'description', 'status', 'proof_url', 'due_date', 'approved_at'])
                ->orderBy('due_date')
                ->orderBy('id'),
            'updates' => fn ($query) => $query
                ->where('client_visible', true)
                ->with('author:id,name')
                ->orderByDesc('id'),
        ]);

        return $this->sendResponse(
            [
                ...$this->projectPayload($record),
                'progress' => $record->completionPercentageFromCounts(
                    (int) $record->total_tasks_count,
                    (int) $record->completed_tasks_count
                ),
                'tasks' => $record->tasks->map(fn ($task) => [
                    'id' => $task->id,
                    'title' => $task->title,
                    'status' => $task->status,
                    'status_label' => $task->statusLabel(),
                    'progress' => (int) $task->progress,
                    'due_date' => $task->due_date?->toDateString(),
                ])->values(),
                'milestones' => $record->milestones->map(fn ($milestone) => [
                    'id' => $milestone->id,
                    'title' => $milestone->title,
                    'status' => $milestone->status,
                    'due_date' => $milestone->due_date?->toDateString(),
                    'completed_at' => $milestone->completed_at?->toIso8601String(),
                ])->values(),
                'deliverables' => $record->deliverables->map(fn ($deliverable) => [
                    'id' => $deliverable->id,
                    'title' => $deliverable->title,
                    'description' => $deliverable->description,
                    'status' => $deliverable->status,
                    'proof_url' => $this->withoutCredentials($deliverable->proof_url),
                    'due_date' => $deliverable->due_date?->toDateString(),
                    'approved_at' => $deliverable->approved_at?->toIso8601String(),
                ])->values(),
                'updates' => $record->updates->map(fn ($update) => [
                    'id' => $update->id,
                    'body' => $update->body,
                    'author_name' => $update->author?->name ?? 'Project Team',
                    'created_at' => $update->created_at?->toIso8601String(),
                ])->values(),
            ],
            'Project loaded.'
        );
    }
}