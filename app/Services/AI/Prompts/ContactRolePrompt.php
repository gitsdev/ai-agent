<?php

namespace App\Services\AI\Prompts;

use App\Enums\AiTaskType;
use App\Enums\ContactRole;

/** PRD §9.1 contact-role classification for job titles the rules could not map. Titles only, no names. */
class ContactRolePrompt extends AiPrompt
{
    public function taskType(): AiTaskType
    {
        return AiTaskType::ContactRoleClassification;
    }

    public function version(): string
    {
        return 'cr-1';
    }

    public function system(): string
    {
        return "Classify each job title into one decision-making role for B2B outreach.\n"
            ."Roles: owner (owner, proprietor), founder, executive (CEO, president, managing director), management (general manager, business director), "
            ."operations, technology (CTO, IT), digital (e-commerce, digital transformation), other (not a business decision-maker, e.g. chef, waiter, assistant).\n"
            ."Titles may be in any language. Return every title exactly as given.";
    }

    public function schema(): array
    {
        return self::obj([
            'roles' => ['type' => 'array', 'items' => self::obj([
                'title' => ['type' => 'string'],
                'role' => ['type' => 'string', 'enum' => ContactRole::values()],
            ])],
        ]);
    }

    protected function user(array $input): string
    {
        return "Business type: {$input['category']}\nTitles:\n".implode("\n", array_map(fn ($t) => '- '.$t, $input['titles']));
    }
}
