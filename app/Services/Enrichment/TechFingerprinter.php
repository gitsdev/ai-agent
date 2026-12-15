<?php

namespace App\Services\Enrichment;

use App\Services\Crawler\HtmlExtractor;

/**
 * Technology and digital-presence indicators from markup signatures (PRD §5.1 "Technology Information").
 * These are hints for qualification (e.g. "takes bookings by phone only", "old site without mobile layout").
 */
class TechFingerprinter
{
    /** name => [category, regex on the raw HTML] */
    public const SIGNATURES = [
        'WordPress' => ['cms', '#/wp-content/|/wp-includes/|<meta[^>]+generator[^>]+wordpress#i'],
        'WooCommerce' => ['ecommerce', '#woocommerce#i'],
        'Shopify' => ['ecommerce', '#cdn\.shopify\.com|myshopify\.com#i'],
        'Wix' => ['cms', '#static\.wixstatic\.com|<meta[^>]+generator[^>]+wix\.com#i'],
        'Squarespace' => ['cms', '#squarespace\.com|static1\.squarespace#i'],
        'Webflow' => ['cms', '#webflow\.(com|io)|data-wf-site#i'],
        'Joomla' => ['cms', '#<meta[^>]+generator[^>]+joomla#i'],
        'Drupal' => ['cms', '#<meta[^>]+generator[^>]+drupal|/sites/default/files/#i'],
        'GoDaddy Website Builder' => ['cms', '#img1\.wsimg\.com|godaddy\s*website\s*builder#i'],
        'Magento' => ['ecommerce', '#/static/version\d+/frontend/|mage/cookies#i'],
        'BigCommerce' => ['ecommerce', '#bigcommerce\.com#i'],
        'OpenTable' => ['booking', '#opentable\.(com|co\.uk)#i'],
        'Resy' => ['booking', '#resy\.com#i'],
        'SevenRooms' => ['booking', '#sevenrooms\.com#i'],
        'TheFork' => ['booking', '#thefork\.|lafourchette\.com#i'],
        'Quandoo' => ['booking', '#quandoo\.#i'],
        'ResDiary' => ['booking', '#resdiary\.com#i'],
        'Tock' => ['booking', '#exploretock\.com#i'],
        'Calendly' => ['booking', '#calendly\.com#i'],
        'Fresha' => ['booking', '#fresha\.com#i'],
        'Mindbody' => ['booking', '#mindbodyonline\.com|healcode#i'],
        'Toast' => ['ordering', '#toasttab\.com#i'],
        'Square Online' => ['ordering', '#square\.site|squareup\.com#i'],
        'ChowNow' => ['ordering', '#chownow\.com#i'],
        'Olo' => ['ordering', '#olo\.com#i'],
        'Deliveroo' => ['ordering', '#deliveroo\.#i'],
        'Uber Eats' => ['ordering', '#ubereats\.com#i'],
        'DoorDash' => ['ordering', '#doordash\.com#i'],
        'Just Eat' => ['ordering', '#just-eat\.|justeat\.#i'],
        'Grubhub' => ['ordering', '#grubhub\.com#i'],
        'Google Analytics' => ['analytics', '#google-analytics\.com|googletagmanager\.com/gtag#i'],
        'Google Tag Manager' => ['analytics', '#googletagmanager\.com/gtm\.js|GTM-[A-Z0-9]+#'],
        'Meta Pixel' => ['marketing', '#connect\.facebook\.net/[^"\']+/fbevents\.js#i'],
        'Hotjar' => ['analytics', '#static\.hotjar\.com#i'],
        'HubSpot' => ['marketing', '#js\.hs-scripts\.com|js\.hsforms\.net#i'],
        'Mailchimp' => ['marketing', '#list-manage\.com|chimpstatic\.com#i'],
        'Intercom' => ['chat', '#widget\.intercom\.io#i'],
        'Tawk.to' => ['chat', '#embed\.tawk\.to#i'],
        'Zendesk' => ['chat', '#static\.zdassets\.com#i'],
        'Stripe' => ['payments', '#js\.stripe\.com#i'],
        'PayPal' => ['payments', '#paypal\.com/sdk|paypalobjects\.com#i'],
    ];

    /** @return array{technologies: list<array{name: string, category: string}>, https: bool, mobile_viewport: bool, copyright_year: ?int} */
    public function analyze(HtmlExtractor $html, string $url): array
    {
        $raw = $html->html();
        $tech = [];
        foreach (self::SIGNATURES as $name => [$category, $regex]) {
            if (preg_match($regex, $raw)) {
                $tech[] = ['name' => $name, 'category' => $category];
            }
        }

        $year = null;
        if (preg_match_all('/(?:©|&copy;|copyright)\s*(?:\d{4}\s*[-–]\s*)?((?:19|20)\d{2})/iu', $html->text(), $m)) {
            $year = (int) max($m[1]);
        }

        return [
            'technologies' => $tech,
            'https' => str_starts_with(strtolower($url), 'https://'),
            'mobile_viewport' => (bool) $html->meta('viewport'),
            'copyright_year' => $year,
        ];
    }

    /** Merge indicators from several pages of one site. */
    public static function merge(?array $a, array $b): array
    {
        if (! $a) {
            return $b;
        }
        $names = array_column($a['technologies'] ?? [], null, 'name') + array_column($b['technologies'] ?? [], null, 'name');

        return [
            'technologies' => array_values($names),
            'https' => ($a['https'] ?? false) && ($b['https'] ?? false),
            'mobile_viewport' => ($a['mobile_viewport'] ?? false) || ($b['mobile_viewport'] ?? false),
            'copyright_year' => max($a['copyright_year'] ?? 0, $b['copyright_year'] ?? 0) ?: null,
        ];
    }
}
