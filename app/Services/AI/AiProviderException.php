<?php

namespace App\Services\AI;

use RuntimeException;

/**
 * A provider call failed. $mayHaveBeenBilled decides whether a Claude reservation is released (false)
 * or settled at its estimate (true, e.g. a timeout after the request was sent). $retryable = try again later.
 */
class AiProviderException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $mayHaveBeenBilled = false, public readonly bool $retryable = false)
    {
        parent::__construct($message);
    }
}
