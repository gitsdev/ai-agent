<?php

namespace App\Models;

use App\Enums\ReviewStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Company extends Model
{
    use HasFactory;

    protected $fillable = [
        'name', 'normalized_name', 'registered_name', 'primary_domain', 'website', 'industry_id', 'business_category_id',
        'country_code', 'region', 'city', 'address', 'postal_code', 'phone_e164', 'general_email', 'description',
        'services', 'locations_count', 'size_estimate', 'social_links', 'tech_indicators', 'business_status',
        'opportunity_score', 'review_status', 'dedupe_key', 'linkedin_url', 'last_enriched_at', 'created_by',
        'email_pattern', 'email_domain', 'mx_valid', 'mx_checked_at', 'owner_identified',
    ];

    protected $casts = [
        'services' => 'array',
        'social_links' => 'array',
        'tech_indicators' => 'array',
        'review_status' => ReviewStatus::class,
        'last_enriched_at' => 'datetime',
        'mx_valid' => 'boolean',
        'mx_checked_at' => 'datetime',
        'owner_identified' => 'boolean',
    ];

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

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class)->orderBy('priority')->orderBy('full_name');
    }

    public function emails(): HasMany
    {
        return $this->hasMany(ContactEmail::class);
    }

    public function enrichments(): HasMany
    {
        return $this->hasMany(WebsiteEnrichment::class);
    }

    public function latestEnrichment(): HasOne
    {
        return $this->hasOne(WebsiteEnrichment::class)->latestOfMany();
    }

    public function locations(): HasMany
    {
        return $this->hasMany(CompanyLocation::class);
    }

    public function leadLists(): BelongsToMany
    {
        return $this->belongsToMany(LeadList::class, 'lead_list_companies')
            ->using(LeadListCompany::class)
            ->withPivot(['id', 'status', 'added_by', 'added_via'])
            ->withTimestamps();
    }

    public function provenance(): MorphMany
    {
        return $this->morphMany(DataProvenance::class, 'entity')->latest('retrieved_at');
    }

    public function scopeSearch(Builder $q, ?string $term): Builder
    {
        $term = trim((string) $term);
        if ($term === '') {
            return $q;
        }

        return $q->where(function (Builder $w) use ($term) {
            $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';
            $w->where('name', 'like', $like)
                ->orWhere('registered_name', 'like', $like)
                ->orWhere('primary_domain', 'like', $like)
                ->orWhere('city', 'like', $like);
        });
    }
}
