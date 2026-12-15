<?php

namespace App\Services\Leads;

use App\Enums\ContactRole;
use App\Models\Company;
use App\Models\Contact;
use App\Support\Settings;

/**
 * Contact relevance and the primary contact (PRD §6.1, §6.4).
 * relevance = role weight for the promoted service × confidence factor (0.6–1.0).
 * The primary contact is the highest-priority decision-maker (owner first), ties broken by relevance,
 * then by having a usable email. If no owner is found the company is flagged owner_identified = false
 * and lower priorities are used.
 */
class ContactRanker
{
    public function service(): string
    {
        $service = (string) Settings::get('relevance.service');

        return isset(config('guild.relevance.matrix')[$service]) ? $service : 'general';
    }

    public function score(Contact $contact, ?string $service = null): int
    {
        $weights = config('guild.relevance.matrix.'.($service ?? $this->service()), []);
        $weight = (int) ($weights[$contact->contact_role->value] ?? 20);
        $confidence = max(0, min(100, $contact->confidence ?? 60));

        return (int) round($weight * (0.6 + 0.4 * $confidence / 100));
    }

    public function refresh(Company $company): void
    {
        $service = $this->service();
        $contacts = Contact::where('company_id', $company->id)
            ->withCount(['emails as good_emails_count' => fn ($q) => $q->whereIn('classification', ['published', 'verified'])])
            ->get();

        foreach ($contacts as $c) {
            $c->relevance_score = $this->score($c, $service);
        }

        $primary = $contacts->filter(fn (Contact $c) => $c->contact_role !== ContactRole::Other)
            ->sort(fn (Contact $a, Contact $b) => [$a->priority, -$a->relevance_score, -min(1, $a->good_emails_count), $a->id]
                <=> [$b->priority, -$b->relevance_score, -min(1, $b->good_emails_count), $b->id])
            ->first();

        foreach ($contacts as $c) {
            $c->is_primary = $primary !== null && $c->is($primary);
            if ($c->isDirty(['relevance_score', 'is_primary'])) {
                Contact::whereKey($c->id)->update(['relevance_score' => $c->relevance_score, 'is_primary' => $c->is_primary]);
            }
        }

        $owner = $contacts->contains(fn (Contact $c) => $c->contact_role === ContactRole::Owner);
        if ($company->owner_identified !== $owner) {
            $company->forceFill(['owner_identified' => $owner])->saveQuietly();
        }
    }
}
