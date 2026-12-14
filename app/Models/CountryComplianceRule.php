<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CountryComplianceRule extends Model
{
    protected $fillable = [
        'country_code', 'cold_b2b_email_allowed', 'requires_prior_consent', 'allow_inferred_emails',
        'requires_physical_address', 'requires_unsubscribe_link', 'notes', 'legal_reviewed_at', 'legal_reviewed_by',
    ];

    protected $casts = [
        'cold_b2b_email_allowed' => 'boolean',
        'requires_prior_consent' => 'boolean',
        'allow_inferred_emails' => 'boolean',
        'requires_physical_address' => 'boolean',
        'requires_unsubscribe_link' => 'boolean',
        'legal_reviewed_at' => 'datetime',
    ];

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_code', 'code');
    }
}
