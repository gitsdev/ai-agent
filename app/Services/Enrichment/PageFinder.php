<?php

namespace App\Services\Enrichment;

use App\Services\Leads\Normalizer;

/**
 * Picks the pages worth analysing from a homepage's links (PRD §5.2): team/about first, because that is
 * where owners and founders are named, then contact/imprint, services, products, careers and news.
 * Keywords cover English and common European languages. Only same-domain HTML pages are returned.
 */
class PageFinder
{
    /** page type => pattern matched against the link path and text, in priority order */
    public const TYPES = [
        'team' => 'team|our-people|people|leadership|management|staff|meet-the|meet-us|founders?|board|equipe|équipe|equipo|squadra|unser-team|ons-team',
        'about' => 'about|our-story|story|who-we-are|history|a-propos|à propos|qui-sommes|ueber-uns|uber-uns|über uns|über-uns|sobre|quienes-somos|quiénes somos|chi-siamo|over-ons|historia|storia',
        'contact' => 'contact|kontakt|contacto|contatti|contato|impressum|imprint|legal-notice|mentions-legales|mentions légales|aviso-legal|colofon',
        'services' => 'services?|leistungen|servicios|servizi|what-we-do|solutions|catering|private-dining|events',
        'products' => 'products?|produkte|productos|prodotti|shop|store|menu|menus|carte',
        'careers' => 'careers?|jobs|karriere|empleo|trabaja|lavora-con-noi|join-us|vacancies|werken-bij',
        'news' => 'news|blog|press|aktuelles|noticias|notizie|actualites|actualités|nieuws',
    ];

    /** How many links of each type to keep. */
    private const PER_TYPE = ['team' => 2, 'about' => 1, 'contact' => 2, 'services' => 1, 'products' => 1, 'careers' => 1, 'news' => 1];

    public function __construct(private readonly Normalizer $normalizer) {}

    /**
     * @param  list<array{url: string, text: string}>  $links
     * @return list<string>
     */
    public function find(array $links, string $domain, int $limit, array $exclude = []): array
    {
        $seen = array_flip(array_map([$this, 'canonical'], $exclude));
        $byType = array_fill_keys(array_keys(self::TYPES), []);

        foreach ($links as $link) {
            $url = $this->canonical($link['url']);
            if (isset($seen[$url]) || $this->normalizer->domain($url) !== $domain || $this->isFile($url)) {
                continue;
            }
            $path = mb_strtolower(rawurldecode((string) parse_url($url, PHP_URL_PATH)));
            if ($path === '' || $path === '/') {
                continue;
            }
            $haystack = $path.' '.mb_strtolower($link['text']);
            foreach (self::TYPES as $type => $pattern) {
                if (preg_match('#(?<![\p{L}])('.$pattern.')(?![\p{L}])#u', $haystack)) {
                    if (count($byType[$type]) < self::PER_TYPE[$type]) {
                        $byType[$type][] = $url;
                        $seen[$url] = true;
                    }
                    break;
                }
            }
        }

        return array_slice(array_merge(...array_values($byType)), 0, max(0, $limit));
    }

    /** Scheme + host + path, no fragment; query kept only when it looks like a page id. */
    public function canonical(string $url): string
    {
        $p = parse_url($url);
        $path = $p['path'] ?? '/';
        $query = isset($p['query']) && preg_match('/^(page_id|p|lang)=[\w-]+$/', $p['query']) ? '?'.$p['query'] : '';

        return strtolower(($p['scheme'] ?? 'https').'://'.($p['host'] ?? '')).($path === '' ? '/' : $path).$query;
    }

    private function isFile(string $url): bool
    {
        return (bool) preg_match('/\.(pdf|jpe?g|png|gif|webp|svg|zip|docx?|xlsx?|pptx?|mp4|mp3|ics)$/i', (string) parse_url($url, PHP_URL_PATH));
    }
}
