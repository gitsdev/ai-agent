<?php

namespace App\Services\Provenance;

use App\Enums\ExtractionMethod;
use App\Models\DataProvenance;
use Illuminate\Database\Eloquent\Model;

/**
 * Records where each fact came from (PRD §11 Data Provenance).
 */
class ProvenanceRecorder
{
    public function record(
        Model $entity,
        string $field,
        mixed $value,
        ExtractionMethod $method,
        ?string $sourceUrl = null,
        ?int $dataSourceId = null,
        ?int $confidence = null,
    ): DataProvenance {
        return DataProvenance::create([
            'entity_type' => $entity->getMorphClass(),
            'entity_id' => $entity->getKey(),
            'field' => $field,
            'value_snapshot' => is_scalar($value) || $value === null ? $value : json_encode($value),
            'source_url' => $sourceUrl,
            'data_source_id' => $dataSourceId,
            'extraction_method' => $method,
            'confidence' => $confidence,
            'is_ai_inference' => $method->isAi(),
            'retrieved_at' => now(),
        ]);
    }

    /** Record one provenance row per non-empty field. */
    public function recordMany(Model $entity, array $fields, ExtractionMethod $method, ?string $sourceUrl = null, ?int $dataSourceId = null, ?int $confidence = null): void
    {
        foreach ($fields as $field => $value) {
            if ($value !== null && $value !== '' && $value !== []) {
                $this->record($entity, $field, $value, $method, $sourceUrl, $dataSourceId, $confidence);
            }
        }
    }
}
