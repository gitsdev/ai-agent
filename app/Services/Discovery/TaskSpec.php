<?php

namespace App\Services\Discovery;

/** A unit of discovery work to queue. */
final class TaskSpec
{
    public function __construct(
        public readonly string $type,
        public readonly array $payload = [],
        public readonly ?string $url = null,
    ) {}

    public function hash(string $adapter, ?int $sourceId): string
    {
        $payload = $this->payload;
        ksort($payload);

        return hash('sha256', $adapter.'|'.$sourceId.'|'.$this->type.'|'.$this->url.'|'.json_encode($payload));
    }
}
