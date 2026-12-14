<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessCategory extends Model
{
    protected $fillable = ['industry_id', 'name', 'slug', 'osm_tags', 'sic_codes', 'is_active'];

    protected $casts = ['osm_tags' => 'array', 'sic_codes' => 'array', 'is_active' => 'boolean'];

    public function industry(): BelongsTo
    {
        return $this->belongsTo(Industry::class);
    }
}
