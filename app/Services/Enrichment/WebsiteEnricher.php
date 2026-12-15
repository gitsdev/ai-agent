<?php

namespace App\Services\Enrichment;

use App\Enums\ContactRole;
use App\Enums\EmailClassification;
use App\Enums\ExtractionMethod;
use App\Models\Company;
use App\Models\Contact;
use App\Models\DataSource;
use App\Models\WebsiteEnrichment;
use App\Services\Crawler\BlockedUrlException;
use App\Services\Crawler\HtmlExtractor;
use App\Services\Discovery\Fetcher;
use App\Services\Discovery\RobotsDisallowedException;
use App\Services\Leads\ContactRanker;
use App\Services\Leads\ContactResolver;
use App\Services\Leads\EmailService;
use App\Services\Leads\Normalizer;
use App\Services\Leads\ProvenanceContext;
use App\Services\Provenance\ProvenanceRecorder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Analyses a company's own website (PRD §5.2, §6). One step fetches one page, so a run spreads over
 * several ticks and never holds a request open past the host's time limit. Findings accumulate on the
 * run and are written in one transaction at the end: company details, people, published emails, the
 * learned email pattern, inferred emails (only with MX), relevance and the primary contact.
 */
class WebsiteEnricher
{
    private const MAX_PEOPLE = 40;

    private const MAX_EMAILS = 40;

    public function __construct(
        private readonly Fetcher $fetcher,
        private readonly PageAnalyzer $analyzer,
        private readonly PageFinder $finder,
        private readonly Normalizer $normalizer,
        private readonly ContactResolver $contacts,
        private readonly EmailService $emails,
        private readonly EmailPatternService $patterns,
        private readonly MxChecker $mx,
        private readonly ContactRanker $ranker,
        private readonly ProvenanceRecorder $provenance,
    ) {}

    public function source(): DataSource
    {
        return DataSource::system(DataSource::COMPANY_WEBSITES);
    }

    /**
     * Fetch and analyse the next page. Returns true when the run is finished.
     *
     * @throws SkipEnrichmentException when the site cannot be analysed at all
     * @throws \App\Services\Crawler\ThrottledException when the site's crawl delay has not passed (retry later)
     */
    public function step(WebsiteEnrichment $run): bool
    {
        $company = $run->company;
        $source = $this->source();
        if (! $source->isUsable()) {
            throw new SkipEnrichmentException('Website analysis is disabled in the Source Registry.');
        }
        $home = $this->normalizer->website($company->website);
        if ($home && in_array((string) parse_url($home, PHP_URL_PATH), ["", "/"], true)) {
            $home = rtrim($home, "/")."/";   // request the canonical root path
        }
        $domain = $company->primary_domain ?: $this->normalizer->domain($home);
        if (! $home || ! $domain) {
            throw new SkipEnrichmentException('The company has no website.');
        }

        $queued = $run->queued_urls ?? [$home];
        $visited = $run->visited_urls ?? [];
        $findings = $run->findings ?? [];
        $isHome = $visited === [];

        if ($queued) {
            $url = $queued[0];
            $note = null;
            try {
                $res = $this->fetcher->get($url, $source);
                if (! $res->ok()) {
                    $note = "HTTP {$res->status}";
                } elseif ($res->contentType() !== '' && ! str_contains($res->contentType(), 'html')) {
                    $note = 'not HTML';
                } elseif ($this->normalizer->domain($res->url) !== $domain) {
                    $note = 'redirected to '.parse_url($res->url, PHP_URL_HOST);
                }
            } catch (RobotsDisallowedException) {
                $note = 'disallowed by robots.txt';
                // An unreachable host also makes robots.txt "unreachable" (= disallow): try the www host first.
                $state = \App\Models\CrawlDomain::where('domain', strtolower((string) parse_url($url, PHP_URL_HOST)))->value('robots_state');
                if ($isHome && $state === 'unreachable' && $this->tryWww($run, $url)) {
                    return false;
                }
            } catch (BlockedUrlException $e) {
                $note = 'blocked: '.$e->getMessage();
                if ($isHome && str_contains($e->getMessage(), 'does not resolve') && $this->tryWww($run, $url)) {
                    return false;
                }
            } catch (RuntimeException $e) {
                if ($e instanceof \App\Services\Crawler\ThrottledException) {
                    throw $e;
                }
                if ($isHome && str_starts_with($e->getMessage(), 'HTTP request failed') && $this->tryWww($run, $url)) {
                    return false;
                }
                if ($isHome) {
                    throw $e;   // homepage errors are retried with backoff by the runner
                }
                $note = Str::limit($e->getMessage(), 100);
            }

            if ($note && $isHome) {
                throw new SkipEnrichmentException("Homepage could not be analysed ({$note}).");
            }

            array_shift($queued);
            $visited[] = ['url' => $url, 'note' => $note];

            if (! $note) {
                $html = new HtmlExtractor($res->body, $res->url);
                $findings = $this->collect($findings, $this->analyzer->analyze($html, $res->url, $company->country_code), $res->url);
                // Trimmed visible text for the AI website analysis (Phase 4).
                $findings['pages'][$res->url] = mb_substr($html->text(), 0, 4000);
                if ($isHome) {
                    $max = (int) config('guild.enrichment.max_pages');
                    $queued = $this->finder->find($html->links(), $domain, $max - 1, [$url, $res->url]);
                }
            }

            $run->forceFill([
                'queued_urls' => $queued,
                'visited_urls' => $visited,
                'findings' => $findings,
                'pages_fetched' => $run->pages_fetched + ($note ? 0 : 1),
            ])->save();
        }

        if ($queued) {
            return false;
        }

        $run->forceFill(['summary' => $this->apply($company, $findings, $source, $run)])->save();

        return true;
    }

    /**
     * Websites are stored without "www."; some sites only answer on the www host. Switch once.
     */
    private function tryWww(WebsiteEnrichment $run, string $url): bool
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (str_starts_with($host, 'www.')) {
            return false;
        }
        $run->forceFill(['queued_urls' => [preg_replace('#^(https?://)#i', '$1www.', $url, 1)]])->save();

        return true;
    }

    /** Merge one page's facts into the run's findings (first source wins for single-valued facts). */
    private function collect(array $f, array $page, string $url): array
    {
        foreach ($page['emails'] as $email) {
            if (count($f['emails'] ?? []) < self::MAX_EMAILS) {
                $f['emails'][$email] ??= $url;
            }
        }
        foreach ($page['phones'] as $phone) {
            $f['phones'][$phone] ??= $url;
        }
        foreach ($page['social'] as $platform => $link) {
            $f['social'][$platform] ??= $link;
        }
        foreach ($page['org'] as $field => $value) {
            $f['org'][$field] ??= ['value' => $value, 'url' => $url];
        }
        if ($page['description'] && empty($f['description'])) {
            $f['description'] = ['value' => Str::limit($page['description'], 2000, ''), 'url' => $url];
        }
        foreach ($page['people'] as $p) {
            $key = mb_strtolower($p['full_name']);
            $current = $f['people'][$key] ?? null;
            if ((! $current && count($f['people'] ?? []) < self::MAX_PEOPLE) || ($current && $p['confidence'] > $current['confidence'])) {
                $f['people'][$key] = $p + ['url' => $url];
            }
        }
        $f['tech'] = TechFingerprinter::merge($f['tech'] ?? null, $page['tech']);

        return $f;
    }

    /** Write the findings. Returns a summary of what changed. */
    private function apply(Company $company, array $f, DataSource $source, WebsiteEnrichment $run): array
    {
        return DB::transaction(function () use ($company, $f, $source, $run) {
            $summary = ['pages' => $run->pages_fetched, 'people_found' => count($f['people'] ?? []), 'contacts_created' => 0,
                'published_emails' => 0, 'fields_filled' => []];
            $ctx = fn (string $url, ExtractionMethod $m = ExtractionMethod::HtmlRule, ?int $conf = null) => new ProvenanceContext($m, $source->id, Str::limit($url, 490, ''), $conf);

            // Company details: fill blanks only, never overwrite.
            $fill = [];
            $fromOrg = fn (string $k) => $f['org'][$k] ?? null;
            foreach (['address', 'postal_code', 'city', 'region'] as $field) {
                if (blank($company->{$field}) && ($v = $fromOrg($field))) {
                    $fill[$field] = [$v['value'], $v['url'], ExtractionMethod::StructuredData];
                }
            }
            if (blank($company->description) && ! empty($f['description'])) {
                $fill['description'] = [$f['description']['value'], $f['description']['url'], ExtractionMethod::HtmlRule];
            }
            if (blank($company->phone_e164)) {
                foreach ($f['phones'] ?? [] as $raw => $url) {
                    if ($e164 = $this->normalizer->phone((string) $raw, $company->country_code)) {
                        $fill['phone_e164'] = [$e164, $url, ExtractionMethod::HtmlRule];
                        break;
                    }
                }
            }
            foreach ($fill as $field => [$value, $url, $method]) {
                $company->{$field} = $value;
                $this->provenance->record($company, $field, $value, $method, $url, $source->id, 75);
            }
            $summary['fields_filled'] = array_keys($fill);

            $social = array_values(array_unique(array_merge((array) $company->social_links, array_values($f['social'] ?? []))));
            $company->forceFill([
                'social_links' => $social ?: null,
                'tech_indicators' => $f['tech'] ?? $company->tech_indicators,
                'last_enriched_at' => now(),
            ])->save();

            // People.
            foreach ($f['people'] ?? [] as $p) {
                try {
                    [, $created] = $this->contacts->resolve($company, ['full_name' => $p['full_name'], 'job_title' => $p['job_title']],
                        $ctx($p['url'], ExtractionMethod::from($p['method']), $p['confidence']));
                    $summary['contacts_created'] += $created ? 1 : 0;
                } catch (\InvalidArgumentException) {
                    // unusable name
                }
            }

            // Published emails: personal ones go to the matching person, shared inboxes to the company.
            $people = Contact::where('company_id', $company->id)->get();
            foreach ($f['emails'] ?? [] as $email => $url) {
                $owner = null;
                if (! $this->patterns->isRoleInbox($email)) {
                    $owner = $people->first(fn (Contact $c) => $this->patterns->patternFor($email, $c->full_name) !== null);
                }
                if ($this->emails->attach($company, $owner, $email, EmailClassification::Published, $ctx($url))) {
                    $summary['published_emails']++;
                    if (! $owner && blank($company->general_email) && $this->patterns->isRoleInbox($email)) {
                        $company->forceFill(['general_email' => $email])->save();
                        $this->provenance->record($company, 'general_email', $email, ExtractionMethod::HtmlRule, $url, $source->id, 80);
                    }
                }
            }

            $summary += $this->inferEmails($company, $source);
            $this->ranker->refresh($company);

            return $summary;
        });
    }

    /**
     * Learn the personal email pattern from published examples on the company's own domain, then
     * generate "inferred" addresses for decision-makers without one, only if the domain has MX records.
     *
     * @return array{pattern: ?string, mx_valid: ?bool, inferred_emails: int}
     */
    public function inferEmails(Company $company, ?DataSource $source = null): array
    {
        $examples = [];
        $contacts = Contact::where('company_id', $company->id)->with('emails')->get();
        foreach ($contacts as $c) {
            foreach ($c->emails as $e) {
                $onDomain = $this->normalizer->domain('http://'.Str::after($e->email, '@')) === $company->primary_domain;
                if ($onDomain && in_array($e->classification, [EmailClassification::Published, EmailClassification::Verified], true)) {
                    $examples[] = ['email' => $e->email, 'name' => $c->full_name];
                }
            }
        }

        $learned = $this->patterns->learn($examples);
        if (! $learned) {
            return ['pattern' => $company->email_pattern, 'mx_valid' => $company->mx_valid, 'inferred_emails' => 0];
        }

        if ($company->email_domain !== $learned['domain'] || ! $company->mx_checked_at || $company->mx_checked_at->lt(now()->subDays(30))) {
            $company->forceFill(['mx_valid' => $this->mx->hasMx($learned['domain']), 'mx_checked_at' => now()]);
        }
        $company->forceFill(['email_pattern' => $learned['pattern'], 'email_domain' => $learned['domain']])->save();

        $inferred = 0;
        if (config('guild.enrichment.infer_emails') && $company->mx_valid) {
            $source ??= $this->source();
            foreach ($contacts as $c) {
                if ($c->contact_role === ContactRole::Other || $c->emails->isNotEmpty()) {
                    continue;
                }
                $local = $this->patterns->build($learned['pattern'], $c->full_name);
                if (! $local) {
                    continue;
                }
                $ctx = new ProvenanceContext(ExtractionMethod::EmailPattern, $source->id, null, min(60, 30 + 10 * $learned['examples']));
                $email = $this->emails->attach($company, $c, $local.'@'.$learned['domain'], EmailClassification::Inferred, $ctx);
                if ($email && $email->wasRecentlyCreated) {
                    $email->forceFill(['pattern_used' => $learned['pattern'], 'mx_valid' => true])->save();
                    $inferred++;
                }
            }
        }

        return ['pattern' => $learned['pattern'], 'mx_valid' => $company->mx_valid, 'inferred_emails' => $inferred];
    }
}
