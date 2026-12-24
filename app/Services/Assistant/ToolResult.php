<?php

namespace App\Services\Assistant;

/**
 * A tool answers twice: `model` is the minimum Gemini needs, `blocks` is what
 * the screen draws straight from PHP and never leaves the server's users.
 */
final class ToolResult
{
    /**
     * @param  array<string, mixed>  $model
     * @param  list<array<string, mixed>>  $blocks
     */
    public function __construct(
        public readonly array $model,
        public readonly array $blocks = [],
        public readonly int $rowCount = 0,
    ) {
    }
}
