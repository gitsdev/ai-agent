<?php

namespace App\Services\Crawler;

use Carbon\CarbonInterface;
use RuntimeException;

/** The domain may not be requested yet; retry at $retryAt (not counted as a failure). */
class ThrottledException extends RuntimeException
{
    public function __construct(public readonly CarbonInterface $retryAt, string $message = 'Domain is throttled')
    {
        parent::__construct($message);
    }
}
