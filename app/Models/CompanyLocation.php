<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompanyLocation extends Model
{
    protected $fillable = ['company_id', 'label', 'country_code', 'city', 'address', 'phone_e164', 'latitude', 'longitude'];

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
