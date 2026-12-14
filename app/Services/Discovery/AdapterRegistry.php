<?php

namespace App\Services\Discovery;

use App\Services\Discovery\Adapters\CompaniesHouseAdapter;
use App\Services\Discovery\Adapters\DirectoryAdapter;
use App\Services\Discovery\Adapters\OverpassAdapter;
use App\Services\Discovery\Adapters\UserUrlAdapter;
use App\Services\Discovery\Adapters\WikidataAdapter;
use InvalidArgumentException;

class AdapterRegistry
{
    /** adapter key => class (data_sources.adapter refers to these keys) */
    public const ADAPTERS = [
        'overpass' => OverpassAdapter::class,
        'companies_house' => CompaniesHouseAdapter::class,
        'wikidata' => WikidataAdapter::class,
        'directory' => DirectoryAdapter::class,
        'user_url' => UserUrlAdapter::class,
    ];

    public function has(?string $key): bool
    {
        return $key !== null && isset(self::ADAPTERS[$key]);
    }

    public function get(string $key): DiscoveryAdapter
    {
        if (! $this->has($key)) {
            throw new InvalidArgumentException("Unknown discovery adapter [{$key}].");
        }

        return app(self::ADAPTERS[$key]);
    }

    /** @return array<string, string> key => label, for the Source Registry form */
    public static function options(): array
    {
        return [
            'directory' => 'Directory (configured selectors / JSON-LD)',
            'overpass' => 'OpenStreetMap Overpass API',
            'companies_house' => 'UK Companies House API',
            'wikidata' => 'Wikidata SPARQL',
        ];
    }
}
