<?php

namespace App\Services\Leads;

use App\Models\Company;
use App\Models\CompanyDuplicateCandidate;
use App\Models\Contact;
use App\Services\Audit\ActivityLogger;
use Illuminate\Support\Facades\DB;

/**
 * Merges a duplicate company into the record that is kept (PRD §7.4 "Remove duplicates").
 * Contacts, emails, list memberships and provenance move across; blank fields are filled.
 */
class CompanyMerger
{
    private const FILLABLE = [
        'registered_name', 'website', 'primary_domain', 'industry_id', 'business_category_id', 'region', 'city', 'address',
        'postal_code', 'phone_e164', 'general_email', 'description', 'linkedin_url',
    ];

    public function __construct(private readonly ActivityLogger $audit) {}

    public function merge(Company $duplicate, Company $keep, ?int $userId = null): Company
    {
        if ($duplicate->is($keep)) {
            return $keep;
        }

        return DB::transaction(function () use ($duplicate, $keep, $userId) {
            // Reload full rows (callers may pass partially selected models) and lock them for the merge.
            $duplicate = Company::lockForUpdate()->findOrFail($duplicate->id);
            $keep = Company::lockForUpdate()->findOrFail($keep->id);

            // Contacts: move, or fold into an existing contact with the same name.
            foreach ($duplicate->contacts()->get() as $contact) {
                $existing = Contact::where('company_id', $keep->id)->where('normalized_name', $contact->normalized_name)->first();
                if ($existing) {
                    DB::table('contact_emails')->where('contact_id', $contact->id)->update(['contact_id' => $existing->id, 'company_id' => $keep->id]);
                    DB::table('data_provenance')->where('entity_type', $contact->getMorphClass())->where('entity_id', $contact->id)->update(['entity_id' => $existing->id]);
                    $contact->delete();
                } else {
                    $contact->update(['company_id' => $keep->id]);
                }
            }
            DB::table('contact_emails')->where('company_id', $duplicate->id)->update(['company_id' => $keep->id]);

            // List memberships: keep the existing membership on conflicts.
            $keepLists = DB::table('lead_list_companies')->where('company_id', $keep->id)->pluck('lead_list_id')->all();
            DB::table('lead_list_companies')->where('company_id', $duplicate->id)->whereIn('lead_list_id', $keepLists)->delete();
            DB::table('lead_list_companies')->where('company_id', $duplicate->id)->update(['company_id' => $keep->id]);

            DB::table('data_provenance')->where('entity_type', $duplicate->getMorphClass())->where('entity_id', $duplicate->id)->update(['entity_id' => $keep->id]);
            DB::table('discovery_results')->where('company_id', $duplicate->id)->update(['company_id' => $keep->id]);

            $fill = [];
            foreach (self::FILLABLE as $field) {
                if (blank($keep->{$field}) && filled($duplicate->{$field})) {
                    $fill[$field] = $duplicate->{$field};
                }
            }

            CompanyDuplicateCandidate::where('company_id', $duplicate->id)->orWhere('duplicate_of_id', $duplicate->id)->delete();
            $snapshot = $duplicate->only(['id', 'name', 'primary_domain', 'city']);
            $duplicate->delete();   // frees its unique domain before we copy it

            if ($fill) {
                $keep->fill($fill)->save();
            }
            $this->audit->log('company.merged', $keep, ['merged' => $snapshot, 'filled' => array_keys($fill)], $userId);

            return $keep->refresh();
        });
    }

    public function dismiss(CompanyDuplicateCandidate $candidate, ?int $userId = null): void
    {
        $candidate->update(['status' => 'dismissed', 'resolved_by' => $userId, 'resolved_at' => now()]);
        $this->audit->log('company.duplicate_dismissed', $candidate->company, ['duplicate_of' => $candidate->duplicate_of_id], $userId);
    }
}
