<?php

namespace App\Services\Enrichment;

use App\Enums\ContactRole;
use App\Enums\ExtractionMethod;
use App\Services\Crawler\HtmlExtractor;

/**
 * Deterministic people extraction:
 *  1. schema.org Person nodes (JSON-LD), including an organization's founder/employee lists;
 *  2. "Name" next to a decision-maker title (team cards: heading + role line);
 *  3. sentence patterns: "Jane Doe, owner", "Owner: Jane Doe", "founded by Jane Doe".
 * Only people whose title maps to a known decision-maker role are kept from HTML text,
 * so chefs, waiters and testimonial authors are ignored.
 */
class RulePersonExtractor implements PersonExtractor
{
    private const NAME = "\\p{Lu}[\\p{Ll}'’\\-]+(?:\\s+(?:van|von|de|da|di|del|der|la|le|bin|al)?\\s*\\p{Lu}[\\p{Ll}'’\\-]+){1,3}";

    /** Capitalised words that appear in headings but are not names. */
    private const NOT_NAME_WORDS = [
        'our', 'the', 'team', 'meet', 'about', 'contact', 'us', 'read', 'more', 'menu', 'home', 'book', 'table', 'privacy', 'policy',
        'terms', 'opening', 'hours', 'view', 'all', 'new', 'news', 'services', 'careers', 'join', 'welcome', 'restaurant', 'cafe',
        'group', 'company', 'ltd', 'limited', 'street', 'road', 'avenue', 'lane', 'square', 'private', 'dining', 'events', 'gift',
        'cards', 'kitchen', 'bar', 'grill', 'house', 'find', 'get', 'in', 'touch', 'follow', 'call', 'email', 'phone', 'address',
        'monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday', 'founder', 'owner', 'director', 'manager',
        'chef', 'head', 'general', 'managing', 'chief', 'executive', 'officer', 'operations', 'story', 'history', 'and', 'with',
        'for', 'of', 'at', 'by', 'from', 'leadership', 'management', 'board', 'people', 'about', 'who', 'we', 'are', 'what', 'do',
    ];

    private const TITLE_WORDS = 'owner|co-owner|proprietor|founder|co-founder|cofounder|ceo|chief executive(?: officer)?|managing director|'
        .'managing partner|president|general manager|operations manager|head of operations|director of operations|coo|cto|'
        .'chief technology officer|it director|head of it|e-?commerce manager|head of digital|business director|director|partner|'
        .'inhaber(?:in)?|geschäftsführer(?:in)?|gründer(?:in)?|propriétaire|fondat(?:eur|rice)|gérant(?:e)?|propietari[oa]|'
        .'fundador(?:a)?|titolare|fondat(?:ore|rice)|eigenaar|oprichter';

    public function extract(HtmlExtractor $html, string $url): array
    {
        $people = [];
        foreach ($this->fromJsonLd($html) as $p) {
            $people[] = $p;
        }
        foreach ($this->fromText($html->text()) as $p) {
            $people[] = $p;
        }

        // Keep the best entry per name.
        $best = [];
        foreach ($people as $p) {
            $key = mb_strtolower($p['full_name']);
            if (! isset($best[$key]) || $p['confidence'] > $best[$key]['confidence'] || (! $best[$key]['job_title'] && $p['job_title'])) {
                $best[$key] = $p;
            }
        }

        return array_values($best);
    }

    private function fromJsonLd(HtmlExtractor $html): array
    {
        $out = [];
        $add = function ($node, ?string $fallbackTitle) use (&$out) {
            foreach (array_is_list((array) $node) ? (array) $node : [$node] as $n) {
                if (is_string($n)) {
                    $n = ['name' => $n];
                }
                if (! is_array($n) || empty($n['name']) || ! is_string($n['name'])) {
                    continue;
                }
                if (isset($n['@type']) && ! in_array('person', array_map('strtolower', (array) $n['@type']), true)) {
                    continue;
                }
                $name = $this->cleanName($n['name']);
                if ($name) {
                    $title = is_string($n['jobTitle'] ?? null) ? trim($n['jobTitle']) : $fallbackTitle;
                    $out[] = ['full_name' => $name, 'job_title' => $title, 'confidence' => 85, 'method' => ExtractionMethod::StructuredData->value];
                }
            }
        };

        foreach ($html->jsonLd() as $node) {
            $types = array_map('strtolower', (array) ($node['@type'] ?? []));
            if (in_array('person', $types, true) && ! empty($node['jobTitle'])) {
                $add($node, null);   // standalone Person needs a title, otherwise it may be an author or reviewer
            }
            foreach (['founder' => 'Founder', 'founders' => 'Founder', 'employee' => null, 'employees' => null] as $prop => $title) {
                if (isset($node[$prop])) {
                    $add($node[$prop], $title);
                }
            }
        }

        return $out;
    }

    private function fromText(string $text): array
    {
        $out = [];
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text))));
        $name = self::NAME;
        $titles = self::TITLE_WORDS;

        // Team cards: a name line followed (within two lines) by a title line, or the reverse.
        foreach ($lines as $i => $line) {
            if (mb_strlen($line) > 45 || ! ($n = $this->cleanName($line, strict: true))) {
                continue;
            }
            // The line below is the usual title position; the line above only counts when it does not
            // already belong to the previous person's card ("Raj Patel / General Manager / Marco Rossi").
            $below = $lines[$i + 1] ?? null;
            $above = $lines[$i - 1] ?? null;
            $title = null;
            if ($below && mb_strlen($below) <= 80 && $this->isDecisionTitle($below)) {
                $title = $below;
            } elseif ($above && mb_strlen($above) <= 80 && $this->isDecisionTitle($above)
                && ! (isset($lines[$i - 2]) && $this->cleanName($lines[$i - 2], strict: true))) {
                $title = $above;
            }
            if ($title) {
                $out[] = ['full_name' => $n, 'job_title' => $title, 'confidence' => 70, 'method' => ExtractionMethod::HtmlRule->value];
            }
        }

        // Sentence patterns run within one text block at a time: joining blocks would pair a title from
        // one team card with the name on the next ("Operations Manager" + "Marco Rossi").
        foreach ($lines as $line) {
            array_push($out, ...$this->fromSentence($line));
        }

        return $out;
    }

    private function fromSentence(string $flat): array
    {
        $out = [];
        $name = self::NAME;
        $titles = self::TITLE_WORDS;
        $patterns = [
            // "Jane Doe, Owner" / "Jane Doe – Founder & CEO" / "Jane Doe (Owner)"
            "/(?<name>{$name})\\s*(?:,|–|—|-|\\(|\\|)\\s*(?:our\\s+|the\\s+)?(?<title>(?i:(?:co-?)?(?:{$titles})(?:\\s*(?:&|and|\\/)\\s*(?:{$titles}))?))\\b/u",
            // "Owner: Jane Doe" / "Inhaber: Max Mustermann" / "Founder Jane Doe"
            "/\\b(?<title>(?i:{$titles}))\\s*(?::|–|—|-)?\\s+(?<name>{$name})/u",
        ];
        foreach ($patterns as $re) {
            if (preg_match_all($re, $flat, $m, PREG_SET_ORDER)) {
                foreach ($m as $hit) {
                    if (($n = $this->cleanName($hit['name'])) && $this->isDecisionTitle($hit['title'])) {
                        $out[] = ['full_name' => $n, 'job_title' => ucfirst(trim($hit['title'])), 'confidence' => 60, 'method' => ExtractionMethod::HtmlRule->value];
                    }
                }
            }
        }
        // "founded (in 1998) by Jane Doe (and John Doe)"
        if (preg_match_all("/(?:founded|established|started|opened)(?:\\s+in\\s+\\d{4})?\\s+by\\s+(?<a>{$name})(?:\\s+and\\s+(?<b>{$name}))?/iu", $flat, $m, PREG_SET_ORDER)) {
            foreach ($m as $hit) {
                foreach (array_filter([$hit['a'] ?? null, $hit['b'] ?? null]) as $raw) {
                    if ($n = $this->cleanName($raw)) {
                        $out[] = ['full_name' => $n, 'job_title' => 'Founder', 'confidence' => 60, 'method' => ExtractionMethod::HtmlRule->value];
                    }
                }
            }
        }

        return $out;
    }

    private function isDecisionTitle(string $title): bool
    {
        return (bool) preg_match('/(?<![\p{L}])('.self::TITLE_WORDS.')(?![\p{L}])/iu', $title)
            && ContactRole::fromTitle($title) !== ContactRole::Other;
    }

    /** Returns a tidy person name, or null when the text does not look like one. */
    private function cleanName(string $raw, bool $strict = false): ?string
    {
        $raw = trim(preg_replace('/^(mr|mrs|ms|miss|dr|prof|herr|frau|mme|m)\.?\s+/iu', '', trim($raw)), " \t,.:;-–—|()");
        if (! preg_match('/^'.self::NAME.'$/u', $raw)) {
            return null;
        }
        $words = preg_split('/\s+/u', $raw);
        if (! $strict) {
            // "Meet Jane Doe" / "Jane Doe Restaurant": drop heading words around the name.
            $stop = fn ($w) => in_array(mb_strtolower($w), self::NOT_NAME_WORDS, true);
            while ($words && $stop($words[0])) {
                array_shift($words);
            }
            while ($words && $stop(end($words))) {
                array_pop($words);
            }
            $raw = implode(' ', $words);
        }
        if (count($words) < 2 || count($words) > 4) {
            return null;
        }
        foreach ($words as $w) {
            if (in_array(mb_strtolower($w), self::NOT_NAME_WORDS, true)) {
                return null;
            }
        }
        if ($strict && mb_strtoupper($raw) === $raw) {
            return null;   // ALL-CAPS headings are usually section titles
        }

        return $raw;
    }
}
