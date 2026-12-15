<?php

namespace App\Services\AI\Providers;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Enums\AiProvider;
use App\Models\AiProviderConfig;
use App\Services\AI\AiProviderException;
use App\Services\AI\AiRequest;
use App\Services\AI\AiResponse;
use GuzzleHttp\Client as GuzzleClient;
use Throwable;

/**
 * Anthropic Claude through the official PHP SDK (PLAN §6.3).
 * - SDK retries are off (maxRetries 0): the router decides about retries, so nothing is billed twice
 *   outside a reservation.
 * - JSON is requested with structured output (output_config.format); assistant prefill is not supported.
 * - Thinking is not configured: Claude Opus 5.5 always thinks; depth is set with output_config.effort.
 *   max_tokens covers thinking + answer, so the reservation (max_tokens × output price) stays an upper bound.
 * - No refusal fallback to another Claude model: a refusal falls back to Gemini instead, which keeps the
 *   cost of every Claude call inside its reservation.
 */
class ClaudeClient implements AiClient
{
    private ?Client $client = null;

    public function provider(): AiProvider
    {
        return AiProvider::Claude;
    }

    public function available(): bool
    {
        return filled(config('guild.ai.claude.api_key'))
            && (bool) AiProviderConfig::where('provider', AiProvider::Claude->value)->value('is_enabled');
    }

    private function client(): Client
    {
        return $this->client ??= new Client(
            apiKey: (string) config('guild.ai.claude.api_key'),
            requestOptions: [
                'transporter' => new GuzzleClient(['timeout' => (float) config('guild.ai.claude.timeout_seconds'), 'connect_timeout' => 5.0]),
                'maxRetries' => 0,
            ],
        );
    }

    private function params(AiRequest $request): array
    {
        return [
            'system' => $request->system,
            'messages' => [['role' => 'user', 'content' => $request->user]],
            'outputConfig' => [
                'effort' => $request->effort,
                'format' => ['type' => 'json_schema', 'schema' => $request->schema],
            ],
        ];
    }

    public function countInputTokens(AiRequest $request, string $model): int
    {
        $p = $this->params($request);
        try {
            // Free endpoint; counts with Claude's own tokenizer, including the structured-output overhead.
            return $this->client()->messages->countTokens(messages: $p['messages'], model: $model, system: $p['system'], outputConfig: $p['outputConfig'])->inputTokens;
        } catch (Throwable) {
            // Conservative fallback: about 3 characters per token, plus 20 %.
            return (int) ceil(mb_strlen($request->system.$request->user.json_encode($request->schema)) / 3 * 1.2) + 300;
        }
    }

    public function send(AiRequest $request, string $model): AiResponse
    {
        $p = $this->params($request);
        try {
            $message = $this->client()->messages->create(
                maxTokens: $request->maxTokens,
                messages: $p['messages'],
                model: $model,
                system: $p['system'],
                outputConfig: $p['outputConfig'],
            );
        } catch (APIStatusException $e) {
            // An error status means the request was not processed into a billable response.
            throw new AiProviderException('Claude: '.$e->getMessage(), mayHaveBeenBilled: false, retryable: in_array($e->status, [429, 500, 529], true));
        } catch (APIConnectionException $e) {
            // Timeout or dropped connection: the request may have completed on Anthropic's side.
            throw new AiProviderException('Claude connection: '.$e->getMessage(), mayHaveBeenBilled: true, retryable: true);
        }

        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }
        $usage = $message->usage;
        $input = $usage->inputTokens + (int) ($usage->cacheCreationInputTokens ?? 0) + (int) ($usage->cacheReadInputTokens ?? 0);
        $refused = $message->stopReason === 'refusal';
        $data = $refused ? null : json_decode($text, true);

        return new AiResponse(
            data: is_array($data) ? $data : null,
            text: $text,
            inputTokens: $input,
            outputTokens: $usage->outputTokens,
            model: $model,
            stopReason: $message->stopReason,
            refused: $refused,
            truncated: $message->stopReason === 'max_tokens',
        );
    }
}
