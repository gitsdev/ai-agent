<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\User;

class CompanyPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('leads.review');
    }

    public function view(User $user, Company $company): bool
    {
        return $user->can('leads.review');
    }

    public function create(User $user): bool
    {
        return $user->can('leads.review');
    }

    public function update(User $user, Company $company): bool
    {
        return $user->can('leads.review');
    }

    /** Permanent deletion (also used for erasure requests): managers and admins. */
    public function delete(User $user, Company $company): bool
    {
        return $user->can('campaigns.approve');
    }
}
