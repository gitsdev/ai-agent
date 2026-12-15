<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyDuplicateCandidate extends Model
{
    protected $fillable = ['company_id', 'duplicate_of_id', 'similarity', 'status', 'resolved_by', 'resolved_at'];

    protected $casts = ['resolved_at' => 'datetime'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function duplicateOf(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'duplicate_of_id');
    }
}
