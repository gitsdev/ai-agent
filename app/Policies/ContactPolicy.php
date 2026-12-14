<?php

namespace App\Policies;

use App\Models\Contact;
use App\Models\User;

class ContactPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('leads.review');
    }

    public function view(User $user, Contact $contact): bool
    {
        return $user->can('leads.review');
    }

    public function create(User $user): bool
    {
        return $user->can('leads.review');
    }

    public function update(User $user, Contact $contact): bool
    {
        return $user->can('leads.review');
    }

    public function delete(User $user, Contact $contact): bool
    {
        return $user->can('campaigns.approve');
    }
}
