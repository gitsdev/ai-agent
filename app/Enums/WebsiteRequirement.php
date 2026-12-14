<?php

namespace App\Enums;

enum WebsiteRequirement: string
{
    use HasOptions;

    case Any = 'any';
    case PreferWith = 'prefer_with';
    case With = 'with';
    case Without = 'without';

    public function label(): string
    {
        return match ($this) {
            self::Any => 'With or without website',
            self::PreferWith => 'Prefer businesses with a website',
            self::With => 'Only with a website',
            self::Without => 'Only without a website',
        };
    }
}
