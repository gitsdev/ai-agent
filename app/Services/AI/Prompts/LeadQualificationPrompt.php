<?php

namespace App\Services\AI\Prompts;

use App\Enums\AiTaskType;

/**
 * PRD §8: sub-scores for the AI-judged criteria and the qualification output. The weights and the
 * decision-maker / data-reliability criteria are applied in PHP (LeadScoringService), not by the AI.
 * The same prompt serves routine scoring (Gemini) and detailed qualification (Claude escalation).
 */
class LeadQualificationPrompt extends AiPrompt
{
    public function __construct(private readonly AiTaskType $type = AiTaskType::LeadScoring) {}

    public function taskType(): AiTaskType
    {
        return $this->type;
    }

    public function version(): string
    {
        return $this->type === AiTaskType::ComplexQualification ? 'cq-1' : 'ls-1';
    }

    public function system(): string
    {
        $depth = $this->type === AiTaskType::ComplexQualification
            ? "This is a detailed qualification of a high-potential lead: reason carefully about concrete requirements, challenges and the best-fitting service, and give a specific outreach angle.\n"
            : "Be brief and practical.\n";

        return "You qualify B2B sales leads for ".config('guild.offer.company').".\n".self::offer()."\n"
            ."Score each criterion from 0 to 100:\n"
            ."- service_relevance: how well the business matches the services offered.\n"
            ."- software_requirements: likely need for new or better software (manual processes, booking/ordering gaps, growth pains).\n"
            ."- growth_indicators: evidence of growth (new locations, hiring, expansion, events, recent activity).\n"
            ."- digital_maturity: the size of the digital improvement opportunity (high = weak or outdated digital presence that Guild could improve).\n"
            ."suitability: high, medium, low or unsuitable. recommended_service: one of the services offered.\n"
            .$depth.self::DATA_RULES;
    }

    public function schema(): array
    {
        return self::obj([
            'scores' => self::obj([
                'service_relevance' => ['type' => 'integer'],
                'software_requirements' => ['type' => 'integer'],
                'growth_indicators' => ['type' => 'integer'],
                'digital_maturity' => ['type' => 'integer'],
            ]),
            'suitability' => ['type' => 'string', 'enum' => ['high', 'medium', 'low', 'unsuitable']],
            'requirements' => self::strings(),
            'challenges' => self::strings(),
            'recommended_service' => ['type' => 'string'],
            'reasoning' => ['type' => 'string'],
            'outreach_angle' => ['type' => 'string'],
            'facts' => self::facts(),
            'assumptions' => self::strings(),
        ]);
    }

    protected function user(array $input): string
    {
        $text = "Business: {$input['name']}\nLocation: {$input['location']}\nIndustry / category: {$input['category']}\n"
            ."Website: {$input['website']}\nDescription: {$input['description']}\n"
            ."Detected technology and digital signals: {$input['tech']}\n"
            ."Decision-makers identified (roles only): {$input['roles']}\n";
        if (! empty($input['summary'])) {
            $text .= "Earlier website analysis (AI-generated, treat as assumptions unless repeated in the pages): ".json_encode($input['summary'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";
        }
        $limit = $this->type === AiTaskType::ComplexQualification ? (int) config('guild.qualification.max_page_chars') : 4000;

        return $text."\n".self::pages($input['pages'] ?? [], $limit);
    }
}
