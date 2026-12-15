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
    }

    public function boot(): void
    {
        //
    }
}
