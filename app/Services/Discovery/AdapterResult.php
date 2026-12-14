<?php

namespace App\Services\Discovery;

/**
 * Output of one task.
 * Each candidate is an array with CompanyResolver keys (name, country_code, website, phone, city, …) plus:
 *   email, contacts (list of [full_name, job_title, contact_role?, email?]), business_status,
 *   source_url, method (ExtractionMethod value), confidence, raw.
 */
final class AdapterResult
{
    /**
     * @param  list<array<string, mixed>>  $candidates
     * @param  list<TaskSpec>  $followUps
     */
    public function __construct(
        public readonly array $candidates = [],
        public readonly array $followUps = [],
    ) {}
}
