<?php

namespace App\Enums;

enum Role: string
{
    case Admin = 'admin';           // settings, sources, AI budget, users
    case Manager = 'manager';       // approves campaigns, manages lists
    case Researcher = 'researcher'; // lists, discovery, lead review

    public function label(): string
    {
        return ucfirst($this->value);
    }
}
