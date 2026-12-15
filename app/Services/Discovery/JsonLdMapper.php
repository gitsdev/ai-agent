<?php

namespace App\Services\Discovery;

use App\Enums\ExtractionMethod;
use App\Models\Country;

/** Maps a schema.org Organization/LocalBusiness node to a discovery candidate. */
class JsonLdMapper
{
    public static function candidate(array $org, string $pageUrl, string $defaultCountry, ?callable $absolute = null): array
    {
        $address = $org['address'] ?? [];
        if (is_array($address) && array_is_list($address)) {
            $address = $address[0] ?? [];
        }
        $address = is_array($address) ? $address : ['streetAddress' => (string) $address];
        $country = $address['addressCountry'] ?? null;
        if (is_array($country)) {
            $country = $country['name'] ?? null;
        }
        $country = Country::resolve(is_string($country) ? $country : null) ?? $defaultCountry;

        $url = self::str($org['url'] ?? null);
        if ($url && $absolute) {
            $url = $absolute($url);
        }

        $contacts = [];
        foreach (['founder' => 'Founder', 'employee' => null, 'member' => null] as $key => $defaultTitle) {
            foreach (self::list($org[$key] ?? []) as $person) {
                if (! is_array($person) || strtolower((string) ($person['@type'] ?? 'Person')) !== 'person' || empty($person['name'])) {
                    continue;
                }
                $contacts[] = [
                    'full_name' => self::str($person['name']),
                    'job_title' => self::str($person['jobTitle'] ?? null) ?? $defaultTitle,
                    'email' => self::email($person['email'] ?? null),
                ];
            }
        }

        $social = array_values(array_filter(array_map(fn ($u) => is_string($u) ? $u : null, self::list($org['sameAs'] ?? []))));

        return [
            'name' => self::str($org['name']),
            'registered_name' => self::str($org['legalName'] ?? null),
            'website' => $url,
            'country_code' => $country,
            'region' => self::str($address['addressRegion'] ?? null),
            'city' => self::str($address['addressLocality'] ?? null),
            'address' => self::str($address['streetAddress'] ?? null),
            'postal_code' => self::str($address['postalCode'] ?? null),
            'phone' => self::str(is_array($org['telephone'] ?? null) ? ($org['telephone'][0] ?? null) : ($org['telephone'] ?? null)),
            'email' => self::email($org['email'] ?? null),
            'description' => self::str($org['description'] ?? null),
            'contacts' => $contacts,
            'social_links' => $social,
            'source_url' => $pageUrl,
            'method' => ExtractionMethod::StructuredData->value,
            'confidence' => 80,
        ];
    }

    private static function list(mixed $v): array
    {
        if (! is_array($v)) {
            return $v === null ? [] : [$v];
        }

        return array_is_list($v) ? $v : [$v];
    }

    private static function str(mixed $v): ?string
    {
        if (! is_scalar($v)) {
            return null;
        }
        $v = trim(strip_tags((string) $v));

        return $v === '' ? null : $v;
    }

    private static function email(mixed $v): ?string
    {
        $v = self::str($v);

        return $v ? strtolower(preg_replace('/^mailto:/i', '', $v)) : null;
    }
}
