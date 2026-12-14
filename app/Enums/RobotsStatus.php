<?php

namespace App\Enums;

enum RobotsStatus: string
{
    use HasOptions;

    case NotReviewed = 'not_reviewed';
    case Allowed = 'allowed';
    case PartiallyAllowed = 'partially_allowed';
    case Disallowed = 'disallowed';
    case NotApplicable = 'not_applicable';   // APIs, CSV, manual
}
