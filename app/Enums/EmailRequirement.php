<?php

namespace App\Enums;

enum EmailRequirement: string
{
    use HasOptions;

    case PreferPublished = 'prefer_published';
    case RequirePublished = 'require_published';
    case Any = 'any';

    public function label(): string
    {
        return match ($this) {
            self::PreferPublished => 'Prefer publicly listed business emails',
            self::RequirePublished => 'Only with a publicly listed email',
            self::Any => 'No email requirement',
        };
    }
}
