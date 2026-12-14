<?php

namespace App\Services\Crawler;

/**
 * Minimal robots.txt parser (RFC 9309): groups by user-agent, longest-match Allow/Disallow,
 * '*' and '$' wildcards, plus the non-standard Crawl-delay.
 */
final class RobotsTxt
{
    /** @var array<string, array{rules: list<array{0: bool, 1: string}>, delay: ?float}> */
    private array $groups = [];

    public function __construct(string $content)
    {
        $agents = [];
        $lastWasAgent = false;
        foreach (preg_split('/\r\n|\r|\n/', $content) as $line) {
            $line = trim(preg_replace('/#.*$/', '', $line));
            if ($line === '' || ! str_contains($line, ':')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $line, 2));
            $key = strtolower($key);

            if ($key === 'user-agent') {
                if (! $lastWasAgent) {
                    $agents = [];
                }
                $agents[] = strtolower($value);
                $this->groups[strtolower($value)] ??= ['rules' => [], 'delay' => null];
                $lastWasAgent = true;

                continue;
            }
            $lastWasAgent = false;
            foreach ($agents as $agent) {
                if ($key === 'allow' || $key === 'disallow') {
                    if ($value === '' && $key === 'disallow') {
                        continue; // "Disallow:" = allow everything
                    }
                    $this->groups[$agent]['rules'][] = [$key === 'allow', $value];
                } elseif ($key === 'crawl-delay' && is_numeric($value)) {
                    $this->groups[$agent]['delay'] = (float) $value;
                }
            }
        }
    }

    public function isAllowed(string $userAgent, string $path): bool
    {
        $group = $this->groupFor($userAgent);
        if (! $group) {
            return true;
        }
        $path = $path === '' ? '/' : $path;
        $best = null;
        $bestLen = -1;
        foreach ($group['rules'] as [$allow, $pattern]) {
            if ($this->matches($pattern, $path)) {
                $len = strlen($pattern);
                // Longest match wins; on a tie, Allow wins.
                if ($len > $bestLen || ($len === $bestLen && $allow)) {
                    $best = $allow;
                    $bestLen = $len;
                }
            }
        }

        return $best ?? true;
    }

    public function crawlDelay(string $userAgent): ?float
    {
        return $this->groupFor($userAgent)['delay'] ?? null;
    }

    /** @return array{rules: list<array{0: bool, 1: string}>, delay: ?float}|null */
    private function groupFor(string $userAgent): ?array
    {
        $token = strtolower(strtok($userAgent, '/ ') ?: $userAgent);
        foreach ($this->groups as $agent => $group) {
            if ($agent !== '*' && str_contains($token, $agent)) {
                return $group;
            }
        }

        return $this->groups['*'] ?? null;
    }

    private function matches(string $pattern, string $path): bool
    {
        $anchored = str_ends_with($pattern, '$');
        $pattern = rtrim($pattern, '$');
        $regex = '#^'.str_replace('\*', '.*', preg_quote($pattern, '#')).($anchored ? '$' : '').'#';

        return (bool) preg_match($regex, $path);
    }
}
