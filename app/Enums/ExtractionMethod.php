<?php

namespace App\Enums;

enum ExtractionMethod: string
{
    use HasOptions;

    case StructuredData = 'structured_data';
    case HtmlRule = 'html_rule';
    case AiGemini = 'ai_gemini';
    case AiClaude = 'ai_claude';
    case Manual = 'manual';
    case Csv = 'csv';
    case Api = 'api';
    case EmailPattern = 'email_pattern';   // inferred from a learned company pattern (never "verified")

    public function isAi(): bool
    {
        return in_array($this, [self::AiGemini, self::AiClaude], true);
    }
}
