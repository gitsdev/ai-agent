<?php

namespace App\Enums;

enum EnrichmentStatus: string
{
    use HasOptions;

    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function color(): string
    {
        return match ($this) {
            self::Queued => 'gray',
            self::Running => 'blue',
            self::Done => 'green',
            self::Failed => 'red',
            self::Skipped => 'yellow',
        };
    }
}
