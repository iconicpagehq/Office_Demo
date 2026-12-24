<?php

namespace App\Services\Assistant\Tools;

use App\Models\User;
use App\Rbac\Rbac;
use App\Services\Assistant\ToolResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * One read-only question the assistant can ask the database.
 */
abstract class Tool
{
    protected const MAX_ROWS = 50;

    abstract public function name(): string;

    abstract protected function description(): string;

    /**
     * @return array<string, array<string, mixed>>  Gemini property schemas
     */
    abstract protected function properties(): array;

    /**
     * @return array<string, mixed>  Laravel validation rules
     */
    abstract public function rules(): array;

    /**
     * $user is passed to every tool so team and own scopes can be added later.
     *
     * @param  array<string, mixed>  $args  validated
     */
    abstract public function run(array $args, User $user): ToolResult;

    /**
     * @return list<string>
     */
    protected function required(): array
    {
        return [];
    }

    /**
     * @return array<string, mixed>
     */
    public function declaration(): array
    {
        $declaration = ['name' => $this->name(), 'description' => $this->description()];

        if ($this->properties() !== []) {
            $declaration['parameters'] = ['type' => 'object', 'properties' => $this->properties()];

            if ($this->required() !== []) {
                $declaration['parameters']['required'] = $this->required();
            }
        }

        return $declaration;
    }

    // ------------------------------------------------------------ helpers

    /**
     * Staff who can be assigned work and mark attendance.
     */
    protected function employees(): Builder
    {
        return User::query()->active()
            ->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', [Rbac::ADMIN_ROLE, Rbac::CLIENT_REPORTING_ROLE]));
    }

    protected function limit(array $args): int
    {
        return min(self::MAX_ROWS, max(1, (int) ($args['limit'] ?? 20)));
    }

    protected function short(?string $text, int $length = 160): ?string
    {
        $text = trim(strip_tags((string) $text));

        return $text === '' ? null : Str::limit($text, $length);
    }

    protected static function column(string $key, string $label, string $format = 'text'): array
    {
        return compact('key', 'label', 'format');
    }

    /**
     * @param  list<array<string, mixed>>  $columns
     * @param  list<array<string, mixed>>  $rows  `_href` links a row to its record
     */
    protected static function table(string $title, array $columns, array $rows, ?int $total = null): array
    {
        return ['type' => 'table', 'title' => $title, 'columns' => $columns, 'rows' => $rows, 'total_count' => $total ?? count($rows)];
    }

    /**
     * @param  list<array{label: string, value: mixed, format?: string}>  $items
     */
    protected static function kpi(array $items): array
    {
        return ['type' => 'kpi', 'items' => $items];
    }
}
