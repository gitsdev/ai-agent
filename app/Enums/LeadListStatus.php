<?php

namespace App\Enums;

enum LeadListStatus: string
{
    use HasOptions;

    case Draft = 'draft';
    case Active = 'active';
    case Paused = 'paused';
    case Completed = 'completed';

    public function color(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Active => 'green',
            self::Paused => 'yellow',
            self::Completed => 'blue',
        };
    }
}
