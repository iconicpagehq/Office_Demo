<?php

namespace App\Services\Assistant;

use App\Models\User;
use App\Services\GeminiClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * The tool loop: ask Gemini, run the tools it picks, hand back the results,
 * repeat until it answers in words.
 */
class ChatService
{
    public function __construct(
        private readonly GeminiClient $client,
        private readonly ToolRegistry $registry,
    ) {
    }

    /**
     * @param  list<array{role: string, text: string}>  $history  oldest first
     * @return array{text: string, blocks: list<array<string, mixed>>, model: string, prompt_tokens: int, output_tokens: int, calls: list<array<string, mixed>>}
     *
     * @throws RuntimeException with a message fit to show the admin
     */
    public function answer(User $user, array $history, string $question): array
    {
        $failure = new RuntimeException('AI features are not configured on this server.');

        // A model that just failed goes last, so one outage is not waited out on every question.
        $models = collect($this->client->models())
            ->sortBy(fn (string $model) => Cache::has("assistant-model-down:{$model}") ? 1 : 0)
            ->values();

        foreach ($models as $model) {
            try {
                return $this->run($model, $user, $history, $question);
            } catch (RuntimeException $e) {
                // Start the question again on the next model.
                Cache::put("assistant-model-down:{$model}", true, now()->addMinutes((int) config('assistant.model_cooldown_minutes', 5)));
                $failure = $e;
            }
        }

        throw $failure;
    }

    private function run(string $model, User $user, array $history, string $question): array
    {
        $deadline = microtime(true) + (int) config('assistant.deadline', 60);
        $rounds = (int) config('assistant.max_tool_rounds', 5);
        $tools = $this->registry->all();
        $declarations = $this->registry->declarations();
        $system = SystemPrompt::build();

        // Gemini expects the conversation to open with the user.
        while ($history !== [] && $history[0]['role'] !== 'user') {
            array_shift($history);
        }

        $contents = array_map(fn (array $m) => [
            'role' => $m['role'] === 'assistant' ? 'model' : 'user',
            'parts' => [['text' => Redactor::clean($m['text'])]],
        ], $history);
        $contents[] = ['role' => 'user', 'parts' => [['text' => $question]]];

        $blocks = [];
        $calls = [];
        $promptTokens = 0;
        $outputTokens = 0;

        for ($round = 0; $round <= $rounds; $round++) {
            if (microtime(true) > $deadline) {
                break;
            }

            $reply = $this->client->chat($model, $contents, $declarations, $system);
            $promptTokens += $reply['prompt_tokens'];
            $outputTokens += $reply['output_tokens'];
            $parts = $reply['content']['parts'];

            $requested = array_values(array_filter($parts, fn (array $part) => isset($part['functionCall'])));

            if ($requested === []) {
                $text = trim(implode('', array_map(
                    fn (array $part) => empty($part['thought']) ? (string) ($part['text'] ?? '') : '',
                    $parts,
                )));

                return [
                    'text' => $text !== '' ? $text : 'Here is what I found.',
                    'blocks' => $blocks,
                    'model' => $model,
                    'prompt_tokens' => $promptTokens,
                    'output_tokens' => $outputTokens,
                    'calls' => $calls,
                ];
            }

            if ($round === $rounds) {
                break;
            }

            // Echoed back unchanged, thought signatures included.
            $contents[] = $this->preserveObjects($reply['content']);

            $responses = [];

            foreach ($requested as $part) {
                $call = $part['functionCall'];
                [$result, $log] = $this->execute($tools, (string) ($call['name'] ?? ''), (array) ($call['args'] ?? []), $user);

                $calls[] = $log;
                array_push($blocks, ...$result->blocks);

                $response = ['name' => $call['name'] ?? '', 'response' => ['result' => Redactor::clean($result->model)]];

                if (isset($call['id'])) {
                    $response['id'] = $call['id'];
                }

                $responses[] = ['functionResponse' => $response];
            }

            $contents[] = ['role' => 'user', 'parts' => $responses];
        }

        return [
            'text' => 'That needs more steps than I can take in one go. Please ask about one thing, or narrow it down.',
            'blocks' => $blocks,
            'model' => $model,
            'prompt_tokens' => $promptTokens,
            'output_tokens' => $outputTokens,
            'calls' => $calls,
        ];
    }

    /**
     * @return array{0: ToolResult, 1: array<string, mixed>}
     */
    private function execute(array $tools, string $name, array $args, User $user): array
    {
        $started = microtime(true);
        $error = null;
        $tool = $tools[$name] ?? null;

        if (! $tool) {
            $error = 'Unknown tool.';
            $result = new ToolResult(['error' => $error]);
        } else {
            $validator = Validator::make($args, $tool->rules());

            if ($validator->fails()) {
                // Sent back so the model can correct itself.
                $error = implode(' ', $validator->errors()->all());
                $result = new ToolResult(['error' => $error]);
            } else {
                try {
                    $result = $tool->run($validator->validated(), $user);
                } catch (\Throwable $e) {
                    Log::error('Assistant tool failed', ['tool' => $name, 'exception' => $e]);
                    $error = mb_substr($e->getMessage(), 0, 500);
                    $result = new ToolResult(['error' => 'This information could not be read. Do not guess it.']);
                }
            }
        }

        return [$result, [
            'tool' => mb_substr($name, 0, 60),
            'arguments' => $args,
            'row_count' => $result->rowCount,
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'error' => $error === null ? null : mb_substr($error, 0, 500),
        ]];
    }

    /**
     * PHP decodes an empty JSON object as [], which would go back as a list and
     * be rejected.
     */
    private function preserveObjects(array $content): array
    {
        foreach ($content['parts'] as &$part) {
            if (isset($part['functionCall']) && ($part['functionCall']['args'] ?? null) === []) {
                $part['functionCall']['args'] = new \stdClass();
            }
        }

        return $content;
    }
}
