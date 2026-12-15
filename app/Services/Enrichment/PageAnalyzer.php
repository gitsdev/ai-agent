<?php

namespace App\Services\Enrichment;

use App\Services\Crawler\HtmlExtractor;
use App\Services\Discovery\JsonLdMapper;

/**
 * Deterministic facts from one page of a company website (PLAN §4.4): published emails, phones,
 * social profiles, schema.org business details, people with titles, and technology indicators.
 */
class PageAnalyzer
{
    private const SOCIAL = [
        'facebook' => '#^https?://(www\.|m\.)?facebook\.com/(?!sharer|share|dialog|plugins|tr\b)[^/?\#]+#i',
        'instagram' => '#^https?://(www\.)?instagram\.com/(?!p/|explore/|share)[^/?\#]+#i',
        'x' => '#^https?://(www\.)?(twitter|x)\.com/(?!intent|share|home)[^/?\#]+#i',
        'youtube' => '#^https?://(www\.)?youtube\.com/(channel/|c/|user/|@)[^/?\#]+#i',
        'tiktok' => '#^https?://(www\.)?tiktok\.com/@[^/?\#]+#i',
        'linkedin' => '#^https?://([a-z]{2,3}\.)?linkedin\.com/company/[^/?\#]+#i',   // stored as a link only; never fetched
        'pinterest' => '#^https?://(www\.)?pinterest\.[a-z.]+/[^/?\#]+#i',
    ];

    /** Addresses that appear on sites but are not the business's (placeholders, platform/tracking inboxes). */
    private const BLOCKED_EMAIL_DOMAINS = [
        'example.com', 'example.org', 'domain.com', 'yourdomain.com', 'email.com', 'mysite.com', 'website.com', 'sentry.io',
        'wixpress.com', 'sentry-next.wixpress.com', 'sentry.wixpress.com', 'godaddy.com', 'squarespace.com', 'shopify.com',
    ];

    public function __construct(
        private readonly PersonExtractor $people,
        private readonly TechFingerprinter $tech,
    ) {}

    /**
     * @return array{emails: list<string>, phones: list<string>, social: array<string, string>, org: array<string, mixed>,
     *               description: ?string, people: list<array>, tech: array}
     */
    public function analyze(HtmlExtractor $html, string $url, string $countryCode): array
    {
        $orgs = $html->organizations();
        $org = $orgs ? JsonLdMapper::candidate($orgs[0], $url, $countryCode, $html->absolute(...)) : [];

        $phones = $html->phones();
        if (! empty($org['phone'])) {
            array_unshift($phones, $org['phone']);
        }

        $emails = array_merge($html->emails(), $html->protectedEmails(), $this->textEmails($html->text()));
        if (! empty($org['email'])) {
            $emails[] = strtolower($org['email']);
        }

        return [
            'emails' => array_values(array_unique(array_filter($emails, [$this, 'usableEmail']))),
            'phones' => array_values(array_unique($phones)),
            'social' => $this->social($html),
            'org' => array_filter(array_intersect_key($org, array_flip(['description', 'address', 'postal_code', 'city', 'region', 'phone', 'email']))),
            'description' => $org['description'] ?? $html->meta('description') ?? $html->meta('og:description'),
            'people' => $this->people->extract($html, $url),
            'tech' => $this->tech->analyze($html, $url),
        ];
    }

    /** Plain and lightly obfuscated addresses in visible text: "info [at] acme [dot] com". */
    private function textEmails(string $text): array
    {
        $text = preg_replace(['/\s*[\[(]\s*at\s*[\])]\s*/i', '/\s*[\[(]\s*dot\s*[\])]\s*/i'], ['@', '.'], $text);
        preg_match_all('/[a-z0-9][a-z0-9._%+\-]{0,63}@[a-z0-9](?:[a-z0-9\-]{0,62}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9\-]{0,62}[a-z0-9])?)*\.[a-z]{2,24}/i', $text, $m);

        return array_map('strtolower', $m[0]);
    }

    public function usableEmail(string $email): bool
    {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 120) {
            return false;
        }
        [$local, $domain] = explode('@', strtolower($email), 2);

        return ! preg_match('/\.(png|jpe?g|gif|webp|svg|css|js)$/', $domain)
            && ! in_array($domain, self::BLOCKED_EMAIL_DOMAINS, true)
            && ! preg_match('/^(no-?reply|donotreply|do-not-reply|example|your\.?name|name|email|user|test)$/', $local)
            && ! preg_match('/^[0-9a-f]{24,}$/', $local);
    }

    /** @return array<string, string> platform => profile URL (first seen) */
    private function social(HtmlExtractor $html): array
    {
        $out = [];
        foreach ($html->links() as $link) {
            foreach (self::SOCIAL as $platform => $re) {
                if (! isset($out[$platform]) && preg_match($re, $link['url'])) {
                    $out[$platform] = strtok($link['url'], '?#');
                }
            }
        }

        return $out;
    }
}
