<?php

/*
| Guild AI Lead Intelligence — application defaults.
| Values here are defaults; most can be overridden at runtime from the
| `settings` table (see App\Support\Settings) without a code change.
*/

return [

    'allow_registration' => env('GUILD_ALLOW_REGISTRATION', false),

    // Shared-hosting processing limits (Bluehost: ~60 s PHP limit, 15-min cron).
    'processing' => [
        'cron_tick_seconds' => (int) env('GUILD_CRON_TICK_SECONDS', 40),
        'manual_tick_seconds' => (int) env('GUILD_MANUAL_TICK_SECONDS', 20),
        'lock_ttl_seconds' => 120,
        'task_lease_seconds' => 90,
        'max_task_attempts' => 3,
    ],

    'crawler' => [
        'user_agent' => env('CRAWLER_USER_AGENT', 'GuildLeadBot/1.0'),
        'connect_timeout' => 5,
        'timeout' => 10,
        'max_redirects' => 3,
        'max_body_bytes' => 2 * 1024 * 1024,
        'max_pages_per_company' => 8,
        'default_crawl_delay_seconds' => 10,
        'robots_cache_hours' => 24,
        'blocked_domains' => ['linkedin.com', 'google.com', 'maps.google.com', 'goo.gl', 'maps.app.goo.gl'],
    ],

    'ai' => [
        'claude' => [
            'api_key' => env('ANTHROPIC_API_KEY'),
            'daily_budget_usd' => (float) env('CLAUDE_DAILY_BUDGET_USD', 0.10),
            'model' => env('CLAUDE_MODEL', 'claude-opus-5-5'),
            'safety_margin' => 0.15,
            'reservation_ttl_minutes' => 5,
            'near_limit_ratio' => 0.80,
        ],
        'gemini' => [
            'api_key' => env('GEMINI_API_KEY'),
            'model' => env('GEMINI_MODEL', ''),
            'monthly_soft_cap_usd' => (float) env('GEMINI_MONTHLY_SOFT_CAP_USD', 10),
        ],
    ],

    // Lead scoring weights (PRD §8.1) — must total 100.
    'scoring' => [
        'weights' => [
            'service_relevance' => 30,
            'software_requirements' => 25,
            'growth_indicators' => 15,
            'digital_maturity' => 15,
            'decision_maker_availability' => 10,
            'data_reliability' => 5,
        ],
    ],

    // Contact priority (PRD §6.1): lower number = higher priority.
    'contact_priority' => [
        'owner' => 1,
        'founder' => 2,
        'executive' => 3,
        'management' => 4,
        'operations' => 5,
        'technology' => 6,
        'digital' => 7,
    ],

    'campaigns' => [
        'default_sequence_days' => [1, 4, 8, 14],
        'global_daily_send_cap' => (int) env('GUILD_DAILY_SEND_CAP', 250),
        'allow_inferred_emails' => false,
    ],

    'brevo' => [
        'api_key' => env('BREVO_API_KEY'),
        'webhook_secret' => env('BREVO_WEBHOOK_SECRET'),
    ],

    'sources' => [
        'companies_house_api_key' => env('COMPANIES_HOUSE_API_KEY'),
        'review_max_age_days' => 180,
    ],
];
