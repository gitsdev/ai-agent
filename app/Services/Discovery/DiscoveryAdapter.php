<?php

namespace App\Services\Discovery;

use App\Models\DataSource;
use App\Models\DiscoveryTask;
use App\Models\LeadListCriteria;

interface DiscoveryAdapter
{
    public function key(): string;

    /** Null if this source can serve the criteria, otherwise a short human-readable reason. */
    public function unsupportedReason(LeadListCriteria $criteria, DataSource $source): ?string;

    /** @return list<TaskSpec> initial tasks */
    public function seed(LeadListCriteria $criteria, DataSource $source): array;

    public function run(DiscoveryTask $task, LeadListCriteria $criteria, DataSource $source): AdapterResult;
}
