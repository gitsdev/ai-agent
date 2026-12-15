<?php

namespace App\Services\Leads;

use App\Enums\ContactStatus;
use App\Enums\EmailClassification;
use App\Models\Company;
use App\Models\Contact;
use App\Models\ContactEmail;
use App\Services\Provenance\ProvenanceRecorder;

/**
 * Stores emails with their classification (PRD §6.3).
 * Never upgrades anything to "verified"; that is EmailVerificationService's job.
 */
class EmailService
{
    /** Rank used when the same address is seen again with a different classification. */
    private const RANK = ['unknown' => 0, 'inferred' => 1, 'published' => 2, 'verified' => 3];

    public function __construct(
        private readonly Normalizer $normalizer,
        private readonly ProvenanceRecorder $provenance,
    ) {}

    /**
     * @return ContactEmail|null null when the address is invalid or already belongs to another company
     */
    public function attach(Company $company, ?Contact $contact, ?string $rawEmail, EmailClassification $classification, ProvenanceContext $ctx): ?ContactEmail
    {
        $email = $this->normalizer->email($rawEmail);
        if (! $email) {
            return null;
        }
        if ($classification === EmailClassification::Verified) {
            $classification = EmailClassification::Published; // verification only via EmailVerificationService
        }

        $existing = ContactEmail::where('email', $email)->first();

        if ($existing && $existing->company_id !== $company->id) {
            return null; // the same address on two businesses is a data problem; leave for review
        }

        if ($existing) {
            $changes = [];
            if ($contact && ! $existing->contact_id) {
                $changes['contact_id'] = $contact->id;
            }
            if (self::RANK[$classification->value] > self::RANK[$existing->classification->value]
                && $existing->classification !== EmailClassification::Verified) {
                $changes['classification'] = $classification;
            }
            if ($changes) {
                $existing->fill($changes)->save();
            }
            $model = $existing;
        } else {
            $model = ContactEmail::create([
                'company_id' => $company->id,
                'contact_id' => $contact?->id,
                'email' => $email,
                'classification' => $classification,
                'source_url' => $ctx->sourceUrl,
            ]);
            $this->provenance->record($model, 'email', $email, $ctx->method, $ctx->sourceUrl, $ctx->dataSourceId, $ctx->confidence);
        }

        if ($contact && $contact->status === ContactStatus::Identified && $model->classification !== EmailClassification::Inferred) {
            $contact->update(['status' => ContactStatus::EmailFound]);
        }

        return $model;
    }
}
