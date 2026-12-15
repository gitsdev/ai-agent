<?php

namespace App\Services\AI;

use App\Enums\AiProvider;
use App\Models\AiUsageLog;

final class AiResult
{
    public function __construct(
        public readonly array $data,
        public readonly AiProvider $provider,
        public readonly string $model,
        public readonly AiUsageLog $log,
        public readonly string $promptVersion,
        public readonly ?string $fallbackReason = null,
    ) {}
}
