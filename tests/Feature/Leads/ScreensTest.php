<?php

namespace Tests\Feature\Leads;

use App\Enums\LeadListStatus;
use App\Enums\PermissionStatus;
use App\Enums\Role;
use App\Livewire\Companies;
use App\Livewire\Imports;
use App\Livewire\LeadLists;
use App\Livewire\Sources;
use App\Models\Company;
use App\Models\CsvImport;
use App\Models\DataSource;
use App\Models\LeadList;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

class ScreensTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $researcher;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed([RolesAndPermissionsSeeder::class, ReferenceDataSeeder::class]);
        $this->admin = User::factory()->create()->assignRole(Role::Admin->value);
        $this->researcher = User::factory()->create()->assignRole(Role::Researcher->value);
    }

    public function test_pages_render_for_admin(): void
    {
        $list = LeadList::factory()->create();
        $list->criteria()->create(['country_code' => 'GB', 'target_roles' => ['owner']]);
        $company = Company::factory()->create();

        $this->actingAs($this->admin);
        foreach (['/dashboard', '/lead-lists', '/lead-lists/create', "/lead-lists/{$list->id}", "/lead-lists/{$list->id}/edit",
            '/companies', '/companies/create', "/companies/{$company->id}", "/companies/{$company->id}/edit",
            '/contacts', '/imports', '/imports/create', '/sources'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_researcher_cannot_manage_sources_and_guests_are_redirected(): void
    {
        $this->actingAs($this->researcher)->get('/sources')->assertForbidden();
        $this->actingAs($this->researcher)->get('/lead-lists')->assertOk();
        auth()->logout();
        $this->get('/companies')->assertRedirect('/login');
    }

    public function test_users_without_a_role_are_forbidden(): void
    {
        $this->actingAs(User::factory()->create())->get('/lead-lists')->assertForbidden();
    }

    public function test_create_lead_list_through_the_form(): void
    {
        Livewire::actingAs($this->researcher)
            ->test(LeadLists\Edit::class)
            ->set('form.name', 'Singapore Restaurant Owners')
            ->set('form.country_code', 'SG')
            ->set('form.target_roles', ['operations', 'owner'])
            ->set('form.keywords', 'halal,  fine dining')
            ->call('save')
            ->assertHasNoErrors();

        $list = LeadList::firstOrFail();
        $this->assertSame(LeadListStatus::Draft, $list->status);
        $this->assertSame(['owner', 'operations'], $list->criteria->target_roles);
        $this->assertSame(['halal', 'fine dining'], $list->criteria->keywords);
    }

    public function test_lead_list_form_validates(): void
    {
        Livewire::actingAs($this->researcher)
            ->test(LeadLists\Edit::class)
            ->set('form.target_roles', [])
            ->call('save')
            ->assertHasErrors(['form.name', 'form.country_code', 'form.target_roles']);
    }

    public function test_manual_company_entry_opens_existing_record_for_duplicates(): void
    {
        $existing = Company::factory()->create(['primary_domain' => 'acme.com', 'website' => 'https://acme.com']);

        Livewire::actingAs($this->researcher)
            ->test(Companies\Edit::class)
            ->set('data.name', 'Acme Something Else')
            ->set('data.country_code', 'GB')
            ->set('data.website', 'https://www.acme.com/contact')
            ->call('save')
            ->assertRedirect(route('companies.show', $existing));

        $this->assertSame(1, Company::count());
    }

    public function test_social_page_is_rejected_as_website(): void
    {
        Livewire::actingAs($this->researcher)
            ->test(Companies\Edit::class)
            ->set('data.name', 'Joe Diner')
            ->set('data.country_code', 'GB')
            ->set('data.website', 'https://facebook.com/joesdiner')
            ->call('save')
            ->assertHasErrors('data.website');
    }

    public function test_source_approval_requires_terms_and_blocks_linkedin(): void
    {
        $source = DataSource::create(['name' => 'Some directory', 'domain' => 'dir.example.org', 'type' => 'directory']);

        Livewire::actingAs($this->admin)->test(Sources\Index::class)
            ->call('review', $source->id, 'approved');
        $this->assertSame(PermissionStatus::Pending, $source->fresh()->permission_status);

        $source->update(['terms_url' => 'https://dir.example.org/terms']);
        Livewire::actingAs($this->admin)->test(Sources\Index::class)
            ->call('toggle', $source->id)
            ->call('review', $source->id, 'approved')
            ->call('toggle', $source->id);
        $this->assertTrue($source->fresh()->isUsable());

        Livewire::actingAs($this->admin)->test(Sources\Index::class)
            ->call('create')
            ->set('form.name', 'LinkedIn')
            ->set('form.domain', 'linkedin.com')
            ->call('save')
            ->assertHasErrors('form.domain');
    }

    public function test_csv_upload_mapping_and_progress_screens(): void
    {
        Storage::fake('local');
        $file = UploadedFile::fake()->createWithContent('agencies.csv', "Company,Website,Country\nPixel Co,pixel.co.uk,GB\nByte Ltd,byte.ae,UAE\n");

        $component = Livewire::actingAs($this->researcher)->test(Imports\Create::class)
            ->set('file', $file)
            ->call('upload')
            ->assertHasNoErrors()
            ->call('start')
            ->assertHasErrors('confirmLawful')
            ->set('confirmLawful', true)
            ->call('start');

        $import = CsvImport::firstOrFail();
        $component->assertRedirect(route('imports.show', $import));

        Livewire::actingAs($this->researcher)->test(Imports\Show::class, ['import' => $import])
            ->call('processChunk')
            ->assertSee('Completed');

        $this->assertSame(['GB', 'AE'], Company::orderBy('id')->pluck('country_code')->all());
    }
}
