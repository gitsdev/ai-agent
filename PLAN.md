# Guild AI Lead Intelligence — Implementation Plan

Source: `requirement.txt` (PRD v2.0). Target: Laravel on Bluehost Choice Plus (shared hosting), MySQL 8, Gemini + Claude, Brevo.
Date of plan: 2026-12-14.

---

## 0. Key decisions and assumptions

| # | Decision | Rationale |
|---|----------|-----------|
| D1 | **Laravel 12** (PHP 8.2+) with **Livewire 3**, Tailwind 4, Alpine.js, Vite (local build only) | Local XAMPP has PHP 8.2.12. If Bluehost and local both have PHP 8.3+, Laravel 13 is also an option. Decide before scaffolding. |
| D2 | **Local DB must be MySQL 8**, not the XAMPP MariaDB 10.4 | Production is MySQL 8. MariaDB 10.4 has no `SKIP LOCKED` and handles JSON and locking differently. Install MySQL 8 locally (standalone or Laragon) or upgrade XAMPP. |
| D3 | **No long-running processes.** Every unit of work runs inside a time budget of about 40 s, started by cron, by a manual button or by browser-driven pumping | Bluehost limits: about 60 s execution, 15-minute cron, at most 25 processes. |
| D4 | **Direct cron entries per command**, staggered across the 15-minute window, rather than one `schedule:run` | `schedule:run` starts subprocesses via `proc_open`, which may be disabled. Each command takes its own DB lock so runs never overlap. |
| D5 | **Discovery seeds from free, permitted sources first**: OpenStreetMap (Overpass API), UK Companies House API, Wikidata, user URLs and CSV, plus approved directories | Meets the "no paid discovery APIs" rule. Google Places and Gemini search grounding are optional adapters, **disabled by default**. |
| D6 | **Claude is called through the official `anthropic-ai/sdk` PHP package** (Guzzle over cURL). Gemini is called through the Laravel HTTP client (cURL). | The official SDK exists for PHP. Both run over cURL, which meets the "PHP cURL" requirement. |
| D7 | **Claude model is configurable** in `ai_provider_config`. Default is `claude-opus-5-5`. See the budget maths in §6.4. | Under $0.10/day, Opus 5.5 allows about 1 complex call a day, Sonnet 5.5 about 2–3, Haiku 5.5 about 50+. **This choice is yours.** |
| D8 | **"Verified" email status is set only by an explicit permitted process** (a manual check, or a future approved verification service). An MX check gives only "domain accepts mail". | SMTP `RCPT` probing is blocked on shared hosting and is unreliable. Inferred emails can never be shown as verified. |
| D9 | **Inferred emails are excluded from campaigns by default** (a per-country rule can allow them) | Deliverability and compliance. |
| D10 | **Use Brevo transactional API** for per-contact sequence sends, Brevo webhooks for events, and Brevo inbound parsing for replies (IMAP polling as a fallback) | Gives control per contact and per step, so follow-ups can stop when a contact replies. |

---

## 1. System architecture

```
Browser (Blade + Livewire + Alpine)
   │  HTTPS, session auth, CSRF
   ▼
Laravel (Apache, public/ only exposed)
   ├─ Http: Controllers, Livewire components, FormRequests, Policies
   ├─ Domain services
   │    ├─ Discovery: SourceAdapters (OSM, CompaniesHouse, Wikidata, Directory, UserUrl, Csv)
   │    ├─ Crawler: SafeHttpClient (SSRF guard), RobotsService, DomainThrottle, HtmlExtractor
   │    ├─ Enrichment: WebsiteAnalyzer, ContactExtractor, EmailClassifier, Deduplicator
   │    ├─ AI: AIProviderRouter, GeminiService, ClaudeService, AIBudgetService, AIUsageLogger, PromptRegistry
   │    ├─ Scoring: LeadScoringService (configurable weights), ContactRelevanceService
   │    ├─ Campaigns: SequenceBuilder, EmailGenerator, CampaignScheduler, BrevoService, SuppressionService, ComplianceService
   │    └─ Provenance: ProvenanceRecorder
   ├─ Jobs (database queue) — small, idempotent, retryable
   └─ Console commands (bounded "tick" commands run by cron)
   ▼
MySQL 8 (InnoDB, utf8mb4)  ◄── Brevo webhooks (events, inbound replies)
```

**The "tick" pattern.** Every background command:
1. takes a named lock (Laravel `Cache::lock` on the database cache store), and exits if it is held;
2. loops `while (now < deadline && work available)` with a deadline of about 40 s;
3. claims work atomically (`UPDATE … SET status='running', locked_until=… WHERE status='queued' … LIMIT n`);
4. commits progress after each item, so a killed process loses at most one item;
5. leaves the remaining work queued.

The **failed job recovery** tick resets items whose `locked_until` has passed back to queued, with attempt counters and exponential backoff.

**Manual and browser-driven processing.** The "Run next batch" button calls the same tick service with a deadline of about 20 s. An optional "keep processing while this page is open" switch on the job screen has Livewire request the next batch when the previous one finishes. Requests are rate-limited, and only one runs per job, enforced by a lock. This makes discovery practical between the 15-minute cron runs.

---

## 2. Project structure (key additions to the standard Laravel layout)

```
app/
  Console/Commands/      DiscoveryTick, EnrichmentTick, AiQueueTick, CampaignSendTick,
                         FollowUpEligibilityTick, RecoveryTick, BudgetRollover, Maintenance
  Http/Controllers/      Webhooks/BrevoEventController, Webhooks/BrevoInboundController,
                         UnsubscribeController, ExportController
  Livewire/              Dashboard, LeadLists/*, Companies/*, Contacts/*, Discovery/*,
                         Campaigns/*, Sources/*, AiUsage/*, Settings/*
  Models/                (one per table)
  Policies/  Http/Requests/
  Services/
    AI/        AIProviderRouter.php, GeminiService.php, ClaudeService.php,
               AIBudgetService.php, AIUsageLogger.php, PromptRegistry.php, TaskType.php (enum)
    Crawler/   SafeHttpClient.php, UrlGuard.php, RobotsService.php, DomainThrottle.php, HtmlExtractor.php
    Discovery/ Adapters/{OverpassAdapter, CompaniesHouseAdapter, WikidataAdapter,
               DirectoryAdapter, UserUrlAdapter, CsvImportAdapter}.php, DiscoveryOrchestrator.php
    Enrichment/ WebsiteAnalyzer.php, ContactExtractor.php, EmailClassifier.php, Deduplicator.php
    Scoring/   LeadScoringService.php, ContactRelevanceService.php
    Campaigns/ BrevoService.php, EmailGenerator.php, CampaignScheduler.php,
               SuppressionService.php, ComplianceService.php, ReplyClassifier.php
    Provenance/ProvenanceRecorder.php
  Jobs/        EnrichCompanyJob, AnalyzeWebsiteJob, ExtractContactsJob, ScoreLeadJob,
               GenerateCampaignEmailsJob, ClassifyReplyJob
config/guild.php  (time budgets, crawl limits, batch sizes — overridable by `settings` table)
```

Composer packages: `livewire/livewire`, `anthropic-ai/sdk` + `guzzlehttp/guzzle`, `league/csv`, `giggsey/libphonenumber-for-php` (E.164 phones), `jeremykendall/php-domain-parser` (registrable domain, used for dedupe), `spatie/robots-txt`, `spatie/laravel-permission` (roles). Optional: `webklex/php-imap` (reply fallback; pure PHP, no `ext-imap`).

Roles: **Admin** (settings, sources, AI budget, users), **Manager** (approves campaigns), **Researcher** (lists, discovery, review).

---

## 3. Database design

MySQL 8, InnoDB, `utf8mb4_unicode_ci`. Everything in the PRD's table list, **plus** the tables marked ★, which the design needs.

### Core
- `users`, `roles/permissions` (spatie), `activity_logs` (actor, action, subject_type/id, before/after JSON, ip)
- ★ `settings` (key, JSON value): global tunables, editable in the UI
- ★ `industries`, ★ `business_categories` (configurable taxonomy, mapped to OSM tags and SIC codes)
- ★ `countries` (ISO code, timezone, active flag) and ★ `country_compliance_rules` (cold B2B allowed?, opt-in required?, may use inferred emails?, required footer elements, legal-basis notes)

### Lead lists
- `lead_lists` (name, owner, status: draft/active/paused/completed, discovery_limit, counters)
- `lead_list_criteria` (country, region/city, industry_id, category_id, keywords, target_roles JSON, website_requirement, email_requirement, status_requirement)
- `lead_list_companies` (lead_list_id, company_id, status: included/excluded/finalized, added_by, unique pair) — many-to-many, so each company has one central record
- ★ `saved_filters` (user, scope: companies/contacts, filter JSON)

### Companies and contacts
- `companies`: name, normalized_name, registered_name, **primary_domain (unique, nullable)**, website, country, region, city, address, phone_e164, general_email, description, services JSON, locations_count, size_estimate, social_links JSON, tech_indicators JSON, business_status, opportunity_score, review_status, last_enriched_at
  - indexes: (country, city), category_id, normalized_name, opportunity_score
  - unique: `primary_domain`; secondary dedupe key `dedupe_hash` = hash(normalized_name + country + city + phone)
- `company_locations`
- `contacts`: company_id, full_name, normalized_name, job_title, contact_role (enum, mapped to the priority 1–7 table), priority, linkedin_url (manual only), phone, confidence, relevance_score, status, is_primary
  - unique (company_id, normalized_name); index (contact_role), (company_id, priority)
- `contact_emails`: contact_id or company_id (general inbox), email (unique), classification enum `published|inferred|verified|unknown`, mx_valid, pattern_used, source, verified_at, verified_by_method
  - **Rule enforced in the model layer:** classification can only change to `verified` through `EmailVerificationService::markVerified($method)`, which writes an audit log.
- `data_provenance`: entity_type, entity_id, field, value_snapshot, source_url, data_source_id, extraction_method (`structured_data|html_rule|ai_gemini|ai_claude|manual|csv|api`), confidence, is_ai_inference (bool, keeps AI assumptions separate from facts), retrieved_at, last_verified_at

### Discovery and sources
- `data_sources` (Source Registry): name, domain, type, country, adapter, terms_url, permission_status (`pending|approved|rejected`), robots_status, crawl_delay_seconds, max_pages_per_day, last_reviewed_at, enabled
  - **Workers only use rows where `permission_status='approved' AND enabled=1`.**
- `discovery_jobs` (lead_list_id, status, totals, error, paused flag)
- `discovery_tasks` (job_id, source_id, type: `seed_query|fetch_listing|fetch_company_site|extract_contacts`, url/payload, status, attempts, locked_until, next_attempt_at, error)
- `discovery_results` (task_id, raw extracted JSON, company_id matched/created, dedupe outcome)
- ★ `crawl_domains` (domain, robots_txt cache, robots_fetched_at, next_allowed_at, pages_today) — per-domain throttling

### AI
- `ai_provider_config`: provider, model, input/output price per MTok, enabled, task routing JSON (task type → preferred provider, complexity threshold, max_tokens, effort), safety margin
- ★ `ai_daily_budgets`: (provider, budget_date UTC) unique; limit_usd, reserved_usd, spent_usd — **the row that gets locked**
- `ai_budget_reservations`: id, provider, budget_date, task_type, estimated_usd, actual_usd, status `reserved|committed|released|expired`, expires_at
- `ai_usage_logs`: provider, model, task_type, entity ref, input_tokens, output_tokens, cost_usd, latency, status, error, reservation_id
- `lead_scores`: company_id, total, per-criterion breakdown JSON, weights_version, suitability, requirements, challenges, recommended_service, reasoning, outreach_angle, source_urls JSON, assumptions JSON, provider, scored_at

### Campaigns
- `campaigns` (name, lead_list_id, objective, service_promoted, status: draft/pending_approval/approved/running/paused/completed, approved_by/at, sender identity, daily_send_cap, send window)
- `campaign_emails`: sequence steps (step_no, delay_days, subject/body templates, role-variant flag)
- `campaign_contacts`: campaign_id, contact_id, contact_email_id, state (`pending|active|replied|interested|not_interested|bounced|unsubscribed|completed|ineligible|converted`), current_step, next_send_at
- ★ `campaign_messages`: per contact and per step; generated subject/body, review status, brevo_message_id, sent_at. **Unique (campaign_contact_id, step_no)** prevents duplicate sends.
- `email_events` (message ref, type: delivered/hard_bounce/soft_bounce/opened/clicked/unsubscribed/spam/reply, payload, occurred_at; unique on the provider event id so webhooks are idempotent)
- `suppression_list` (email or domain, reason, source, created_at) — checked before every send
- ★ `data_subject_requests` (correction or deletion requests and their outcome)

---

## 4. Module designs

### 4.1 Lead lists (Module 1)
- Livewire wizard: country → region/city → industry and category → keywords → target roles (defaults to Owner, then priority order) → website and email requirements → limit.
- Actions: save, edit, duplicate (copies criteria, not companies), pause and restart (cascades to discovery job status).

### 4.2 Discovery (Module 2)
**Flow:** list activated → `DiscoveryOrchestrator` creates a `discovery_job` → one `seed_query` task per approved, applicable source → ticks run tasks → results go through dedupe into `companies` and `lead_list_companies` → each company with a website gets `fetch_company_site` tasks.

**Source adapters (shared interface `supports(criteria)`, `seed(criteria)`, `process(task)`):**
| Adapter | Use | Notes |
|---|---|---|
| OverpassAdapter (OpenStreetMap) | Restaurants, shops, offices by area | Free; ODbL licence, so attribution is shown in the UI; respect the usage policy (small queries, cache, ≤ 1 request per few seconds). Splits large countries into city or area queries. Often returns website, phone, email and address. |
| CompaniesHouseAdapter (UK) | Companies by SIC code and location, **officers = directors** | Free API key; rate limit 600 requests per 5 minutes. A strong source of decision-makers for the UK. |
| WikidataAdapter | Larger or notable companies | SPARQL; gives founders and CEOs where recorded. |
| DirectoryAdapter | Approved directories, associations, exhibitor lists | Each one is configured in the Source Registry with CSS/XPath list selectors; Gemini fallback extraction for unstructured pages. |
| UserUrlAdapter | URLs pasted by users | Approval is implied by the user, but the SSRF guard and robots.txt still apply. |
| CsvImportAdapter | User CSV | Column mapping UI; provenance = `csv`. |
| (optional, off) GooglePlacesAdapter, GeminiGroundedSearch | | Official APIs only, with costs tracked. |

- **Dedupe (`Deduplicator`):** 1) registrable domain match; 2) phone in E.164; 3) normalized name (lower case, legal suffixes such as Ltd, LLC, Pte, GmbH and FZE removed, accents folded) + city; 4) fuzzy name match (similarity of 0.9 or more) in the same city goes to **review** instead of being merged automatically.
- Progress counters update on `discovery_jobs` and are shown through `wire:poll`.
- The UI states clearly that coverage depends on the sources and is not a complete list.

### 4.3 Crawler safety (`SafeHttpClient`)
- Only `http` and `https` (`CURLOPT_PROTOCOLS`); ports 80 and 443 only.
- Resolve DNS, **reject private, reserved, loopback, link-local and metadata IP ranges** (IPv4 and IPv6, including 169.254.169.254, 100.64/10 and ::ffff mapped addresses), then **pin the resolved IP** with `CURLOPT_RESOLVE` to defeat DNS rebinding.
- Redirects are followed **manually**, at most 3, and each hop is checked again.
- Connect timeout 5 s, total 10 s, body capped at about 2 MB, content-type allow-list (text/html, application/json, text/csv).
- robots.txt fetched and cached for 24 h; no crawling if it disallows; crawl-delay respected; `crawl_domains.next_allowed_at` throttles each domain; daily page caps per domain.
- An identifying User-Agent with a contact URL for Guild. No login walls, no CAPTCHA solving, no paywall bypass, no decoding of obfuscated emails.
- LinkedIn and Google Maps domains are **hard-blocked** in the crawler; LinkedIn URLs are stored only when entered by hand.

### 4.4 Enrichment and website analysis (Module 3)
- Fetch, within the same domain: home, about, team/leadership, services, products, contact, careers, news. Pages are found from nav links using keyword matching across languages, at most about 8 pages per company.
- **Deterministic extraction first** (cheap, high confidence): JSON-LD/schema.org (`Organization`, `LocalBusiness`, `Person`, `founder`), `mailto:`/`tel:` links, social links, and a technology fingerprint (CMS, ecommerce platform, booking or ordering widgets, analytics, from script and meta signatures).
- **Then Gemini** (TaskType `website_summary`, `business_categorization`, `data_extraction`) on cleaned page text, cut to a token budget, with a **JSON schema output** and a required `source_url` for every fact. Inferences go in a separate `assumptions[]` field.
- Each field is written through `ProvenanceRecorder` with its confidence.

### 4.5 Decision-makers and email (Module 4)
- Sources: team and about pages (Gemini extraction of name and title), JSON-LD `Person`/`founder`, Companies House officers, Wikidata, CSV, and manual entry.
- `contact_role` mapping: title text → role enum → priority 1–7 (owner = 1). Rules first, Gemini `contact_role_classification` for unclear titles, and **Claude only** for `ambiguous_decision_maker` cases (for example, several conflicting owners) when the budget allows.
- If no owner is found, the search continues through the lower priorities; the company is flagged `owner_not_identified`.
- **EmailClassifier:**
  - `published`: found verbatim on a source page; provenance stored.
  - `inferred`: pattern learned from published personal emails on the same domain (`first.last`, `f.last`, `first`), the domain has MX records. Never shown as verified; it gets a distinct badge in the UI.
  - `verified`: set only by an explicit permitted process (D8).
  - `unknown`: nothing reliable.
- `ContactRelevanceService`: role priority × relevance of the service being promoted (configurable matrix, for example restaurant software → owner, ops and tech rank high) × confidence.

### 4.6 Lead database and filtering (Module 5)
- Livewire tables with filters for business, contact and campaign state (PRD §7.1–7.3), sorting, pagination, and server-side query builders with indexed columns.
- Bulk select (current page or all matches, applied as a query, not by loading IDs), add to or move between lists, exclude, merge duplicates, export to CSV (streamed with `league/csv`, chunked), save and load filters.
- Review queue: companies or contacts with low confidence or a fuzzy duplicate wait for a person to approve, edit or reject them.

### 4.7 AI qualification and scoring (Module 6)
- `LeadScoringService`: the AI returns sub-scores from 0 to 100 for each criterion. The **weights are applied in PHP** from `settings` (default 30/25/15/15/10/5), so changing the weights rescores without calling the AI again. "Decision-maker availability" and "data reliability" are computed deterministically from the DB, not by AI.
- The output is stored in `lead_scores`, with facts, cited source URLs and assumptions kept separate. The UI shows assumptions in a different style.
- Default provider is Gemini; `complex_qualification` goes to Claude for leads above a score threshold (for example 75 or more) when the budget allows.

### 4.8 Campaigns (Module 8)
- Wizard: list → select contacts (eligible ones only: suppression, country rules and email class are checked) → objective and service → sequence (default days 1/4/8/14, editable) → **AI generation** per contact and per step (role-based focus table from PRD §10.4; the prompt may only use stored facts, and generated text is checked so that no fact appears that is absent from the input) → review and edit → test send → **approval (Manager role)** → schedule.
- High-priority contacts: an optional "Improve with Claude" pass, within the budget.
- `CampaignSendTick`: picks `campaign_messages` that are due, inside the send window (recipient timezone) and under the daily cap; **claims atomically** (`UPDATE … SET status='sending' WHERE id=? AND status='scheduled'`); checks **suppression and eligibility again** just before sending; sends through the Brevo API with an idempotency tag; stores the `brevo_message_id`.
- Every email gets a one-click **unsubscribe link** (signed URL) + `List-Unsubscribe` header + the sender's physical address.
- **Webhooks** (`/webhooks/brevo/events`, secret token + IP allow-list): delivered, bounces (a hard bounce suppresses the address), spam complaints (suppress), unsubscribes (suppress), opens and clicks (labelled "approximate").
- **Replies:** Reply-To on an inbound subdomain → Brevo inbound parsing webhook → match by token → `campaign_contacts.state='replied'` (**follow-ups stop immediately**) → Gemini `ReplyClassifier` (interested, not interested, out of office, unsubscribe request, other). An unsubscribe request triggers suppression.
- `FollowUpEligibilityTick`: stops sequences for contacts that replied, bounced, unsubscribed or became ineligible; advances `next_send_at`.

### 4.9 Compliance (Module 9)
- Source Registry approval workflow with a review date; sources not reviewed for more than N days are disabled automatically.
- `ComplianceService::canEmail(contact, country)` checks: suppression list, country rule (for example, the UK allows B2B to corporate addresses with an opt-out; some EU countries such as Germany require prior consent, so the default there is **blocked**), email classification rules, and an existing opt-out. **The defaults for country rules need review by Guild's legal adviser.**
- Data subject requests: a correction or erasure screen; erasure deletes the personal data, keeps a hashed suppression entry, and is logged.

### 4.10 Dashboard and reporting (Module 10)
- KPI tiles (PRD §12), job health (pending and failed tasks), AI spend card, campaign funnel; filters for country, industry, list and campaign.
- Counters are aggregated into a small `daily_stats` table by the maintenance tick, so the dashboard queries stay cheap on shared hosting.

---

## 5. Cron schedule (cPanel)

Each line runs `/usr/local/bin/php /home/<acct>/guild/artisan <cmd>`, and each command stops after about 40 s.

| Minute offsets | Command | Notes |
|---|---|---|
| 0,15,30,45 | `guild:discovery-tick` | Seed, listing and site fetch tasks |
| 2,17,32,47 | `guild:enrichment-tick` | Website analysis and contact extraction |
| 4,19,34,49 | `guild:ai-tick` | Runs due AI tasks (website analysis, scoring, detailed qualification, role classification); stops starting new calls when less than one provider timeout (about 33 s) is left |
| 6,21,36,51 | `guild:campaign-send-tick` | Due messages, inside caps |
| 8,23,38,53 | `guild:followup-tick` | Eligibility and stopping |
| 12,27,42,57 | `guild:import-tick` | Continues CSV imports (also processed live while the import page is open) |
| 10,25,40,55 | `guild:recovery-tick` | Expired locks, expired AI reservations, failed tasks with backoff |
| 00:05 UTC daily | `guild:budget-rollover` | Opens the new UTC budget day, expires stale reservations, requeues tasks awaiting the Claude budget |
| 00:20 UTC daily | `guild:maintenance` | Prune logs, `daily_stats`, disable sources overdue for review, cache cleanup |

Staggering keeps at most about 1–2 PHP processes running at a time, well below the limit of 25.

---

## 6. AI provider strategy

### 6.1 Task types → default routing (editable in `ai_provider_config`)
| TaskType | Default | Escalate to Claude when |
|---|---|---|
| business_categorization, website_summary, data_extraction, contact_role_classification, basic_research, lead_scoring, initial_qualification, email_personalization, reply_classification | Gemini | never by default |
| ambiguous_decision_maker | Gemini | the conflict flag is set and the lead score is 60 or more |
| complex_qualification, opportunity_analysis | Gemini | lead score is 75 or more, or a user asks for it |
| email_improvement (high-priority) | Gemini | the campaign is marked high priority |
| output_review | — | a user asks for it explicitly |

### 6.2 `AIProviderRouter::run(TaskRequest)`
1. Resolve the task config (preferred provider, complexity rule, `max_tokens`, effort).
2. If Claude is preferred: `AIBudgetService::reserve(estimate)`.
   - Reserved → call Claude → `commit(actual)`.
   - Insufficient → if the task can fall back to Gemini, use Gemini (log `fallback_reason=budget`); otherwise mark the task `awaiting_budget` (retried after the UTC rollover) or `needs_review`.
3. Gemini path: rate-limited (requests per minute from config), with retries and backoff.
4. `AIUsageLogger` records tokens, cost and latency for every call, including failures.
5. Validate the JSON output against the task schema; on failure, retry once, then mark for review.

### 6.3 Claude budget controller (concurrency-safe)
```
reserve(provider, estimate):
  DB::transaction:
    row = SELECT * FROM ai_daily_budgets WHERE provider='claude' AND budget_date=UTC_DATE() FOR UPDATE
          (create the row first with INSERT IGNORE if it is missing)
    available = row.limit_usd - row.spent_usd - row.reserved_usd
    if estimate > available: return REJECTED
    row.reserved_usd += estimate
    INSERT ai_budget_reservations(status='reserved', estimated_usd=estimate, expires_at=now+5min)
  return reservation

commit(reservation, usage):            # after the API returns
  DB::transaction: lock the budget row FOR UPDATE, then lock the reservation FOR UPDATE
    actual = usage.input_tokens*in_price + usage.output_tokens*out_price
    row.reserved_usd -= reservation.estimated_usd
    row.spent_usd    += actual
    reservation.status='committed', actual_usd=actual

release(reservation)   # the request definitely did not reach Anthropic (connection refused, 4xx before processing)
expire (recovery tick): reservations still 'reserved' after expires_at → treat as SPENT at the estimate
                        (the call may have reached Anthropic) → status 'expired'; this errs toward safety.
```
- **Estimate (upper bound):** `input_tokens × in_price + max_tokens × out_price`, × (1 + safety margin, default 15%).
  - `input_tokens` comes from the free `count_tokens` endpoint (Claude-specific tokenizer); fallback heuristic: chars ÷ 3 × 1.2.
  - `max_tokens` is a hard ceiling that includes thinking tokens, so actual cost ≤ estimate before the margin. Keep `max_tokens` small for each task.
- Requests stay well under 60 s (no streaming needed for small `max_tokens`); SDK timeout about 45 s, `max_retries=0` (the router handles retries, so no retry is ever billed twice outside a reservation).
- Prices are stored per model in `ai_provider_config` and edited in the admin UI; a warning appears if they have not been reviewed in 90 days.
- **Audit:** every reserve, commit, release, expire and reject is written to `activity_logs`. Changing the daily limit requires Admin and is logged.

### 6.4 Budget maths at $0.10/day (cached Anthropic prices, Nov 2026; check before go-live)
| Model | $/MTok in / out | Typical complex call (6k in, max 2k out) reserved incl. 15% | Calls/day |
|---|---|---|---|
| `claude-opus-5-5` | 4 / 20 | ≈ $0.074 | **≈ 1** |
| `claude-sonnet-5-5` | 2 / 10 | ≈ $0.037 | ≈ 2 |
| `claude-haiku-5-5` | 0.10 / 0.50 | ≈ $0.0018 | ≈ 50 |

Model-specific API notes for `ClaudeService`:
- Opus 5.5: thinking cannot be disabled; use `output_config.effort = "low"` for routine use.
- Assistant prefill is not supported; use structured output (`output_config.format`) for JSON.
- Check `stop_reason` (including `refusal`) before reading content.
- Keep the system prompts stable, so prompt caching can help on repeated calls.

### 6.5 Gemini
- REST via the Laravel HTTP client; model ID, prices and rate limits live in `ai_provider_config` (use the current Flash-tier model for volume work).
- Use JSON-schema response mode.
- The cost is estimated from `usageMetadata` token counts and shown on the dashboard. A **soft** monthly Gemini cap with alerts is advised as well.

### 6.6 AI usage dashboard
Request counts and tokens by provider; Gemini estimated cost; Claude today: limit, spent, reserved and remaining, status (available / near limit at 80% or more / exhausted); provider split chart; recent rejections and fallbacks; 30-day trend.

---

## 7. Security checklist
Laravel auth with bcrypt/argon passwords; policies on every model; CSRF (webhooks exempt but authenticated with a secret token); FormRequest validation; Eloquent and Query Builder only; rate limiting on login, manual batches, exports and webhooks; `SESSION_SECURE_COOKIE`, HttpOnly, SameSite=Lax; secrets only in `.env` (outside the web root); API keys never sent to the browser; SSRF guard (§4.3); duplicate-send prevention (unique keys + atomic claims); suppression checked at send time; audit logs; `APP_DEBUG=false` in production.

---

## 8. Phased delivery plan

Each phase ends with a deployable build and the acceptance checks listed.

### Phase 0 — Environment and scaffolding  ✅ done 2026-12-14
> Done: Laravel 12.77 + Breeze (Livewire/Volt) + spatie/laravel-permission; roles admin/manager/researcher with a permission matrix; `settings` table + `App\Support\Settings` (DB overrides `config/guild.php`); `activity_logs` + `ActivityLogger`; deactivatable users; public registration off; `guild:env-check` command; tests run on MySQL (`guild_leads_test`), 32 passing.
> Deviations: the local DB is still MariaDB 10.4 (MySQL 8 is needed before Phase 4's budget concurrency tests). `laravel/pint` was removed because current releases need PHP 8.3 and older ones have a security advisory; add it back when local PHP is 8.3 or newer. Composer is at `C:\xampp\php\composer.phar`; zip and intl are enabled in XAMPP php.ini (backup: php.ini.bak-claude).
- Install Composer and MySQL 8 locally (D2); confirm the Bluehost PHP version, its extensions, and whether `proc_open`/`exec` are allowed; SSH access.
- `composer create-project laravel/laravel`, install Livewire, Tailwind and Alpine; set up the repo (git), `.env.example`, Pint, PHPUnit/Pest.
- Base layout, auth (Breeze with Livewire), roles, activity log, settings table.
- **Check:** the app runs locally against MySQL 8; a test deploy of the skeleton to Bluehost works with only `public/` exposed.

### Phase 1 — Core platform  ✅ done 2026-12-15 (branch phase-1-core-platform)
> Done: tables for countries and compliance rules, industries and categories, the Source Registry, companies, locations, contacts, contact_emails, data_provenance, lead lists with criteria and memberships, and csv_imports. Services: Normalizer (Public Suffix List domains, E.164 phones, name normalization), CompanyResolver (dedupe by domain, then phone, then name and city; fills blanks but never overwrites), ContactResolver, EmailService and EmailVerificationService (a model guard means only that service can set "verified"), ProvenanceRecorder, LeadListService (status transitions, duplicate, move and copy), CsvImportService (chunks with a lease lock, resumable, `guild:import-tick` for cron). Screens: lead lists, companies, contacts, CSV import, Source Registry, dashboard counts. 64 tests passing.
> Decisions: companies and contacts are deleted permanently (no soft delete), so a deleted record never holds a unique domain and erasure requests remove the data. Discovery sources are seeded as *pending*, and an admin must approve them. Country email rules are seeded as conservative defaults marked "needs legal review".
- Migrations for all core tables (§3), seeders for countries, industries and categories, and initial country compliance rules.
- Lead list CRUD, criteria wizard, duplicate, pause and restart.
- Source Registry CRUD with an approval workflow.
- CSV import (mapping, validation, dedupe, provenance).
- Company and contact CRUD, central records, list membership.
- Dashboard shell.
- **Check:** create several lists; import a CSV; a company shared by two lists has one record; duplicates in the CSV are merged.

### Phase 2 — Automated discovery  ✅ done 2026-12-14 (branch phase-2-discovery)
> Done: crawler layer (`UrlGuard` SSRF checks with DNS pinning, `SafeHttpClient` with re-validated manual redirects and a body cap, RFC 9309 `RobotsService` cached 24 h, atomic per-domain `DomainThrottle` with a daily cap). Discovery engine: jobs and tasks with atomic leases, `DiscoveryRunner` (time-boxed ticks, exponential backoff, throttle requeue without spending an attempt, discovery limit, lease recovery). `DiscoveryOrchestrator` uses only approved and enabled sources and follows the list status (pause, restart, complete). Adapters: Overpass (country split into admin areas, ODbL attribution), Companies House (search, officers, PSC owners; needs `COMPANIES_HOUSE_API_KEY`), Wikidata, Directory (configured XPath or JSON-LD, stays on the source domain) and user-provided URLs. Fuzzy duplicate review with merge and dismiss on the company page. UI: discovery panel on the lead list (start, run a batch, keep processing while open, pause/resume/cancel, progress, results), source URLs on the list form, adapter and JSON config in the Source Registry, dashboard tiles. Commands `guild:discovery-tick` and `guild:recovery-tick`. 122 tests passing. Not yet checked against the live Overpass and Companies House APIs (tests use scripted HTTP responses).
- `SafeHttpClient`, `UrlGuard`, `RobotsService`, `DomainThrottle` **with unit tests for the SSRF cases**.
- Discovery job and task engine, tick commands, locks, recovery, manual "Run next batch" and browser pumping.
- Overpass, Companies House, Wikidata, Directory and UserUrl adapters.
- Deduplicator, provenance, progress UI, pause and resume.
- **Check:** "Restaurants in London" finds businesses from OSM and Companies House over several ticks, none longer than 45 s; private-IP and redirect-to-private URLs are blocked; robots disallow is respected.

### Phase 3 — Contact intelligence  ✅ done 2026-12-15 (branch phase-3-contact-intelligence)
> Done: website analysis as a resumable queue (`website_enrichments`; one page per step, so crawl delays and the 40 s tick are respected; `guild:enrichment-tick`, lease recovery in `guild:recovery-tick`). `PageFinder` picks up to 7 subpages (team, about, contact/imprint, services, products, careers, news; keywords in several languages). Deterministic extraction: JSON-LD, mailto, Cloudflare-protected and lightly obfuscated emails, tel, social profiles, technology fingerprint (CMS, ecommerce, booking/ordering widgets, analytics, HTTPS, mobile layout, copyright year). `RulePersonExtractor` (behind the `PersonExtractor` interface, so Phase 4 can add AI) reads JSON-LD people, team cards and sentence patterns, keeping only decision-maker titles; title → role mapping covers German, French, Spanish, Italian, Dutch and Portuguese. `EmailPatternService` learns the personal pattern from published addresses; `MxChecker` gates inference; inferred emails stay "inferred" and do not mark a contact "email found". `ContactRanker`: relevance matrix per promoted service, primary contact (owner first), `owner_identified` flag. Discovered and CSV-imported companies with a website are queued automatically; a "Website analysis" card on the company page and an "Analyse websites" bulk action on lead lists. Stored websites drop "www.", so the homepage falls back to the www host once when the bare domain does not answer. 140 tests passing.
- Page discovery and deterministic extraction (JSON-LD, mailto, tel, social, tech fingerprint).
- Contact extraction (rules first; the AI hook is stubbed until Phase 4), role mapping and priority, multiple contacts per company.
- EmailClassifier (published, inferred with MX, unknown) with verification locked down; contact relevance scoring.
- **Check:** the owner gets priority 1; inferred emails are never shown or exported as verified (tested).

### Phase 4 — AI enrichment and budget  ✅ done 2026-12-15 (branch phase-4-ai-enrichment)
> Done: `AIProviderRouter` (per-task routing in `ai_task_settings`: preferred provider, escalate at lead score, Claude allowed, Gemini fallback, max tokens, effort), `ClaudeClient` (official `anthropic-ai/sdk`, structured JSON output, SDK retries off, free token counting for the estimate) and `GeminiClient` (REST with `responseJsonSchema`, RPM limiter). `AIBudgetService`: the day's row is locked FOR UPDATE, reservations at input × price + max_tokens × price + 15 %, committed at actual cost, released when the call certainly did not reach Anthropic, expired (counted at the estimate) by recovery; amounts in micro-dollars. A Claude refusal or invalid output falls back to Gemini (no server-side Claude fallback models, so every Claude call stays within its reservation); bad Gemini output is retried once and then sent for review. Versioned prompts (ws-1, ls-1, cq-1, cr-1) with JSON schemas; page text is passed as untrusted data. `AiWorkflow`: website analysis → lead scoring → detailed qualification (Claude, from score 75) and AI contact-role classification, as a leased task queue (`guild:ai-tick`, `guild:budget-rollover`, recovery). `LeadScoringService`: AI sub-scores for four criteria, decision-maker availability and data reliability computed from the database, weights applied in PHP (changing them re-scores without AI calls); facts must cite a page that was sent, otherwise they become assumptions. Screens: AI usage dashboard (§9.7), AI settings (providers and prices, routing, daily limit (audited), weights, promoted service, auto-qualification), "AI qualification" card on the company page, score column and "Qualify with AI" bulk action on lead lists, dashboard tiles. 171 tests passing; the 20-process budget race test ran on the local MariaDB 10.4 (InnoDB row locks), still to be repeated on MySQL 8 before go-live. Not yet run against the live Gemini and Claude APIs (tests use scripted responses).

- GeminiService, ClaudeService (official SDK), AIProviderRouter, AIBudgetService, AIUsageLogger, PromptRegistry with versioned prompts and JSON schemas.
- Website analysis, opportunity identification, lead scoring with configurable weights, Claude escalation rules.
- **Budget concurrency test:** 20 parallel reservations against $0.10 never exceed it (run against MySQL 8 with real parallel processes), plus tests for expiry, reconciliation and fallback.
- AI usage dashboard.
- **Check:** PRD §9.5 example reproduced (at $0.065 used, a $0.045 estimate is rejected and goes to Gemini).

### Phase 5 — Lead management
- Advanced filters, sorting, saved filters, bulk actions, move and exclude, merge duplicates, streamed CSV export, review queue.
- **Check:** filter a list of 10k companies in under 1 s on indexed fields; export of 5k rows runs without hitting a timeout.

### Phase 6 — Email campaigns
- BrevoService, sender and domain setup (SPF, DKIM, DMARC on a sending subdomain), campaign wizard, AI generation with role variants and fact grounding, review, test send, approval, scheduling, send tick, unsubscribe page, webhooks, inbound reply parsing, reply classification, suppression, follow-up stopping.
- **Check:** a reply stops later steps; hard bounce and unsubscribe lead to suppression; the same message is never sent twice when two ticks overlap (tested).

### Phase 7 — Analytics and optimization
- Campaign analytics (opens labelled approximate), conversion tracking (interested → meeting → converted), discovery and source performance, AI usage reports, system health page (cron last-run times, queue depth, failure rates), backups.
- **Check:** every item in PRD §20 is ticked off against a demo dataset.

### Deployment runbook (PRD §19)
Build assets locally (`npm run build`) and run `composer install --no-dev --optimize-autoloader` locally or over SSH. Upload to `~/guild/` (outside `public_html`), then point the document root (or a subdomain) at `~/guild/public`; if the document root cannot be changed, use a symlink from `public_html` to it. Set up `.env` and permissions for `storage/` and `bootstrap/cache`. Run `php artisan migrate --force` over SSH, then `config:cache` and `route:cache`. Add the cron entries (§5), enable AutoSSL, register the Brevo webhooks, and set up cPanel backups and a nightly DB dump.

---

## 9. Testing strategy
- Unit tests: UrlGuard (IP ranges, IPv6, DNS rebinding), Deduplicator normalization, EmailClassifier rules, role mapping, scoring weights, ComplianceService rules.
- Feature tests: list lifecycle, discovery ticks against HTTP fakes, router fallback, campaign state machine, webhook idempotency.
- Concurrency test (MySQL 8 only): parallel budget reservations; parallel send claims.
- AI calls are faked in tests; a small, optional live smoke test runs only when called by hand.

---

## 10. Risks and open questions

| Risk / question | Mitigation / needed from Guild |
|---|---|
| **Claude model choice under $0.10/day** (≈1 Opus call vs ≈50 Haiku calls a day) | Decide the default model; it is configurable at any time. |
| Discovery coverage outside the UK and in OSM-sparse areas | Add approved directories per country; CSV import; optional official Places API if a budget is ever approved. |
| Owner identification on small sites is often impossible | Companies House officers (UK); manual entry; record clearly that the owner was not identified. |
| Country email-marketing law (GDPR/ePrivacy, PECR, CAN-SPAM, UAE, PDPA) | Default rules are conservative; **legal review of `country_compliance_rules` is required before sending**. |
| Bluehost may disable `proc_open` or kill processes earlier than 60 s | Direct cron per command (D4); 40 s deadlines; check in cPanel during Phase 0. |
| Shared-host IP reputation for crawling | Low rates, identifying UA, robots compliance; move workers to a VPS if volume grows (PRD §14.6). |
| Brevo plan limits (daily sends) | Daily cap per campaign and globally, taken from settings. |
| Gemini free-tier limits and changing prices | Config-driven pricing and rate limits; soft monthly cap and alerts. |
| Local MariaDB 10.4 vs production MySQL 8 | Install MySQL 8 locally (D2). |

**Inputs needed to start:** Bluehost PHP version and disabled functions; whether a subdomain like `leads.guilditsolutions…` is available; a Companies House API key; Gemini and Anthropic API keys; a Brevo account and sending domain; Guild's service catalogue (used for scoring relevance and emails); the default Claude model.
