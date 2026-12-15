<?php

namespace App\Services\Crawler;

use RuntimeException;

/** The URL is not allowed to be fetched (SSRF guard, scheme, port or policy). */
class BlockedUrlException extends RuntimeException {}
