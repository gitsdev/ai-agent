<?php

namespace App\Services\AI\Prompts;

use App\Enums\AiTaskType;

/** PRD §5.2: business model, services, target customers, digital presence, software needs, opportunities. */
class WebsiteSummaryPrompt extends AiPrompt
{
    public function taskType(): AiTaskType
    {
        return AiTaskType::WebsiteSummary;
    }

    public function version(): string
    {
        return 'ws-1';
    }

    public function system(): string
    {
        return "You analyse small and medium business websites for a B2B software company's sales research.\n"
            .self::offer()."\n"
            ."From the pages provided, describe the business and identify realistic software or digital opportunities for that company.\n"
            ."size_estimate: micro (1-9 staff), small (10-49), medium (50-249), large (250+), or unknown. locations_count: number of sites if stated, otherwise 0.\n"
            .self::DATA_RULES;
    }

    public function schema(): array
    {
        return self::obj([
            'summary' => ['type' => 'string'],
            'business_model' => ['type' => 'string'],
            'services' => self::strings(),
            'target_customers' => ['type' => 'string'],
            'digital_presence' => ['type' => 'string'],
            'size_estimate' => ['type' => 'string', 'enum' => ['micro', 'small', 'medium', 'large', 'unknown']],
            'locations_count' => ['type' => 'integer'],
            'software_needs' => self::strings(),
            'opportunities' => ['type' => 'array', 'items' => self::obj(['opportunity' => ['type' => 'string'], 'guild_service' => ['type' => 'string']])],
            'facts' => self::facts(),
            'assumptions' => self::strings(),
        ]);
    }

    protected function user(array $input): string
    {
        return "Business: {$input['name']} ({$input['location']})\n"
            ."Category: {$input['category']}\n"
            ."Detected technology: {$input['tech']}\n\n"
            .self::pages($input['pages'], (int) config('guild.qualification.max_page_chars'));
    }
}
