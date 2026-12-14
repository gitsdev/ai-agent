<?php

namespace App\Models;

use App\Enums\EmailRequirement;
use App\Enums\WebsiteRequirement;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LeadListCriteria extends Model
{
    protected $table = 'lead_list_criteria';

    protected $fillable = [
        'lead_list_id', 'country_code', 'region', 'city', 'industry_id', 'business_category_id', 'keywords', 'source_urls',
        'target_roles', 'website_requirement', 'email_requirement', 'business_status_requirement',
    ];

    protected $casts = [
        'keywords' => 'array',
        'source_urls' => 'array',
        'target_roles' => 'array',
        'website_requirement' => WebsiteRequirement::class,
        'email_requirement' => EmailRequirement::class,
    ];

    public function leadList(): BelongsTo
    {
        return $this->belongsTo(LeadList::class);
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class, 'country_code', 'code');
    }

    public function industry(): BelongsTo
    {
        return $this->belongsTo(Industry::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(BusinessCategory::class, 'business_category_id');
    }

    public function locationLabel(): string
    {
        $parts = array_filter([$this->city, $this->region]);

        return ($parts ? implode(', ', $parts).', ' : 'All of ').($this->country?->name ?? $this->country_code);
    }
}
