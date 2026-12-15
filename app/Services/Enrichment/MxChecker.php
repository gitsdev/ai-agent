<?php

namespace App\Services\Enrichment;

use Closure;

/** Does a domain publish MX records? Required before any email is inferred for it (PLAN §4.5). */
class MxChecker
{
    /** @param  Closure(string): bool|null  $resolver  injectable for tests */
    public function __construct(private readonly ?Closure $resolver = null) {}

    public function hasMx(string $domain): bool
    {
        $domain = strtolower(trim($domain, '. '));
        if ($domain === '' || ! str_contains($domain, '.')) {
            return false;
        }
        if ($this->resolver) {
            return ($this->resolver)($domain);
        }

        return @checkdnsrr($domain.'.', 'MX');
    }
}
