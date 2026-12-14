<?php

namespace App\Models;

use App\Enums\MembershipStatus;
use Illuminate\Database\Eloquent\Relations\Pivot;

class LeadListCompany extends Pivot
{
    protected $table = 'lead_list_companies';

    public $incrementing = true;

    protected $casts = ['status' => MembershipStatus::class];
}
