<?php

namespace App\Models;

use App\Enums\AiProvider;
use App\Enums\AiTaskType;
use Illuminate\Database\Eloquent\Model;

class AiTaskSetting extends Model
{
    protected $fillable = ['task_type', 'preferred_provider', 'escalate_at_score', 'allow_claude', 'allow_gemini_fallback', 'max_tokens', 'effort'];

    protected $casts = [
        'task_type' => AiTaskType::class,
        'preferred_provider' => AiProvider::class,
        'allow_claude' => 'boolean',
        'allow_gemini_fallback' => 'boolean',
        'escalate_at_score' => 'integer',
        'max_tokens' => 'integer',
    ];

    public static function for(AiTaskType $type): self
    {
        return static::firstOrCreate(['task_type' => $type->value], self::defaultsFor($type));
    }

    public static function defaultsFor(AiTaskType $type): array
    {
        [$preferred, $escalate, $allowClaude, $fallback, $maxTokens, $effort] = $type->defaults();

        return ['preferred_provider' => $preferred, 'escalate_at_score' => $escalate, 'allow_claude' => $allowClaude,
            'allow_gemini_fallback' => $fallback, 'max_tokens' => $maxTokens, 'effort' => $effort];
    }
}
