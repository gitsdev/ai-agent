<?php

namespace App\Services\Enrichment;

use RuntimeException;

/** The website cannot be analysed (no site, homepage unreachable or off-domain, source disabled). Not retried. */
class SkipEnrichmentException extends RuntimeException {}
