<?php

namespace Tests\Unit;

use App\Services\Leads\Normalizer;
use Tests\TestCase;

class NormalizerTest extends TestCase
{
    private Normalizer $n;

    protected function setUp(): void
    {
        parent::setUp();
        $this->n = new Normalizer;
    }

    public function test_company_names_drop_legal_forms_accents_and_punctuation(): void
    {
        $this->assertSame('acme trading', $this->n->companyName('ACME Trading Ltd.'));
        $this->assertSame('acme trading', $this->n->companyName('Acme Trading Limited'));
        $this->assertSame('cafe muller', $this->n->companyName('Café Müller GmbH'));
        $this->assertSame('smith and sons', $this->n->companyName('The Smith & Sons Co'));
        $this->assertSame('ltd', $this->n->companyName('Ltd')); // never strip to empty
    }

    public function test_registrable_domain_handles_multi_part_suffixes_and_subdomains(): void
    {
        $this->assertSame('example.co.uk', $this->n->domain('https://shop.example.co.uk/menu?x=1'));
        $this->assertSame('example.com', $this->n->domain('www.example.com'));
        $this->assertSame('example.com.sg', $this->n->domain('http://WWW.Example.com.sg'));
    }

    public function test_social_and_shared_platform_domains(): void
    {
        $this->assertNull($this->n->domain('https://www.facebook.com/myrestaurant'));
        $this->assertNull($this->n->domain('https://linktr.ee/someone'));
        $this->assertSame('joes-diner.wixsite.com', $this->n->domain('https://joes-diner.wixsite.com/home'));
        $this->assertNull($this->n->domain('http://192.168.1.10/'));
        $this->assertNull($this->n->domain('not a url'));
    }

    public function test_phone_numbers_are_normalized_to_e164(): void
    {
        $this->assertSame('+442079460000', $this->n->phone('020 7946 0000', 'GB'));
        $this->assertSame('+6562221234', $this->n->phone('6222 1234', 'SG'));
        $this->assertNull($this->n->phone('12', 'GB'));
    }

    public function test_person_names_and_emails(): void
    {
        $this->assertSame('jose garcia', $this->n->personName('Dr. José  García'));
        $this->assertSame('info@example.com', $this->n->email(' mailto:Info@Example.com '));
        $this->assertNull($this->n->email('not-an-email'));
    }
}
