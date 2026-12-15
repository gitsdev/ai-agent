<?php

namespace App\Enums;

enum DiscoveryTaskStatus: string
{
    use HasOptions;

    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case Skipped = 'skipped';
}
