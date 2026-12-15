<?php

namespace App\Enums;

enum AiTaskStatus: string
{
    use HasOptions;

    case Queued = 'queued';
    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case AwaitingBudget = 'awaiting_budget';   // retried after the UTC budget rollover
    case NeedsReview = 'needs_review';         // neither provider could complete it

    public function color(): string
    {
        return match ($this) {
            self::Queued => 'gray', self::Running => 'blue', self::Done => 'green',
            self::Failed => 'red', self::AwaitingBudget => 'amber', self::NeedsReview => 'yellow',
        };
    }
}
