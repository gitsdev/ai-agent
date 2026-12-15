<?php

namespace App\Providers;

use App\Services\Crawler\CurlTransport;
use App\Services\Crawler\HttpTransport;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(HttpTransport::class, CurlTransport::class);
        $this->app->bind(\App\Services\Enrichment\PersonExtractor::class, \App\Services\Enrichment\RulePersonExtractor::class);
    }

    public function boot(): void
    {
        //
    }
}
