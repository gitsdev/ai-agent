<?php

namespace App\Services\Leads;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;
use Pdp\Domain;
use Pdp\Rules;
use Throwable;
use Transliterator;

/**
 * Normalization used for deduplication (PLAN §4.2).
 */
class Normalizer
{
    /** Legal-form words removed from company names before matching. */
    private const LEGAL_SUFFIXES = [
        'limited', 'ltd', 'llc', 'l l c', 'inc', 'incorporated', 'plc', 'pte', 'pvt', 'private', 'gmbh', 'ag', 'sa',
        'sas', 'sarl', 'srl', 'bv', 'nv', 'fze', 'fzco', 'fz', 'dmcc', 'co', 'corp', 'corporation', 'company', 'llp',
        'lp', 'pty', 'bhd', 'sdn', 'kg', 'oy', 'ab', 'as', 'aps', 'spa', 'sl', 'ug', 'est', 'group', 'holdings',
    ];

    /** Domains that never identify a single business (social, maps, review and link sites). */
    private const NON_COMPANY_DOMAINS = [
        'facebook.com', 'fb.com', 'instagram.com', 'linkedin.com', 'twitter.com', 'x.com', 'tiktok.com', 'youtube.com',
        'google.com', 'goo.gl', 'g.page', 'yelp.com', 'tripadvisor.com', 'linktr.ee', 'wa.me', 'whatsapp.com',
        'bit.ly', 'pinterest.com', 'threads.net',
    ];

    /** Shared hosting platforms: the full host (e.g. shop.wixsite.com) identifies the business. */
    private const SHARED_PLATFORMS = [
        'wixsite.com', 'wordpress.com', 'blogspot.com', 'squarespace.com', 'myshopify.com', 'weebly.com',
        'webflow.io', 'godaddysites.com', 'business.site', 'github.io', 'netlify.app', 'vercel.app', 'carrd.co',
        'jimdosite.com', 'site123.me', 'strikingly.com', 'square.site', 'ueniweb.com',
    ];

    private static ?Rules $rules = null;

    public function companyName(?string $name): string
    {
        $s = $this->ascii((string) $name);
        $s = str_replace('&', ' and ', $s);
        $s = preg_replace('/[^a-z0-9 ]+/', ' ', $s);
        $words = array_values(array_filter(explode(' ', $s), fn ($w) => $w !== ''));

        // Drop legal-form words at the end, and a leading "the".
        while (count($words) > 1 && in_array(end($words), self::LEGAL_SUFFIXES, true)) {
            array_pop($words);
        }
        if (count($words) > 1 && $words[0] === 'the') {
            array_shift($words);
        }

        return implode(' ', $words);
    }

    public function personName(?string $name): string
    {
        $s = preg_replace('/[^a-z0-9 \-\']+/', ' ', $this->ascii((string) $name));
        $s = preg_replace('/^(mr|mrs|ms|miss|dr|prof|sir)\s+/', '', trim($s));

        return trim(preg_replace('/\s+/', ' ', $s));
    }

    /** sha256 of normalized name + country + city, a secondary duplicate key. */
    public function dedupeKey(string $normalizedName, string $countryCode, ?string $city): string
    {
        return hash('sha256', $normalizedName.'|'.strtoupper($countryCode).'|'.$this->ascii((string) $city));
    }

    /** Normalize a URL into a canonical https://host/ form, or null if invalid. */
    public function website(?string $url): ?string
    {
        $host = $this->host($url);

        return $host ? 'https://'.$host : null;
    }

    /**
     * Registrable domain that identifies the business (e.g. "shop.example.co.uk" -> "example.co.uk").
     * Returns null for social/maps/link sites, which never identify one business.
     */
    public function domain(?string $url): ?string
    {
        $host = $this->host($url);
        if (! $host) {
            return null;
        }

        try {
            $registrable = (string) self::rules()->resolve(Domain::fromIDNA2008($host))->registrableDomain()->toString();
        } catch (Throwable) {
            $registrable = '';
        }
        $registrable = $registrable !== '' ? $registrable : $host;

        foreach (self::NON_COMPANY_DOMAINS as $blocked) {
            if ($registrable === $blocked || str_ends_with($registrable, '.'.$blocked)) {
                return null;
            }
        }
        if (in_array($registrable, self::SHARED_PLATFORMS, true)) {
            return $host === $registrable ? null : $host;
        }

        return $registrable;
    }

    public function phone(?string $raw, ?string $countryCode): ?string
    {
        $raw = trim((string) $raw);
        if ($raw === '') {
            return null;
        }
        $util = PhoneNumberUtil::getInstance();
        try {
            $number = $util->parse($raw, strtoupper((string) $countryCode) ?: null);

            return $util->isValidNumber($number) ? $util->format($number, PhoneNumberFormat::E164) : null;
        } catch (NumberParseException) {
            return null;
        }
    }

    public function email(?string $email): ?string
    {
        $email = strtolower(trim((string) $email));
        $email = preg_replace('/^mailto:/', '', $email);

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    private function host(?string $url): ?string
    {
        $url = trim((string) $url);
        if ($url === '') {
            return null;
        }
        if (! preg_match('#^[a-z][a-z0-9+.\-]*://#i', $url)) {
            $url = 'http://'.$url;
        }
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || ! str_contains($host, '.')) {
            return null;
        }
        $host = strtolower(rtrim($host, '.'));
        if (function_exists('idn_to_ascii')) {
            $host = idn_to_ascii($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host;
        }
        $host = preg_replace('/^www\d?\./', '', $host);

        // Reject IP literals and anything that is not a plausible hostname.
        if (filter_var($host, FILTER_VALIDATE_IP) || ! preg_match('/^[a-z0-9.\-]+$/', $host)) {
            return null;
        }

        return $host;
    }

    private function ascii(string $s): string
    {
        static $tr = null;
        if ($tr === null && class_exists(Transliterator::class)) {
            $tr = Transliterator::create('Any-Latin; Latin-ASCII; Lower()') ?: false;
        }
        $s = $tr ? $tr->transliterate($s) : strtolower((string) @iconv('UTF-8', 'ASCII//TRANSLIT', $s));

        return trim(preg_replace('/\s+/', ' ', strtolower($s)));
    }

    private static function rules(): Rules
    {
        return self::$rules ??= Rules::fromPath(resource_path('data/public_suffix_list.dat'));
    }
}
