<?php

namespace App\Models;

use App\Enums\ExtractionMethod;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class DataProvenance extends Model
{
    protected $table = 'data_provenance';

    protected $fillable = [
        'entity_type', 'entity_id', 'field', 'value_snapshot', 'source_url', 'data_source_id', 'extraction_method',
        'confidence', 'is_ai_inference', 'retrieved_at', 'last_verified_at',
    ];

    protected $casts = [
        'extraction_method' => ExtractionMethod::class,
        'is_ai_inference' => 'boolean',
        'retrieved_at' => 'datetime',
        'last_verified_at' => 'datetime',
    ];

    public function entity(): MorphTo
    {
        return $this->morphTo();
    }

    public function dataSource(): BelongsTo
    {
        return $this->belongsTo(DataSource::class);
    }
}
