<?php

namespace Tests\Feature\Leads;

use App\Enums\ContactRole;
use App\Enums\EmailClassification;
use App\Enums\ExtractionMethod;
use App\Models\Company;
use App\Models\ContactEmail;
use App\Services\Leads\ContactResolver;
use App\Services\Leads\EmailService;
use App\Services\Leads\EmailVerificationService;
use App\Services\Leads\ProvenanceContext;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use LogicException;
use Tests\TestCase;

class ContactsAndEmailsTest extends TestCase
{
    use RefreshDatabase;

    private ProvenanceContext $ctx;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
        $this->ctx = new ProvenanceContext(ExtractionMethod::Manual);
    }

    public function test_multiple_contacts_per_company_with_owner_first(): void
    {
        $company = Company::factory()->create();
        $resolver = app(ContactResolver::class);

        $resolver->resolve($company, ['full_name' => 'Ann Ops', 'job_title' => 'Operations Manager'], $this->ctx);
        $resolver->resolve($company, ['full_name' => 'Bob Boss', 'job_title' => 'Owner'], $this->ctx);
        $resolver->resolve($company, ['full_name' => 'Cat Tech', 'job_title' => 'CTO'], $this->ctx);
        [, $created] = $resolver->resolve($company, ['full_name' => 'bob  boss'], $this->ctx);

        $this->assertFalse($created, 'same person is not duplicated');
        $contacts = $company->contacts()->get();
        $this->assertCount(3, $contacts);
        $this->assertSame(ContactRole::Owner, $contacts->first()->contact_role);
        $this->assertSame(1, $contacts->first()->priority);
    }

    public function test_role_mapping_from_titles(): void
    {
        $this->assertSame(ContactRole::Founder, ContactRole::fromTitle('Co-Founder & Head Chef'));
        $this->assertSame(ContactRole::Executive, ContactRole::fromTitle('Managing Director'));
        $this->assertSame(ContactRole::Technology, ContactRole::fromTitle('IT Director'));
        $this->assertSame(ContactRole::Digital, ContactRole::fromTitle('E-commerce Manager'));
        $this->assertSame(ContactRole::Operations, ContactRole::fromTitle('Head of Operations'));
        $this->assertSame(ContactRole::Other, ContactRole::fromTitle('Chef'));
    }

    public function test_inferred_email_can_never_be_saved_as_verified_directly(): void
    {
        $company = Company::factory()->create();
        $email = app(EmailService::class)->attach($company, null, 'jane@acme.com', EmailClassification::Inferred, $this->ctx);

        $this->expectException(LogicException::class);
        $email->update(['classification' => EmailClassification::Verified]);
    }

    public function test_email_service_downgrades_verified_requests_and_only_verification_service_verifies(): void
    {
        $company = Company::factory()->create();
        $email = app(EmailService::class)->attach($company, null, 'Jane@Acme.com', EmailClassification::Verified, $this->ctx);
        $this->assertSame(EmailClassification::Published, $email->classification);
        $this->assertSame('jane@acme.com', $email->email);

        app(EmailVerificationService::class)->markVerified($email, 'manual_confirmation');
        $this->assertSame(EmailClassification::Verified, $email->fresh()->classification);
        $this->assertSame('manual_confirmation', $email->fresh()->verified_by_method);
    }

    public function test_classification_only_upgrades_and_cross_company_reuse_is_rejected(): void
    {
        $a = Company::factory()->create();
        $b = Company::factory()->create();
        $svc = app(EmailService::class);

        $svc->attach($a, null, 'x@a.com', EmailClassification::Inferred, $this->ctx);
        $svc->attach($a, null, 'x@a.com', EmailClassification::Published, $this->ctx);
        $svc->attach($a, null, 'x@a.com', EmailClassification::Unknown, $this->ctx);
        $this->assertSame(EmailClassification::Published, ContactEmail::first()->classification);

        $this->assertNull($svc->attach($b, null, 'x@a.com', EmailClassification::Published, $this->ctx));
    }
}
