<?php

namespace Tests\Feature\Leads;

use App\Enums\ContactRole;
use App\Enums\EmailClassification;
use App\Enums\ImportStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Models\ContactEmail;
use App\Models\User;
use App\Services\Imports\CsvImportService;
use App\Services\Leads\LeadListService;
use App\Support\Deadline;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Tests\TestCase;

class CsvImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(ReferenceDataSeeder::class);
        $this->user = User::factory()->create();
    }

    private function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('leads.csv', $content);
    }

    public function test_full_import_dedupes_and_links_contacts_emails_and_list(): void
    {
        $svc = app(CsvImportService::class);
        $list = app(LeadListService::class)->create(['name' => 'UK agencies'], ['country_code' => 'GB', 'target_roles' => ['owner']], $this->user->id);

        $import = $svc->stage($this->csv(
            "Company Name,Website,Country,City,Contact Name,Job Title,Email,Category\n".
            "Acme Digital Ltd,https://acme.co.uk,UK,London,Jane Smith,Founder,jane@acme.co.uk,Digital Agencies\n".
            "ACME Digital,www.acme.co.uk,United Kingdom,London,Tom Brown,Operations Manager,tom@acme.co.uk,Digital Agencies\n".
            "Blue Fish Studio,bluefish.com,GB,Leeds,,,hello@bluefish.com,\n".
            "No Country Inc,nocountry.com,Atlantis,,,,,\n"
        ), $this->user->id);

        $this->assertSame(4, $import->total_rows);
        $mapping = $svc->guessMapping($import->headers);
        $this->assertSame(0, $mapping['company.name']);
        $this->assertSame(6, $mapping['contact.email']);

        $svc->configure($import, $mapping, ['lead_list_id' => $list->id, 'email_classification' => 'published']);
        $svc->processChunk($import, Deadline::seconds(30));
        $import->refresh();

        $this->assertSame(ImportStatus::Completed, $import->status);
        $this->assertSame(2, $import->companies_created);
        $this->assertSame(1, $import->companies_matched);
        $this->assertSame(1, $import->failed_rows);
        $this->assertSame(5, $import->errors[0]['row']);
        $this->assertSame(2, Company::count());
        $this->assertSame(2, Contact::count());
        $this->assertSame(ContactRole::Founder, Contact::where('full_name', 'Jane Smith')->first()->contact_role);
        $this->assertSame(3, ContactEmail::where('classification', EmailClassification::Published)->count());
        $this->assertCount(2, $list->companies()->get());
        $this->assertNotNull(Company::where('primary_domain', 'acme.co.uk')->first()->business_category_id);
        Storage::disk('local')->assertMissing($import->stored_path);
    }

    public function test_chunks_resume_where_they_stopped(): void
    {
        $svc = app(CsvImportService::class);
        $rows = "name,country\n";
        for ($i = 1; $i <= 7; $i++) {
            $rows .= "Company {$i},GB\n";
        }
        $import = $svc->stage($this->csv($rows), $this->user->id);
        $svc->configure($import, $svc->guessMapping($import->headers), []);

        $svc->processChunk($import, Deadline::seconds(30), maxRows: 3);
        $this->assertSame(3, $import->fresh()->processed_rows);
        $this->assertSame(ImportStatus::Processing, $import->fresh()->status);

        $svc->processChunk($import->fresh(), Deadline::seconds(30), maxRows: 3);
        $svc->processChunk($import->fresh(), Deadline::seconds(30), maxRows: 3);
        $this->assertSame(ImportStatus::Completed, $import->fresh()->status);
        $this->assertSame(7, Company::count());
    }

    public function test_locked_import_is_not_processed_twice(): void
    {
        $svc = app(CsvImportService::class);
        $import = $svc->stage($this->csv("name,country\nA,GB\n"), $this->user->id);
        $svc->configure($import, $svc->guessMapping($import->headers), []);
        $import->update(['locked_until' => now()->addMinute()]);

        $this->assertSame(0, $svc->processChunk($import, Deadline::seconds(5)));
    }

    public function test_configure_rejects_verified_classification_and_missing_country(): void
    {
        $svc = app(CsvImportService::class);
        $import = $svc->stage($this->csv("name,city\nA,London\n"), $this->user->id);

        $this->expectException(RuntimeException::class);
        $svc->configure($import, $svc->guessMapping($import->headers), ['email_classification' => 'published']);
    }
}
