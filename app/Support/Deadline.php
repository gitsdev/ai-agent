<?php

namespace App\Support;

/**
 * Time budget for bounded work on shared hosting (PLAN §1 "tick" pattern).
 */
final class Deadline
{
    private float $endsAt;

    public function __construct(float $seconds)
    {
        $this->endsAt = microtime(true) + $seconds;
    }

    public static function seconds(float $seconds): self
    {
        return new self($seconds);
    }

    public function expired(): bool
    {
        return microtime(true) >= $this->endsAt;
    }

    public function remaining(): float
    {
        return max(0.0, $this->endsAt - microtime(true));
    }
}
