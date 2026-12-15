<?php

namespace Tests\Support;

use App\Services\AI\AiProviderException;
use App\Services\AI\AiRequest;
use App\Services\AI\AiResponse;
use App\Services\AI\Providers\ClaudeClient;

/** Scripted Claude client: queue responses (array data, 'refusal', or an AiProviderException). */
class FakeClaude extends ClaudeClient
{
    public array $queue = [];

    public array $sent = [];

    public bool $enabled = true;

    public int $inputTokens = 1000;

    public int $outputTokens = 500;

    public function available(): bool
    {
        return $this->enabled;
    }

    public function countInputTokens(AiRequest $request, string $model): int
    {
        return $this->inputTokens;
    }

    public function send(AiRequest $request, string $model): AiResponse
    {
        $this->sent[] = $request;
        $next = array_shift($this->queue) ?? [];
        if ($next instanceof AiProviderException) {
            throw $next;
        }
        if ($next === 'refusal') {
            return new AiResponse(null, '', $this->inputTokens, 10, $model, 'refusal', refused: true);
        }

        return new AiResponse($next, json_encode($next), $this->inputTokens, $this->outputTokens, $model, 'end_turn');
    }
}
