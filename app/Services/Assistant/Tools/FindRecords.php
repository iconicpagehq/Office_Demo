<?php

namespace App\Services\Assistant\Tools;

use App\Models\Customer;
use App\Models\Lead;
use App\Models\Project;
use App\Models\User;
use App\Services\Assistant\ToolResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;

class FindRecords extends Tool
{
    private const TYPES = ['employee', 'customer', 'project', 'lead'];

    public function name(): string
    {
        return 'find_records';
    }

    protected function description(): string
    {
        return 'Look up the id of an employee, customer, project or lead by name. Call this before any tool that needs an id.';
    }

    protected function properties(): array
    {
        return [
            'type' => ['type' => 'string', 'enum' => self::TYPES],
            'query' => ['type' => 'string', 'description' => 'Name or part of a name'],
        ];
    }

    protected function required(): array
    {
        return ['type', 'query'];
    }

    public function rules(): array
    {
        return [
            'type' => ['required', Rule::in(self::TYPES)],
            'query' => ['required', 'string', 'max:100'],
        ];
    }

    public function run(array $args, User $user): ToolResult
    {
        $like = '%'.addcslashes(trim($args['query']), '%_\\').'%';
        $search = fn (Builder $q, array $columns) => $q->where(function ($inner) use ($columns, $like) {
            foreach ($columns as $column) {
                $inner->orWhere($column, 'like', $like);
            }
        });

        $matches = match ($args['type']) {
            'employee' => $search($this->employees(), ['name', 'emp_id'])->orderBy('name')->limit(10)->get()
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name, 'detail' => trim("{$u->department} {$u->designation}")]),
            'customer' => $search(Customer::query(), ['name', 'company'])->orderBy('name')->limit(10)->get()
                ->map(fn (Customer $c) => ['id' => $c->id, 'name' => $c->name, 'detail' => (string) $c->company]),
            'project' => $search(Project::query(), ['title', 'client_name'])->orderBy('title')->limit(10)->get()
                ->map(fn (Project $p) => ['id' => $p->id, 'name' => $p->title, 'detail' => (string) $p->client_name]),
            'lead' => $search(Lead::query(), ['name', 'company'])->orderBy('name')->limit(10)->get()
                ->map(fn (Lead $l) => ['id' => $l->id, 'name' => $l->name, 'detail' => (string) $l->company]),
        };

        $matches = $matches->values()->all();

        // Only an ambiguous name is worth showing: the admin has to pick one.
        $blocks = count($matches) > 1 ? [[
            'type' => 'choices',
            'title' => 'Which one did you mean?',
            'items' => array_map(fn (array $m) => ['label' => $m['name'], 'sublabel' => $m['detail']], $matches),
        ]] : [];

        return new ToolResult(['matches' => $matches], $blocks, count($matches));
    }
}
