<?php

namespace App\Services\AI;

final class AiResponse
{
    public function __construct(
        public readonly ?array $data,           // decoded JSON, null when the output was not valid JSON
        public readonly string $text,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        public readonly string $model,
        public readonly ?string $stopReason = null,
        public readonly bool $refused = false,
        public readonly bool $truncated = false,
    ) {}
}
