<?php

namespace App\Services\AI\Providers;

use App\Enums\AiProvider;
use App\Services\AI\AiRequest;
use App\Services\AI\AiResponse;

interface AiClient
{
    public function provider(): AiProvider;

    /** Configured (API key present) and enabled. */
    public function available(): bool;

    /** Input tokens for budgeting (exact where the provider offers a free counter). */
    public function countInputTokens(AiRequest $request, string $model): int;

    /** @throws \App\Services\AI\AiProviderException */
    public function send(AiRequest $request, string $model): AiResponse;
}
