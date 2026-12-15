<?php

namespace App\Models;

use App\Enums\LeadListStatus;
use App\Enums\MembershipStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

class LeadList extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = ['name', 'description', 'status', 'discovery_limit', 'owner_id', 'duplicated_from_id', 'activated_at'];

    protected $casts = [
        'status' => LeadListStatus::class,
        'activated_at' => 'datetime',
    ];

    public function criteria(): HasOne
    {
        return $this->hasOne(LeadListCriteria::class);
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function companies(): BelongsToMany
    {
        return $this->belongsToMany(Company::class, 'lead_list_companies')
            ->using(LeadListCompany::class)
            ->withPivot(['id', 'status', 'added_by', 'added_via'])
            ->withTimestamps();
    }

    public function discoveryJobs(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(DiscoveryJob::class)->latest('id');
    }

    public function latestDiscoveryJob(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(DiscoveryJob::class)->latestOfMany();
    }

    public function includedCompanies(): BelongsToMany
    {
        return $this->companies()->wherePivotIn('status', [MembershipStatus::Included->value, MembershipStatus::Finalized->value]);
    }
}
