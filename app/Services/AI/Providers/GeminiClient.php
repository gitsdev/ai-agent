<?php

namespace App\Services\AI\Providers;

use App\Enums\AiProvider;
use App\Models\AiProviderConfig;
use App\Services\AI\AiProviderException;
use App\Services\AI\AiRequest;
use App\Services\AI\AiResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Google Gemini over REST with JSON-schema response mode (PLAN §6.5). Requests per minute are capped
 * from the provider settings; token counts come from usageMetadata (thinking tokens billed as output).
 */
class GeminiClient implements AiClient
{
    public function provider(): AiProvider
    {
        return AiProvider::Gemini;
    }

    public function available(): bool
    {
        $cfg = AiProviderConfig::where('provider', AiProvider::Gemini->value)->first();

        return filled(config('guild.ai.gemini.api_key')) && $cfg && $cfg->is_enabled && filled($cfg->model);
    }

    public function countInputTokens(AiRequest $request, string $model): int
    {
        return (int) ceil(mb_strlen($request->system.$request->user) / 4);
    }

    public function send(AiRequest $request, string $model): AiResponse
    {
        $rpm = (int) (AiProviderConfig::where('provider', AiProvider::Gemini->value)->value('requests_per_minute') ?: 10);
        if (! RateLimiter::attempt('gemini-rpm', $rpm, fn () => true, 60)) {
            throw new AiProviderException('Gemini requests-per-minute limit reached.', retryable: true);
        }

        $url = rtrim((string) config('guild.ai.gemini.base_url'), '/')."/models/{$model}:generateContent";
        try {
            $res = Http::withHeaders(['x-goog-api-key' => (string) config('guild.ai.gemini.api_key')])
                ->timeout((int) config('guild.ai.gemini.timeout_seconds'))->connectTimeout(5)
                ->acceptJson()
                ->post($url, [
                    'systemInstruction' => ['parts' => [['text' => $request->system]]],
                    'contents' => [['role' => 'user', 'parts' => [['text' => $request->user]]]],
                    'generationConfig' => [
                        'responseMimeType' => 'application/json',
                        'responseJsonSchema' => $request->schema,
                        'maxOutputTokens' => max($request->maxTokens, 4096),   // cheap; leaves room for thinking tokens
                        'temperature' => 0.2,
                    ],
                ]);
        } catch (ConnectionException $e) {
            throw new AiProviderException('Gemini connection: '.$e->getMessage(), retryable: true);
        }

        if ($res->failed()) {
            $msg = $res->json('error.message') ?? ('HTTP '.$res->status());
            throw new AiProviderException("Gemini: {$msg}", retryable: $res->status() === 429 || $res->serverError());
        }

        $candidate = $res->json('candidates.0') ?? [];
        $text = collect($candidate['content']['parts'] ?? [])->reject(fn ($p) => $p['thought'] ?? false)->pluck('text')->implode('');
        $finish = $candidate['finishReason'] ?? null;
        $usage = $res->json('usageMetadata') ?? [];
        $data = json_decode($text, true);

        return new AiResponse(
            data: is_array($data) ? $data : null,
            text: $text,
            inputTokens: (int) ($usage['promptTokenCount'] ?? 0),
            outputTokens: (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0),
            model: $model,
            stopReason: $finish,
            refused: in_array($finish, ['SAFETY', 'PROHIBITED_CONTENT', 'BLOCKLIST', 'SPII'], true) || $res->json('promptFeedback.blockReason') !== null,
            truncated: $finish === 'MAX_TOKENS',
        );
    }
}
