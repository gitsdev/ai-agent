<?php

namespace App\Enums;

enum MembershipStatus: string
{
    use HasOptions;

    case Included = 'included';
    case Excluded = 'excluded';
    case Finalized = 'finalized';
}
