<?php

namespace App\Models;

use App\Enums\ContactRole;
use App\Enums\ContactStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Contact extends Model
{
    use HasFactory;

    protected $fillable = [
        'company_id', 'full_name', 'normalized_name', 'job_title', 'contact_role', 'priority', 'phone_e164',
        'linkedin_url', 'confidence', 'relevance_score', 'status', 'is_primary', 'created_by',
    ];

    protected $casts = [
        'contact_role' => ContactRole::class,
        'status' => ContactStatus::class,
        'is_primary' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Priority always follows the role (owner = 1 … digital = 7, other = 99).
        static::saving(function (Contact $c) {
            $c->priority = ($c->contact_role ?? ContactRole::Other)->priority();
        });
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    public function emails(): HasMany
    {
        return $this->hasMany(ContactEmail::class);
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
        $like = '%'.str_replace(['%', '_'], ['\%', '\_'], $term).'%';

        return $q->where(fn (Builder $w) => $w->where('full_name', 'like', $like)->orWhere('job_title', 'like', $like));
    }
}
