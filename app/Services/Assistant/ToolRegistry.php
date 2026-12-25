<?php

namespace App\Services\Assistant;

use App\Services\Assistant\Tools\Tool;

/**
 * The fixed list of things the assistant can do. Anything not here, it cannot.
 */
class ToolRegistry
{
    private const TOOLS = [
        Tools\FindRecords::class,
        Tools\GetTasks::class,
        Tools\GetEmployeeStatus::class,
        Tools\GetProject::class,
        Tools\GetInvoices::class,
        Tools\GetLeads::class,
        Tools\ChangeLead::class,
        Tools\GetAttendance::class,
        Tools\CreateTask::class,
    ];

    /**
     * @return array<string, Tool>
     */
    public function all(): array
    {
        $tools = [];

        foreach (self::TOOLS as $class) {
            $tool = app($class);
            $tools[$tool->name()] = $tool;
        }

        return $tools;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function declarations(): array
    {
        return array_values(array_map(fn (Tool $tool) => $tool->declaration(), $this->all()));
    }
}
