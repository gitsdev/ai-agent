<?php

namespace App\Services\AI;

use App\Enums\AiTaskType;

/** One structured-output request: a stable system prompt, the user content and the JSON schema to return. */
final class AiRequest
{
    public function __construct(
        public readonly AiTaskType $taskType,
        public readonly string $system,
        public readonly string $user,
        public readonly array $schema,
        public readonly string $promptVersion,
        public readonly int $maxTokens = 2000,
        public readonly string $effort = 'low',
    ) {}

    public function withMaxTokens(int $maxTokens, string $effort): self
    {
        return new self($this->taskType, $this->system, $this->user, $this->schema, $this->promptVersion, $maxTokens, $effort);
    }
}
