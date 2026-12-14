<?php

namespace Database\Seeders;

use App\Enums\PermissionStatus;
use App\Enums\RobotsStatus;
use App\Enums\SourceType;
use App\Models\BusinessCategory;
use App\Models\Country;
use App\Models\CountryComplianceRule;
use App\Models\DataSource;
use App\Models\Industry;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * Countries, compliance defaults, taxonomy and built-in sources. Safe to re-run (idempotent).
 */
class ReferenceDataSeeder extends Seeder
{
    /** code => [name, region, timezone] (PRD §21 initial markets + expansion countries). */
    private const COUNTRIES = [
        'US' => ['United States', 'North America', 'America/New_York'],
        'GB' => ['United Kingdom', 'Europe', 'Europe/London'],
        'AE' => ['United Arab Emirates', 'Middle East', 'Asia/Dubai'],
        'SG' => ['Singapore', 'Asia', 'Asia/Singapore'],
        'TH' => ['Thailand', 'Asia', 'Asia/Bangkok'],
        'IE' => ['Ireland', 'Europe', 'Europe/Dublin'],
        'DE' => ['Germany', 'Europe', 'Europe/Berlin'],
        'FR' => ['France', 'Europe', 'Europe/Paris'],
        'NL' => ['Netherlands', 'Europe', 'Europe/Amsterdam'],
        'BE' => ['Belgium', 'Europe', 'Europe/Brussels'],
        'ES' => ['Spain', 'Europe', 'Europe/Madrid'],
        'IT' => ['Italy', 'Europe', 'Europe/Rome'],
        'PT' => ['Portugal', 'Europe', 'Europe/Lisbon'],
        'AT' => ['Austria', 'Europe', 'Europe/Vienna'],
        'SE' => ['Sweden', 'Europe', 'Europe/Stockholm'],
        'DK' => ['Denmark', 'Europe', 'Europe/Copenhagen'],
        'FI' => ['Finland', 'Europe', 'Europe/Helsinki'],
        'PL' => ['Poland', 'Europe', 'Europe/Warsaw'],
    ];

    /**
     * Conservative starting points ONLY: not legal advice. Every rule must be reviewed by
     * Guild's legal adviser (legal_reviewed_at) before campaigns are sent (PLAN §4.9).
     */
    private const COMPLIANCE = [
        'US' => [true, false, 'CAN-SPAM: opt-out model; include physical address and working unsubscribe.'],
        'GB' => [true, false, 'PECR: B2B email to corporate subscribers generally permitted with opt-out; sole traders/partnerships treated as individuals. UK GDPR legitimate-interest assessment needed.'],
        'IE' => [true, false, 'ePrivacy (S.I. 336/2011): B2B email to corporate addresses generally permitted with opt-out. Verify with counsel.'],
        'FR' => [true, false, 'CNIL: B2B prospecting allowed if the message relates to the recipient\'s professional role, with opt-out.'],
        'AE' => [false, true, 'UAE PDPL and TDRA marketing rules: review required before enabling.'],
        'SG' => [false, true, 'PDPA / Spam Control Act: review required before enabling.'],
        'TH' => [false, true, 'Thai PDPA: review required before enabling.'],
        'DE' => [false, true, 'UWG §7: unsolicited B2B marketing email generally requires prior consent.'],
    ];

    /** Industry => [category => osm tags] */
    private const TAXONOMY = [
        'Food & Hospitality' => [
            'Restaurants' => ['amenity' => 'restaurant'],
            'Cafes' => ['amenity' => 'cafe'],
            'Bars & Pubs' => ['amenity' => ['bar', 'pub']],
            'Fast Food' => ['amenity' => 'fast_food'],
            'Hotels' => ['tourism' => 'hotel'],
            'Catering' => ['craft' => 'caterer'],
        ],
        'Marketing & Digital Agencies' => [
            'Digital Agencies' => ['office' => 'advertising_agency'],
            'Marketing Agencies' => ['office' => 'advertising_agency'],
            'Web Design & Development' => ['office' => 'it'],
        ],
        'Retail & E-commerce' => [
            'E-commerce Businesses' => null,
            'Retail Stores' => ['shop' => '*'],
            'Fashion & Apparel' => ['shop' => 'clothes'],
        ],
        'Logistics & Transport' => [
            'Freight Forwarding' => ['office' => 'logistics'],
            'Courier & Delivery' => ['office' => 'courier'],
            'Warehousing' => ['building' => 'warehouse'],
        ],
        'Technology' => [
            'Software Companies' => ['office' => 'it'],
            'IT Services' => ['office' => 'it'],
        ],
        'Professional Services' => [
            'Accounting' => ['office' => 'accountant'],
            'Legal Services' => ['office' => 'lawyer'],
            'Consulting' => ['office' => 'consulting'],
        ],
        'Healthcare' => [
            'Clinics' => ['amenity' => 'clinic'],
            'Dental Practices' => ['amenity' => 'dentist'],
            'Pharmacies' => ['amenity' => 'pharmacy'],
        ],
        'Small & Medium Businesses' => [
            'General SMB' => null,
        ],
    ];

    public function run(): void
    {
        foreach (self::COUNTRIES as $code => [$name, $region, $tz]) {
            Country::updateOrCreate(['code' => $code], ['name' => $name, 'region' => $region, 'timezone' => $tz, 'is_active' => true]);

            [$allowed, $consent, $notes] = self::COMPLIANCE[$code]
                ?? [false, true, 'Not yet reviewed: national ePrivacy rules vary. Blocked until legal review.'];

            CountryComplianceRule::firstOrCreate(['country_code' => $code], [
                'cold_b2b_email_allowed' => $allowed,
                'requires_prior_consent' => $consent,
                'allow_inferred_emails' => false,
                'requires_physical_address' => true,
                'requires_unsubscribe_link' => true,
                'notes' => $notes.' [Default; needs legal review]',
            ]);
        }

        foreach (self::TAXONOMY as $industryName => $categories) {
            $industry = Industry::firstOrCreate(['slug' => Str::slug($industryName)], ['name' => $industryName]);
            foreach ($categories as $categoryName => $osm) {
                BusinessCategory::firstOrCreate(
                    ['slug' => Str::slug($industryName.' '.$categoryName)],
                    ['industry_id' => $industry->id, 'name' => $categoryName, 'osm_tags' => $osm],
                );
            }
        }

        // Built-in sources: always available, not crawled.
        foreach ([DataSource::CSV_IMPORT => SourceType::Csv, DataSource::MANUAL_ENTRY => SourceType::Manual] as $name => $type) {
            DataSource::firstOrCreate(['name' => $name, 'is_system' => true], [
                'type' => $type,
                'permission_status' => PermissionStatus::Approved,
                'robots_status' => RobotsStatus::NotApplicable,
                'is_enabled' => true,
                'review_notes' => 'Built-in: user-provided data.',
                'last_reviewed_at' => now(),
            ]);
        }

        // Candidate discovery sources for Phase 2: created PENDING, so an admin must review terms and approve.
        $candidates = [
            ['OpenStreetMap (Overpass API)', 'overpass-api.de', SourceType::OpenData, null, 'overpass', 'https://wiki.openstreetmap.org/wiki/Overpass_API#Public_Overpass_API_instances', 'ODbL licence: attribution required. Keep queries small; respect usage policy.'],
            ['UK Companies House API', 'api.company-information.service.gov.uk', SourceType::Registry, 'GB', 'companies_house', 'https://developer.company-information.service.gov.uk/', 'Free API key. 600 requests / 5 min. Officers data = public register.'],
            ['Wikidata', 'query.wikidata.org', SourceType::OpenData, null, 'wikidata', 'https://www.wikidata.org/wiki/Wikidata:Data_access', 'CC0. SPARQL endpoint with usage limits.'],
        ];
        foreach ($candidates as [$name, $domain, $type, $country, $adapter, $terms, $notes]) {
            DataSource::firstOrCreate(['name' => $name], [
                'domain' => $domain,
                'type' => $type,
                'country_code' => $country,
                'adapter' => $adapter,
                'terms_url' => $terms,
                'permission_status' => PermissionStatus::Pending,
                'robots_status' => RobotsStatus::NotApplicable,
                'review_notes' => $notes,
                'is_enabled' => false,
            ]);
        }
    }
}
