<?php

namespace App\Policies;

use App\Models\LeadList;
use App\Models\User;

class LeadListPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('lead_lists.manage');
    }

    public function view(User $user, LeadList $list): bool
    {
        return $user->can('lead_lists.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('lead_lists.manage');
    }

    public function update(User $user, LeadList $list): bool
    {
        return $user->can('lead_lists.manage');
    }

    /** Researchers may delete only their own lists; managers/admins any. */
    public function delete(User $user, LeadList $list): bool
    {
        return $user->can('leads.export') || ($user->can('lead_lists.manage') && $list->owner_id === $user->id);
    }
}
