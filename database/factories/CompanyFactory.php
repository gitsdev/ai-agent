<?php

namespace Database\Factories;

use App\Services\Leads\Normalizer;
use Illuminate\Database\Eloquent\Factories\Factory;

class CompanyFactory extends Factory
{
    public function definition(): array
    {
        $name = $this->faker->unique()->company();
        $n = app(Normalizer::class);
        $normalized = $n->companyName($name);

        return [
            'name' => $name,
            'normalized_name' => $normalized,
            'country_code' => 'GB',
            'city' => 'London',
            'dedupe_key' => $n->dedupeKey($normalized, 'GB', 'London'),
            'review_status' => 'pending',
        ];
    }
}
