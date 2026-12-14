<?php

namespace App\Services\Leads;

use App\Enums\ExtractionMethod;

/** Where a batch of data came from; passed to the resolvers so every fact is traceable. */
final class ProvenanceContext
{
    public function __construct(
        public readonly ExtractionMethod $method,
        public readonly ?int $dataSourceId = null,
        public readonly ?string $sourceUrl = null,
        public readonly ?int $confidence = null,
        public readonly ?int $userId = null,
    ) {}
}
