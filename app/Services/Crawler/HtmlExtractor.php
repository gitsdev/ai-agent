<?php

namespace App\Services\Crawler;

use DOMDocument;
use DOMNode;
use DOMXPath;

/**
 * Deterministic extraction from HTML with DOMDocument/DOMXPath (PRD §13.1):
 * JSON-LD organizations, meta tags, title, mailto/tel links and XPath field selection.
 */
class HtmlExtractor
{
    private const ORG_TYPES = [
        'organization', 'localbusiness', 'corporation', 'restaurant', 'foodestablishment', 'cafeorcoffeeshop', 'barorpub',
        'store', 'onlinestore', 'onlinebusiness', 'professionalservice', 'hotel', 'lodgingbusiness', 'medicalbusiness',
        'dentist', 'medicalclinic', 'pharmacy', 'legalservice', 'accountingservice', 'movingcompany', 'homeandconstructionbusiness',
        'automotivebusiness', 'financialservice', 'travelagency', 'fastfoodrestaurant', 'bakery', 'winery', 'brewery',
    ];

    public readonly DOMXPath $xpath;

    private DOMDocument $dom;

    public function __construct(string $html, public readonly string $baseUrl)
    {
        $this->dom = new DOMDocument;
        $prev = libxml_use_internal_errors(true);
        if (! preg_match('/<meta[^>]+charset/i', $html)) {
            $html = '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">'.$html;
        }
        $this->dom->loadHTML($html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $this->xpath = new DOMXPath($this->dom);
    }

    public function title(): ?string
    {
        return $this->clean($this->xpath->evaluate('string(//title)'));
    }

    public function meta(string $nameOrProperty): ?string
    {
        $q = sprintf('string(//meta[@property="%1$s" or @name="%1$s"]/@content)', $nameOrProperty);

        return $this->clean($this->xpath->evaluate($q));
    }

    /** @return list<string> */
    public function emails(): array
    {
        $found = [];
        foreach ($this->xpath->query('//a[starts-with(translate(@href,"MAILTO","mailto"),"mailto:")]/@href') as $attr) {
            $email = strtolower(trim(explode('?', substr($attr->nodeValue, 7))[0]));
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $found[] = $email;
            }
        }

        return array_values(array_unique($found));
    }

    /**
     * Emails hidden by Cloudflare's "email protection" (data-cfemail / #hex links): XOR-decoded.
     *
     * @return list<string>
     */
    public function protectedEmails(): array
    {
        $hex = [];
        foreach ($this->xpath->query('//*[@data-cfemail]/@data-cfemail') as $attr) {
            $hex[] = $attr->nodeValue;
        }
        foreach ($this->xpath->query('//a[contains(@href,"/cdn-cgi/l/email-protection#")]/@href') as $attr) {
            $hex[] = substr($attr->nodeValue, strpos($attr->nodeValue, '#') + 1);
        }

        $found = [];
        foreach ($hex as $h) {
            if (! preg_match('/^(?:[0-9a-f]{2}){2,}$/i', $h)) {
                continue;
            }
            $key = hexdec(substr($h, 0, 2));
            $email = '';
            for ($i = 2; $i < strlen($h); $i += 2) {
                $email .= chr(hexdec(substr($h, $i, 2)) ^ $key);
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $found[] = strtolower($email);
            }
        }

        return array_values(array_unique($found));
    }

    /** @return list<array{url: string, text: string}> absolute http(s) links with their text */
    public function links(): array
    {
        $out = [];
        foreach ($this->xpath->query('//a[@href]') as $a) {
            $href = trim($a->getAttribute('href'));
            if ($href === '' || preg_match('/^(#|mailto:|tel:|javascript:|data:)/i', $href)) {
                continue;
            }
            $url = $this->absolute($href);
            if (! $url || ! preg_match('#^https?://#i', $url)) {
                continue;
            }
            $text = $this->clean($a->textContent) ?? $this->clean($a->getAttribute('title')) ?? '';
            $out[] = ['url' => $url, 'text' => mb_substr($text, 0, 120)];
        }

        return $out;
    }

    /** Visible text, one line per text node (scripts, styles and hidden templates removed). */
    public function text(): string
    {
        $lines = [];
        $q = '//body//text()[not(ancestor::script) and not(ancestor::style) and not(ancestor::noscript) and not(ancestor::template) and not(ancestor::svg)]';
        foreach ($this->xpath->query($q) as $node) {
            $line = trim(preg_replace('/\s+/u', ' ', $node->nodeValue));
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }

    /** Raw markup (for technology fingerprints in script/link tags). */
    public function html(): string
    {
        return (string) $this->dom->saveHTML();
    }

    /** @return list<string> */
    public function phones(): array
    {
        $found = [];
        foreach ($this->xpath->query('//a[starts-with(@href,"tel:")]/@href') as $attr) {
            $found[] = trim(rawurldecode(substr($attr->nodeValue, 4)));
        }

        return array_values(array_unique(array_filter($found)));
    }

    /** @return list<array<string, mixed>> every JSON-LD node (flattening @graph and arrays) */
    public function jsonLd(): array
    {
        $nodes = [];
        foreach ($this->xpath->query('//script[@type="application/ld+json"]') as $script) {
            $data = json_decode(trim($script->textContent), true);
            if (is_array($data)) {
                $this->collect($data, $nodes);
            }
        }

        return $nodes;
    }

    /** @return list<array<string, mixed>> JSON-LD nodes that describe a business */
    public function organizations(): array
    {
        return array_values(array_filter($this->jsonLd(), function (array $n) {
            $types = array_map('strtolower', (array) ($n['@type'] ?? []));

            return (bool) array_intersect($types, self::ORG_TYPES) && ! empty($n['name']);
        }));
    }

    /** Value of an XPath expression relative to a node (attribute or text). */
    public function value(string $expr, ?DOMNode $context = null): ?string
    {
        $result = $this->xpath->evaluate($expr, $context);
        if ($result instanceof \DOMNodeList) {
            $result = $result->length ? $result->item(0)->nodeValue : '';
        }

        return $this->clean((string) $result);
    }

    /** @return iterable<DOMNode> */
    public function nodes(string $expr, ?DOMNode $context = null): iterable
    {
        return $this->xpath->query($expr, $context) ?: [];
    }

    public function absolute(?string $url): ?string
    {
        return $url ? SafeHttpClient::resolveUrl($this->baseUrl, $url) : null;
    }

    private function collect(array $data, array &$nodes): void
    {
        if (array_is_list($data)) {
            foreach ($data as $item) {
                if (is_array($item)) {
                    $this->collect($item, $nodes);
                }
            }

            return;
        }
        if (isset($data['@graph']) && is_array($data['@graph'])) {
            $this->collect($data['@graph'], $nodes);
        }
        if (isset($data['itemListElement']) && is_array($data['itemListElement'])) {
            foreach ($data['itemListElement'] as $el) {
                if (is_array($el)) {
                    $this->collect(isset($el['item']) && is_array($el['item']) ? $el['item'] : $el, $nodes);
                }
            }
        }
        if (isset($data['@type'])) {
            $nodes[] = $data;
        }
    }

    private function clean(?string $s): ?string
    {
        $s = trim(preg_replace('/\s+/u', ' ', html_entity_decode((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8')));

        return $s === '' ? null : $s;
    }
}
