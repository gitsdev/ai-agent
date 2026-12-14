<?php

namespace App\Policies;

use App\Models\DataSource;
use App\Models\User;

class DataSourcePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('sources.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('sources.manage');
    }

    public function update(User $user, DataSource $source): bool
    {
        return $user->can('sources.manage');
    }

    public function approve(User $user, DataSource $source): bool
    {
        return $user->can('sources.approve') && ! $source->is_system;
    }

    public function delete(User $user, DataSource $source): bool
    {
        return $user->can('sources.manage') && ! $source->is_system;
    }
}
