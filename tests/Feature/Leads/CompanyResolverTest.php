<?php

namespace Tests\Feature\Leads;

use App\Enums\ExtractionMethod;
use App\Models\Company;
use App\Models\DataProvenance;
use App\Services\Leads\CompanyResolver;
use App\Services\Leads\ProvenanceContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompanyResolverTest extends TestCase
{
    use RefreshDatabase;

    private CompanyResolver $resolver;

    private ProvenanceContext $ctx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
        $this->resolver = app(CompanyResolver::class);
        $this->ctx = new ProvenanceContext(ExtractionMethod::Manual);
    }

    public function test_same_domain_resolves_to_one_central_record(): void
    {
        [$a, $createdA] = $this->resolver->resolve(['name' => 'Acme Ltd', 'country_code' => 'GB', 'website' => 'https://acme.co.uk'], $this->ctx);
        [$b, $createdB] = $this->resolver->resolve(['name' => 'ACME Trading', 'country_code' => 'GB', 'website' => 'http://www.acme.co.uk/about'], $this->ctx);

        $this->assertTrue($createdA);
        $this->assertFalse($createdB);
        $this->assertTrue($a->is($b));
        $this->assertSame(1, Company::count());
    }

    public function test_phone_and_name_city_matching(): void
    {
        [$a] = $this->resolver->resolve(['name' => 'Blue Door Cafe', 'country_code' => 'GB', 'city' => 'London', 'phone' => '020 7946 0000'], $this->ctx);
        [$b] = $this->resolver->resolve(['name' => 'Different Name', 'country_code' => 'GB', 'phone' => '+44 20 7946 0000'], $this->ctx);
        [$c] = $this->resolver->resolve(['name' => 'Blue Door Café Limited', 'country_code' => 'GB', 'city' => 'london'], $this->ctx);
        [$d] = $this->resolver->resolve(['name' => 'Blue Door Cafe', 'country_code' => 'GB', 'city' => 'Manchester'], $this->ctx);

        $this->assertTrue($a->is($b));
        $this->assertTrue($a->is($c));
        $this->assertFalse($a->is($d));
    }

    public function test_same_name_different_domains_are_separate_businesses(): void
    {
        [$a] = $this->resolver->resolve(['name' => 'Pizza Express', 'country_code' => 'GB', 'city' => 'London', 'website' => 'a-pizza.com'], $this->ctx);
        [$b] = $this->resolver->resolve(['name' => 'Pizza Express', 'country_code' => 'GB', 'city' => 'London', 'website' => 'b-pizza.com'], $this->ctx);

        $this->assertFalse($a->is($b));
    }

    public function test_matches_fill_blanks_but_never_overwrite(): void
    {
        [$a] = $this->resolver->resolve(['name' => 'Acme', 'country_code' => 'GB', 'website' => 'acme.com', 'city' => 'Leeds'], $this->ctx);
        $this->resolver->resolve(['name' => 'Acme', 'country_code' => 'GB', 'website' => 'acme.com', 'city' => 'York', 'address' => '1 High St'], $this->ctx);

        $a->refresh();
        $this->assertSame('Leeds', $a->city);
        $this->assertSame('1 High St', $a->address);
    }

    public function test_provenance_is_recorded_for_each_fact(): void
    {
        [$a] = $this->resolver->resolve(['name' => 'Acme', 'country_code' => 'GB', 'website' => 'acme.com'], new ProvenanceContext(ExtractionMethod::Csv, sourceUrl: 'csv://f.csv#row=2'));

        $fields = DataProvenance::where('entity_id', $a->id)->pluck('field')->all();
        $this->assertContains('name', $fields);
        $this->assertContains('website', $fields);
        $this->assertSame('csv://f.csv#row=2', DataProvenance::first()->source_url);
        $this->assertFalse(DataProvenance::first()->is_ai_inference);
    }
}
