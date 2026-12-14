<?php

namespace App\Policies;

use App\Models\CsvImport;
use App\Models\User;

class CsvImportPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('lead_lists.manage');
    }

    public function view(User $user, CsvImport $import): bool
    {
        return $user->can('lead_lists.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('lead_lists.manage');
    }
}
