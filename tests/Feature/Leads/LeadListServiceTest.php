<?php

namespace Tests\Feature\Leads;

use App\Enums\LeadListStatus;
use App\Enums\MembershipStatus;
use App\Models\Company;
use App\Models\LeadList;
use App\Models\User;
use App\Services\Leads\LeadListService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class LeadListServiceTest extends TestCase
{
    use RefreshDatabase;

    private LeadListService $svc;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
        $this->svc = app(LeadListService::class);
        $this->user = User::factory()->create();
    }

    private function makeList(string $name = 'Singapore Restaurant Owners'): LeadList
    {
        return $this->svc->create(['name' => $name], [
            'country_code' => 'SG',
            'target_roles' => ['owner', 'founder', 'executive', 'operations'],
            'website_requirement' => 'prefer_with',
            'email_requirement' => 'prefer_published',
        ], $this->user->id);
    }

    public function test_create_duplicate_pause_and_restart(): void
    {
        $list = $this->makeList();
        $this->assertSame(LeadListStatus::Draft, $list->status);

        $copy = $this->svc->duplicate($list, $this->user->id);
        $this->assertSame('Singapore Restaurant Owners (copy)', $copy->name);
        $this->assertSame('SG', $copy->criteria->country_code);
        $this->assertSame($list->id, $copy->duplicated_from_id);
        $this->assertSame('Singapore Restaurant Owners (copy 2)', $this->svc->duplicate($list, $this->user->id)->name);

        $this->svc->transition($list, LeadListStatus::Active);
        $this->svc->transition($list, LeadListStatus::Paused);
        $this->svc->transition($list, LeadListStatus::Active);
        $this->assertSame(LeadListStatus::Active, $list->fresh()->status);
        $this->assertNotNull($list->fresh()->activated_at);
    }

    public function test_invalid_transition_is_rejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->svc->transition($this->makeList(), LeadListStatus::Paused);
    }

    public function test_company_can_belong_to_several_lists_with_one_central_record(): void
    {
        $company = Company::factory()->create();
        $a = $this->makeList('A');
        $b = $this->makeList('B');

        $this->assertSame(1, $this->svc->addCompanies($a, [$company->id], $this->user->id));
        $this->assertSame(0, $this->svc->addCompanies($a, [$company->id], $this->user->id));
        $this->svc->addCompanies($b, [$company->id], $this->user->id);

        $this->assertSame(1, Company::count());
        $this->assertCount(2, $company->leadLists);

        $this->svc->setMembershipStatus($a, [$company->id], MembershipStatus::Excluded);
        $this->assertCount(0, $a->includedCompanies()->get());
        $this->assertCount(1, $b->includedCompanies()->get());
    }

    public function test_move_companies_between_lists(): void
    {
        $companies = Company::factory()->count(3)->create();
        $a = $this->makeList('A');
        $b = $this->makeList('B');
        $this->svc->addCompanies($a, $companies->pluck('id')->all(), $this->user->id);

        $moved = $this->svc->moveCompanies($a, $b, $companies->take(2)->pluck('id')->all(), $this->user->id);

        $this->assertSame(2, $moved);
        $this->assertCount(1, $a->companies()->get());
        $this->assertCount(2, $b->companies()->get());
    }
}
