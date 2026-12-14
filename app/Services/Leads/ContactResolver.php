<?php

namespace App\Services\Leads;

use App\Enums\ContactRole;
use App\Enums\ContactStatus;
use App\Models\Company;
use App\Models\Contact;
use App\Services\Provenance\ProvenanceRecorder;
use InvalidArgumentException;

/**
 * Finds or creates a contact within a company; one company can have many contacts (PRD §6).
 * Duplicate key: company + normalized full name.
 */
class ContactResolver
{
    public function __construct(
        private readonly Normalizer $normalizer,
        private readonly ProvenanceRecorder $provenance,
    ) {}

    /** @return array{0: Contact, 1: bool} [contact, wasCreated] */
    public function resolve(Company $company, array $data, ProvenanceContext $ctx): array
    {
        $name = trim(preg_replace('/\s+/', ' ', (string) ($data['full_name'] ?? '')));
        $normalized = $this->normalizer->personName($name);
        if ($normalized === '') {
            throw new InvalidArgumentException('A contact needs a name.');
        }

        $title = trim((string) ($data['job_title'] ?? '')) ?: null;
        $role = isset($data['contact_role']) && $data['contact_role'] !== ''
            ? ContactRole::from($data['contact_role'])
            : ContactRole::fromTitle($title);

        $incoming = array_filter([
            'job_title' => $title,
            'phone_e164' => $this->normalizer->phone($data['phone'] ?? null, $company->country_code),
            'linkedin_url' => trim((string) ($data['linkedin_url'] ?? '')) ?: null,
        ]);

        $contact = Contact::where('company_id', $company->id)->where('normalized_name', $normalized)->first();

        if ($contact) {
            $filled = array_filter($incoming, fn ($v, $k) => blank($contact->{$k}), ARRAY_FILTER_USE_BOTH);
            if ($contact->contact_role === ContactRole::Other && $role !== ContactRole::Other) {
                $filled['contact_role'] = $role;
            }
            if ($filled) {
                $contact->fill($filled)->save();
                $this->provenance->recordMany($contact, $this->scalar($filled), $ctx->method, $ctx->sourceUrl, $ctx->dataSourceId, $ctx->confidence);
            }

            return [$contact, false];
        }

        $contact = Contact::create($incoming + [
            'company_id' => $company->id,
            'full_name' => $name,
            'normalized_name' => $normalized,
            'contact_role' => $role,
            'status' => ContactStatus::Identified,
            'confidence' => $ctx->confidence,
            'created_by' => $ctx->userId,
        ]);

        $this->provenance->recordMany(
            $contact,
            ['full_name' => $name, 'contact_role' => $role->value] + $incoming,
            $ctx->method, $ctx->sourceUrl, $ctx->dataSourceId, $ctx->confidence,
        );

        return [$contact, true];
    }

    private function scalar(array $values): array
    {
        return array_map(fn ($v) => $v instanceof \BackedEnum ? $v->value : $v, $values);
    }
}
