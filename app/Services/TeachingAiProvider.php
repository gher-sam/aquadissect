<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class TeachingAiProvider
{
    public static function available(): bool
    {
        $key = config('services.lesson_ai.key');
        $model = config('services.lesson_ai.model');

        return is_string($key) && trim($key) !== '' && is_string($model) && trim($model) !== '';
    }

    public static function modelOptions(): array
    {
        $model = config('services.lesson_ai.model');
        $options = ['model' => $model];
        if (in_array($model, ['gpt-6-sol', 'gpt-6-luna'], true)) {
            $options['reasoning'] = ['effort' => 'none'];
        }

        return $options;
    }

    public function propose(string $name, array $schema, string $instructions, array $material, int $maxTokens): ?object
    {
        if (! self::available()) {
            return null;
        }
        try {
            $response = Http::withToken(config('services.lesson_ai.key'))->acceptJson()
                ->withoutRedirecting()->connectTimeout(5)->timeout(25)
                ->post('https://api.openai.com/v1/responses', [
                    ...self::modelOptions(),
                    'store' => false,
                    'max_output_tokens' => $maxTokens,
                    'instructions' => $instructions,
                    'input' => json_encode($material, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                    'text' => ['format' => [
                        'type' => 'json_schema', 'name' => $name, 'strict' => true, 'schema' => $schema,
                    ]],
                ]);
        } catch (ConnectionException) {
            return null;
        }
        $output = $response->json('output');
        if (! $response->successful() || $response->json('status') !== 'completed' || ! is_array($output)) {
            return null;
        }
        $messages = array_values(array_filter($output, fn ($item) => is_array($item) && ($item['type'] ?? null) === 'message'));
        $parts = $messages[0]['content'] ?? null;
        if (count($messages) !== 1 || ! is_array($parts) || count($parts) !== 1 || ($parts[0]['type'] ?? '') !== 'output_text') {
            return null;
        }
        $text = $parts[0]['text'] ?? null;
        if (! is_string($text) || strlen($text) > 32000) {
            return null;
        }
        $result = json_decode($text, false, 8);

        return is_object($result) ? $result : null;
    }
}
