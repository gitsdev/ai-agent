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
            // Anthropic list prices per million tokens for the default model (check before go-live; editable in AI settings).
            'input_price_per_mtok' => 4.00,
            'output_price_per_mtok' => 20.00,
            'timeout_seconds' => 30,
            'safety_margin' => 0.15,
            'reservation_ttl_minutes' => 5,
            'near_limit_ratio' => 0.80,
        ],
        'gemini' => [
            'api_key' => env('GEMINI_API_KEY'),
            'model' => env('GEMINI_MODEL', 'gemini-3.8-flash'),
            'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
            // Conservative defaults (published rates vary; verify on ai.google.dev/pricing and edit in AI settings).
            'input_price_per_mtok' => 1.50,
            'output_price_per_mtok' => 7.50,
            'requests_per_minute' => 10,
            'timeout_seconds' => 25,
            'monthly_soft_cap_usd' => (float) env('GEMINI_MONTHLY_SOFT_CAP_USD', 10),
        ],
    ],

    // What Guild IT Solutions offers; used by the qualification prompts (PRD §8.2 "Recommended Guild service").
    'offer' => [
        'company' => 'Guild IT Solutions',
        'services' => [
            'Restaurant & hospitality software (online ordering, table booking, POS integration, loyalty)',
            'Custom software development',
            'E-commerce websites and online stores',
            'Mobile app development',
            'Website design and redevelopment',
            'Business process automation and integrations (ERP/CRM, accounting, inventory)',
            'IT consulting and digital transformation',
        ],
    ],

    // Automatic AI work after discovery/analysis (only when a provider is configured).
    'qualification' => [
        'auto' => true,
        'max_page_chars' => 12000,      // website text sent to the AI per company
    ],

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
    // Website analysis (PRD §5.2, PLAN §4.4).
    'enrichment' => [
        'max_pages' => (int) env('GUILD_ENRICH_MAX_PAGES', 8),
        'refresh_days' => 90,                // re-analyse a site at most this often
        'auto_after_discovery' => true,      // queue analysis for discovered companies with a website
        'infer_emails' => true,              // generate "inferred" emails from a learned pattern (never "verified")
    ],

    // Contact relevance (PRD §6.4): weight of each role for the service being promoted, 0-100.
    // The score = weight × confidence factor. Pick the active service in settings.
    'relevance' => [
        'service' => env('GUILD_RELEVANCE_SERVICE', 'restaurant_software'),
        'matrix' => [
            'restaurant_software' => ['owner' => 100, 'founder' => 95, 'executive' => 90, 'operations' => 85, 'technology' => 80, 'management' => 75, 'digital' => 70, 'other' => 20],
            'ecommerce' => ['owner' => 95, 'founder' => 95, 'digital' => 95, 'executive' => 85, 'technology' => 85, 'management' => 65, 'operations' => 60, 'other' => 20],
            'custom_software' => ['owner' => 95, 'founder' => 95, 'technology' => 95, 'executive' => 90, 'operations' => 75, 'digital' => 75, 'management' => 70, 'other' => 20],
            'general' => ['owner' => 100, 'founder' => 95, 'executive' => 90, 'management' => 75, 'operations' => 70, 'technology' => 70, 'digital' => 65, 'other' => 20],
        ],
    ],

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
