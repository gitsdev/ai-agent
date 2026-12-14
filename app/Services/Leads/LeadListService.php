<?php

namespace App\Services\Leads;

use App\Enums\LeadListStatus;
use App\Enums\MembershipStatus;
use App\Models\LeadList;
use App\Services\Audit\ActivityLogger;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Lead list lifecycle and membership (PRD §3, §7.4).
 */
class LeadListService
{
    /** Allowed status transitions. */
    private const TRANSITIONS = [
        'draft' => ['active'],
        'active' => ['paused', 'completed'],
        'paused' => ['active', 'completed'],
        'completed' => ['active'],
    ];

    public function __construct(private readonly ActivityLogger $audit) {}

    /** @param array<string,mixed> $list  @param array<string,mixed> $criteria */
    public function create(array $list, array $criteria, int $ownerId): LeadList
    {
        return DB::transaction(function () use ($list, $criteria, $ownerId) {
            $model = LeadList::create($list + ['owner_id' => $ownerId, 'status' => LeadListStatus::Draft]);
            $model->criteria()->create($criteria);
            $this->audit->log('lead_list.created', $model, ['name' => $model->name]);

            return $model;
        });
    }

    public function update(LeadList $model, array $list, array $criteria): LeadList
    {
        return DB::transaction(function () use ($model, $list, $criteria) {
            $model->update($list);
            $model->criteria()->updateOrCreate(['lead_list_id' => $model->id], $criteria);
            $this->audit->log('lead_list.updated', $model, ['changes' => array_keys($model->getChanges())]);

            return $model->refresh();
        });
    }

    /** Copies name and criteria (not companies); the copy starts as a draft. */
    public function duplicate(LeadList $source, int $ownerId): LeadList
    {
        return DB::transaction(function () use ($source, $ownerId) {
            $copy = LeadList::create([
                'name' => $this->uniqueCopyName($source->name),
                'description' => $source->description,
                'discovery_limit' => $source->discovery_limit,
                'owner_id' => $ownerId,
                'duplicated_from_id' => $source->id,
                'status' => LeadListStatus::Draft,
            ]);
            if ($source->criteria) {
                $copy->criteria()->create($source->criteria->only([
                    'country_code', 'region', 'city', 'industry_id', 'business_category_id', 'keywords',
                    'target_roles', 'website_requirement', 'email_requirement', 'business_status_requirement',
                ]));
            }
            $this->audit->log('lead_list.duplicated', $copy, ['from' => $source->id]);

            return $copy;
        });
    }

    public function canTransition(LeadList $list, LeadListStatus $to): bool
    {
        return in_array($to->value, self::TRANSITIONS[$list->status->value] ?? [], true);
    }

    public function transition(LeadList $list, LeadListStatus $to): LeadList
    {
        if (! $this->canTransition($list, $to)) {
            throw new InvalidArgumentException("Cannot change a {$list->status->value} list to {$to->value}.");
        }
        $from = $list->status;
        $list->status = $to;
        if ($to === LeadListStatus::Active && ! $list->activated_at) {
            $list->activated_at = now();
        }
        $list->save();
        // Activating/restarting starts or resumes discovery; pausing/completing pauses/cancels it.
        app(\App\Services\Discovery\DiscoveryOrchestrator::class)->syncWithList($list, auth()->id());
        $this->audit->log('lead_list.status_changed', $list, ['from' => $from->value, 'to' => $to->value]);

        return $list;
    }

    /**
     * Add companies to a list; existing memberships are left unchanged.
     *
     * @param  array<int>  $companyIds
     * @return int number newly added
     */
    public function addCompanies(LeadList $list, array $companyIds, ?int $userId, string $via = 'manual'): int
    {
        $companyIds = array_values(array_unique(array_map('intval', $companyIds)));
        if (! $companyIds) {
            return 0;
        }
        $existing = $list->companies()->whereIn('companies.id', $companyIds)->pluck('companies.id')->all();
        $new = array_diff($companyIds, $existing);

        $now = now();
        DB::table('lead_list_companies')->insertOrIgnore(array_map(fn ($id) => [
            'lead_list_id' => $list->id,
            'company_id' => $id,
            'status' => MembershipStatus::Included->value,
            'added_by' => $userId,
            'added_via' => $via,
            'created_at' => $now,
            'updated_at' => $now,
        ], $new));

        if ($new) {
            $this->audit->log('lead_list.companies_added', $list, ['count' => count($new), 'via' => $via]);
        }

        return count($new);
    }

    /** @param array<int> $companyIds */
    public function setMembershipStatus(LeadList $list, array $companyIds, MembershipStatus $status): int
    {
        $n = DB::table('lead_list_companies')
            ->where('lead_list_id', $list->id)
            ->whereIn('company_id', $companyIds)
            ->update(['status' => $status->value, 'updated_at' => now()]);
        $this->audit->log('lead_list.membership_changed', $list, ['count' => $n, 'status' => $status->value]);

        return $n;
    }

    /** Move companies from one list to another (keeps the central company record). */
    public function moveCompanies(LeadList $from, LeadList $to, array $companyIds, ?int $userId): int
    {
        return DB::transaction(function () use ($from, $to, $companyIds, $userId) {
            $ids = $from->companies()->whereIn('companies.id', $companyIds)->pluck('companies.id')->all();
            $this->addCompanies($to, $ids, $userId, 'move');
            DB::table('lead_list_companies')->where('lead_list_id', $from->id)->whereIn('company_id', $ids)->delete();
            $this->audit->log('lead_list.companies_moved', $from, ['to' => $to->id, 'count' => count($ids)]);

            return count($ids);
        });
    }

    public function removeCompanies(LeadList $list, array $companyIds): int
    {
        $n = DB::table('lead_list_companies')->where('lead_list_id', $list->id)->whereIn('company_id', $companyIds)->delete();
        $this->audit->log('lead_list.companies_removed', $list, ['count' => $n]);

        return $n;
    }

    private function uniqueCopyName(string $name): string
    {
        $base = preg_replace('/ \(copy( \d+)?\)$/', '', $name);
        $candidate = "{$base} (copy)";
        $i = 2;
        while (LeadList::where('name', $candidate)->exists()) {
            $candidate = "{$base} (copy {$i})";
            $i++;
        }

        return $candidate;
    }
}
