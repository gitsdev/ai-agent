<?php

namespace App\Services\Enrichment;

use App\Services\Crawler\HtmlExtractor;

/**
 * Finds named people and their titles on a page. The rule-based implementation runs first;
 * Phase 4 adds an AI extractor for pages the rules cannot read (PLAN §4.5).
 */
interface PersonExtractor
{
    /** @return list<array{full_name: string, job_title: ?string, confidence: int, method: string}> */
    public function extract(HtmlExtractor $html, string $url): array;
}
