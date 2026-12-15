<?php

namespace App\Enums;

enum DiscoveryJobStatus: string
{
    use HasOptions;

    case Running = 'running';
    case Paused = 'paused';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    public function color(): string
    {
        return match ($this) {
            self::Running => 'blue',
            self::Paused => 'yellow',
            self::Completed => 'green',
            self::Failed => 'red',
            self::Cancelled => 'gray',
        };
    }
}
