<?php

namespace App\Livewire\Forms;

use App\Enums\ContactRole;
use App\Enums\EmailRequirement;
use App\Enums\WebsiteRequirement;
use App\Models\LeadList;
use Illuminate\Validation\Rule;
use Livewire\Form;

/** Lead list configuration (PRD §3.1). */
class LeadListForm extends Form
{
    public string $name = '';

    public string $description = '';

    public string $country_code = '';

    public string $region = '';

    public string $city = '';

    public ?int $industry_id = null;

    public ?int $business_category_id = null;

    public string $keywords = '';

    /** One URL per line: pages the user points discovery at (PRD §4.2 "user-provided URLs"). */
    public string $source_urls = '';

    /** @var list<string> */
    public array $target_roles = ['owner', 'founder', 'executive', 'management', 'operations'];

    public string $website_requirement = 'prefer_with';

    public string $email_requirement = 'prefer_published';

    public string $business_status_requirement = 'active';

    public ?int $discovery_limit = null;

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:190'],
            'description' => ['nullable', 'string', 'max:2000'],
            'country_code' => ['required', Rule::exists('countries', 'code')->where('is_active', true)],
            'region' => ['nullable', 'string', 'max:120'],
            'city' => ['nullable', 'string', 'max:120'],
            'industry_id' => ['nullable', 'integer', 'exists:industries,id'],
            'business_category_id' => ['nullable', 'integer', Rule::exists('business_categories', 'id')
                ->when($this->industry_id, fn ($r) => $r->where('industry_id', $this->industry_id))],
            'keywords' => ['nullable', 'string', 'max:500'],
            'source_urls' => ['nullable', 'string', 'max:5000', function ($attr, $value, $fail) {
                foreach (self::splitUrls((string) $value) as $url) {
                    if (! preg_match('#^https?://#i', $url) || ! filter_var($url, FILTER_VALIDATE_URL)) {
                        $fail("\"{$url}\" is not a valid http(s) URL.");
                    } elseif (preg_match('#(^|\.)linkedin\.com$|(^|\.)google\.[a-z.]+$#i', (string) parse_url($url, PHP_URL_HOST))) {
                        $fail('LinkedIn and Google pages cannot be crawled automatically.');
                    }
                }
                if (count(self::splitUrls((string) $value)) > 50) {
                    $fail('At most 50 source URLs per list.');
                }
            }],
            'target_roles' => ['required', 'array', 'min:1'],
            'target_roles.*' => [Rule::in(ContactRole::values())],
            'website_requirement' => ['required', Rule::enum(WebsiteRequirement::class)],
            'email_requirement' => ['required', Rule::enum(EmailRequirement::class)],
            'business_status_requirement' => ['required', Rule::in(['active', 'any'])],
            'discovery_limit' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ];
    }

    public function fillFrom(LeadList $list): void
    {
        $c = $list->criteria;
        $this->name = $list->name;
        $this->description = (string) $list->description;
        $this->discovery_limit = $list->discovery_limit;
        if ($c) {
            $this->country_code = $c->country_code;
            $this->region = (string) $c->region;
            $this->city = (string) $c->city;
            $this->industry_id = $c->industry_id;
            $this->business_category_id = $c->business_category_id;
            $this->keywords = implode(', ', $c->keywords ?? []);
            $this->source_urls = implode("\n", $c->source_urls ?? []);
            $this->target_roles = $c->target_roles ?? [];
            $this->website_requirement = $c->website_requirement->value;
            $this->email_requirement = $c->email_requirement->value;
            $this->business_status_requirement = $c->business_status_requirement;
        }
    }

    /** @return array{0: array<string,mixed>, 1: array<string,mixed>} [list, criteria] */
    public function payload(): array
    {
        $this->validate();
        // Keep roles in PRD priority order regardless of click order.
        $roles = array_values(array_intersect(ContactRole::values(), $this->target_roles));
        $keywords = array_values(array_filter(array_map('trim', explode(',', $this->keywords))));

        return [
            ['name' => trim($this->name), 'description' => $this->description ?: null, 'discovery_limit' => $this->discovery_limit ?: null],
            [
                'country_code' => $this->country_code,
                'region' => $this->region ?: null,
                'city' => $this->city ?: null,
                'industry_id' => $this->industry_id ?: null,
                'business_category_id' => $this->business_category_id ?: null,
                'keywords' => $keywords ?: null,
                'source_urls' => self::splitUrls($this->source_urls) ?: null,
                'target_roles' => $roles,
                'website_requirement' => $this->website_requirement,
                'email_requirement' => $this->email_requirement,
                'business_status_requirement' => $this->business_status_requirement,
            ],
        ];
    }

    /** @return list<string> */
    public static function splitUrls(string $text): array
    {
        return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\r\n]+/', $text)))));
    }
}
