<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The only place this app talks to Google Gemini.
 *
 * gemini-flash-latest answers 503 whenever the key's tier is saturated, so every
 * call walks the configured model list instead of trusting one name to be up.
 */
class GeminiClient
{
    /**
     * Send one prompt and return the model's text answer.
     *
     * @param  bool  $asJson  ask for a JSON object rather than prose
     *
     * @throws RuntimeException when no configured model produced anything usable
     */
    public function complete(string $prompt, bool $asJson = false, float $temperature = 0.2): string
    {
        $key = trim((string) config('services.gemini.key'));

        if ($key === '') {
            throw new RuntimeException('AI features are not configured on this server.');
        }

        $models = collect([config('services.gemini.model'), config('services.gemini.fallback_model')])
            ->map(fn ($model) => trim((string) $model))
            ->filter()
            ->unique()
            ->values();

        $failure = 'The AI service did not answer. Please try again.';

        foreach ($models as $model) {
            try {
                return $this->call($key, $model, $prompt, $asJson, $temperature);
            } catch (ConnectionException $e) {
                $failure = 'Could not reach the AI service from this server.';
            } catch (RequestException $e) {
                $failure = $this->explain($e->response?->status() ?? 0);
            }
        }

        throw new RuntimeException($failure);
    }

    private function call(string $key, string $model, string $prompt, bool $asJson, float $temperature): string
    {
        $base = rtrim((string) config('services.gemini.base_url'), '/');

        $response = Http::withHeaders(['X-goog-api-key' => $key])
            ->timeout((int) config('services.gemini.timeout', 25))
            ->retry(2, 1500, fn (\Throwable $e) => $this->isTransient($e))
            ->post("{$base}/{$model}:generateContent", [
                'contents' => [
                    ['role' => 'user', 'parts' => [['text' => $prompt]]],
                ],
                'generationConfig' => [
                    'temperature' => $temperature,
                    'maxOutputTokens' => 4000,
                    'responseMimeType' => $asJson ? 'application/json' : 'text/plain',
                ],
            ]);

        $text = trim((string) collect($response->json('candidates.0.content.parts', []))
            ->pluck('text')
            ->implode(''));

        if ($text === '') {
            throw new RuntimeException('The AI service returned an empty answer. Please try again.');
        }

        return $text;
    }

    /**
     * Retry only what a short wait can fix; anything else moves to the next model.
     */
    private function isTransient(\Throwable $e): bool
    {
        if ($e instanceof ConnectionException) {
            return true;
        }

        return $e instanceof RequestException
            && in_array($e->response?->status(), [408, 429, 500, 502, 503, 504], true);
    }

    /**
     * Turn an upstream status into something a user can act on.
     */
    private function explain(int $status): string
    {
        return match (true) {
            in_array($status, [401, 403], true) => 'The AI service rejected the API key.',
            $status === 404 => 'The configured AI model is not available to this API key.',
            $status === 429 => 'The AI service hit its rate limit. Try again in a minute.',
            $status === 503 => 'The AI service is busy right now. Try again in a minute.',
            default => 'The AI service could not finish this request. Please try again.',
        };
    }
}
