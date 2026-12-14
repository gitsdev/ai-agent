<?php

namespace App\Services\Crawler;

use App\Models\CrawlDomain;
use Illuminate\Support\Facades\DB;

/**
 * Politeness: at most one request per domain per delay window, and a daily page cap.
 * The slot is taken with one atomic UPDATE, so concurrent workers cannot both win it.
 */
class DomainThrottle
{
    /** @throws ThrottledException */
    public function acquire(string $host, float $delaySeconds, ?int $dailyCap = null): void
    {
        $host = strtolower($host);
        $now = now();
        DB::table('crawl_domains')->insertOrIgnore(['domain' => $host, 'created_at' => $now, 'updated_at' => $now]);

        $today = $now->toDateString();
        $taken = DB::table('crawl_domains')
            ->where('domain', $host)
            ->where(fn ($q) => $q->whereNull('next_allowed_at')->orWhere('next_allowed_at', '<=', $now))
            ->when($dailyCap, fn ($q) => $q->where(fn ($w) => $w
                ->whereNull('pages_date')->orWhere('pages_date', '<>', $today)->orWhere('pages_today', '<', $dailyCap)))
            ->update([
                'next_allowed_at' => $now->copy()->addMilliseconds((int) round(max(0.0, $delaySeconds) * 1000)),
                'pages_today' => DB::raw("CASE WHEN pages_date = '{$today}' THEN pages_today + 1 ELSE 1 END"),
                'pages_date' => $today,
                'updated_at' => $now,
            ]);

        if ($taken === 1) {
            return;
        }

        $row = CrawlDomain::where('domain', $host)->first();
        if ($dailyCap && $row && $row->pages_date?->toDateString() === $today && $row->pages_today >= $dailyCap) {
            throw new ThrottledException($now->copy()->addDay()->startOfDay(), "Daily page limit reached for {$host}.");
        }

        throw new ThrottledException($row?->next_allowed_at ?? $now->copy()->addSeconds((int) ceil($delaySeconds)));
    }
}
