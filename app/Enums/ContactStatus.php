<?php

namespace App\Enums;

enum ContactStatus: string
{
    use HasOptions;

    case Identified = 'identified';
    case EmailFound = 'email_found';
    case Unavailable = 'unavailable';
}
