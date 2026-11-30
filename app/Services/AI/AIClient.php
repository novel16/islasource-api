<?php

namespace App\Services\AI;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class AIClient
{
    /**
     * Send an interaction turn to the Gemini Interactions API (/v1beta/interactions).
     *
     * @param  string|array<int, array<string, mixed>>  $input
     * @param  array<int, array<string, mixed>>  $tools
     * @return array{
     *   status_code: int,
     *   id: ?string,
     *   text: string,
     *   function_calls: array<int, array{id: string, name: string, arguments: array<string, mixed>}>,
     *   error: ?string
     * }
     */
    public function interact(
        string|array $input,
        string $systemInstruction,
        array $tools = [],
        ?string $previousInteractionId = null,
    ): array {
        $apiKey = trim((string) config('services.gemini.api_key', ''));
        if ($apiKey === '') {
            throw new RuntimeException('GEMINI_API_KEY is not configured.');
        }

        $baseUrl = rtrim((string) config('services.gemini.base_url', 'https://generativelanguage.googleapis.com/v1beta'), '/');
        $model = trim((string) config('services.gemini.model', 'gemini-3.5-flash-lite'));
        $timeout = max(5, (int) config('services.gemini.timeout', 20));

        $payload = [
            'model' => $model,
            'system_instruction' => $systemInstruction,
            'input' => $input,
        ];

        if ($tools !== []) {
            $payload['tools'] = $tools;
        }

        if ($previousInteractionId !== null && $previousInteractionId !== '') {
            $payload['previous_interaction_id'] = $previousInteractionId;
        }

        try {
            $response = Http::withHeaders([
                'x-goog-api-key' => $apiKey,
            ])
                ->acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->post($baseUrl.'/interactions', $payload);
        } catch (ConnectionException $exception) {
            return [
                'status_code' => 504,
                'id' => null,
                'text' => '',
                'function_calls' => [],
                'error' => $exception->getMessage(),
            ];
        }

        $body = $response->json();
        if (! $response->successful() || ! is_array($body)) {
            $errorMsg = is_array($body)
                ? (string) data_get($body, 'error.message', 'Gemini Interactions API error.')
                : 'Invalid Gemini Interactions API response.';

            return [
                'status_code' => $response->status(),
                'id' => null,
                'text' => '',
                'function_calls' => [],
                'error' => $errorMsg,
            ];
        }

        return [
            'status_code' => $response->status(),
            'id' => is_string($body['id'] ?? null) && $body['id'] !== '' ? $body['id'] : null,
            'text' => $this->extractText($body),
            'function_calls' => $this->extractFunctionCalls($body),
            'error' => null,
        ];
    }

    /** @param array<string, mixed> $body */
    private function extractText(array $body): string
    {
        $segments = [];

        foreach ($this->candidateItems($body) as $item) {
            if (($item['type'] ?? null) === 'text' && is_string($item['text'] ?? null)) {
                $trimmed = trim($item['text']);
                if ($trimmed !== '') {
                    $segments[] = $trimmed;
                }

                continue;
            }

            if (($item['type'] ?? null) === 'model_output' && is_array($item['content'] ?? null)) {
                foreach ($item['content'] as $block) {
                    if (is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null)) {
                        $trimmed = trim($block['text']);
                        if ($trimmed !== '') {
                            $segments[] = $trimmed;
                        }
                    }
                }
            }
        }

        if ($segments !== []) {
            return implode("\n\n", $segments);
        }

        if (is_string($body['output_text'] ?? null)) {
            return trim($body['output_text']);
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<int, array{id: string, name: string, arguments: array<string, mixed>}>
     */
    private function extractFunctionCalls(array $body): array
    {
        $calls = [];
        $seenIds = [];

        foreach ($this->candidateItems($body) as $index => $item) {
            if (($item['type'] ?? null) !== 'function_call') {
                continue;
            }

            $name = is_string($item['name'] ?? null) ? trim($item['name']) : '';
            if ($name === '') {
                continue;
            }

            $callId = is_string($item['id'] ?? null) && $item['id'] !== ''
                ? $item['id']
                : 'call_'.$index;

            if (isset($seenIds[$callId])) {
                continue;
            }
            $seenIds[$callId] = true;

            $rawArgs = $item['arguments'] ?? [];
            if (is_string($rawArgs)) {
                $decoded = json_decode($rawArgs, true);
                $arguments = is_array($decoded) ? $decoded : [];
            } elseif (is_array($rawArgs)) {
                $arguments = $rawArgs;
            } else {
                $arguments = [];
            }

            $calls[] = [
                'id' => $callId,
                'name' => $name,
                'arguments' => $arguments,
            ];
        }

        return $calls;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<int, array<string, mixed>>
     */
    private function candidateItems(array $body): array
    {
        foreach (['outputs', 'steps'] as $key) {
            if (! is_array($body[$key] ?? null)) {
                continue;
            }

            $items = [];
            foreach ($body[$key] as $entry) {
                if (is_array($entry)) {
                    $items[] = $entry;
                }
            }

            if ($items !== []) {
                return $items;
            }
        }

        return [];
    }
}
