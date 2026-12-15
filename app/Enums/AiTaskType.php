<?php

namespace App\Enums;

/** AI task types (PRD §9.1, §9.2). Routing for each is stored in ai_task_settings. */
enum AiTaskType: string
{
    use HasOptions;

    case WebsiteSummary = 'website_summary';
    case LeadScoring = 'lead_scoring';
    case ComplexQualification = 'complex_qualification';
    case ContactRoleClassification = 'contact_role_classification';

    public function label(): string
    {
        return match ($this) {
            self::WebsiteSummary => 'Website analysis & opportunities',
            self::LeadScoring => 'Lead scoring & initial qualification',
            self::ComplexQualification => 'Detailed qualification (Claude escalation)',
            self::ContactRoleClassification => 'Contact role classification',
        };
    }

    /** Defaults seeded into ai_task_settings: [preferred, escalate_at_score, allow_claude, allow_gemini_fallback, max_tokens, effort]. */
    public function defaults(): array
    {
        return match ($this) {
            self::WebsiteSummary => ['gemini', null, false, true, 1500, 'low'],
            self::LeadScoring => ['gemini', null, false, true, 1500, 'low'],
            self::ComplexQualification => ['gemini', 75, true, true, 2000, 'low'],
            self::ContactRoleClassification => ['gemini', null, false, true, 400, 'low'],
        };
    }
}
