<?php

namespace App\Services\Imports;

use App\Services\Enrichment\EnrichmentRunner;
use App\Services\Leads\ContactRanker;
use App\Enums\EmailClassification;
use App\Enums\ExtractionMethod;
use App\Enums\ImportStatus;
use App\Models\BusinessCategory;
use App\Models\Country;
use App\Models\CsvImport;
use App\Models\DataSource;
use App\Models\Industry;
use App\Models\LeadList;
use App\Services\Audit\ActivityLogger;
use App\Services\Leads\CompanyResolver;
use App\Services\Leads\ContactResolver;
use App\Services\Leads\EmailService;
use App\Services\Leads\LeadListService;
use App\Services\Leads\ProvenanceContext;
use App\Support\Deadline;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Csv\Reader;
use League\Csv\Statement;
use RuntimeException;
use Throwable;

/**
 * CSV import (PRD §4.1, Phase 1). Uploads are parsed in bounded chunks so that no
 * request or cron run approaches the shared-hosting execution limit.
 */
class CsvImportService
{
    public const MAX_ROWS = 20000;

    public const MAX_ERRORS_KEPT = 100;

    /** Target field => header synonyms used to pre-fill the column mapping. */
    public const FIELDS = [
        'company.name' => ['company', 'company name', 'business', 'business name', 'name', 'organisation', 'organization'],
        'company.registered_name' => ['registered name', 'legal name'],
        'company.website' => ['website', 'url', 'web', 'site', 'domain', 'company website'],
        'company.country' => ['country', 'country code'],
        'company.region' => ['region', 'state', 'province', 'county', 'emirate'],
        'company.city' => ['city', 'town', 'locality'],
        'company.address' => ['address', 'street', 'street address', 'full address'],
        'company.postal_code' => ['postcode', 'post code', 'postal code', 'zip', 'zip code'],
        'company.phone' => ['phone', 'telephone', 'company phone', 'business phone', 'tel'],
        'company.general_email' => ['company email', 'general email', 'business email', 'info email'],
        'company.industry' => ['industry', 'sector'],
        'company.category' => ['category', 'business category', 'type'],
        'company.description' => ['description', 'about', 'notes'],
        'company.linkedin_url' => ['company linkedin', 'linkedin company'],
        'contact.full_name' => ['contact', 'contact name', 'full name', 'person'],
        'contact.first_name' => ['first name', 'firstname', 'given name'],
        'contact.last_name' => ['last name', 'lastname', 'surname', 'family name'],
        'contact.job_title' => ['title', 'job title', 'position', 'designation', 'role'],
        'contact.email' => ['email', 'contact email', 'email address', 'e-mail'],
        'contact.phone' => ['contact phone', 'mobile', 'direct phone'],
        'contact.linkedin_url' => ['linkedin', 'linkedin url', 'linkedin profile'],
    ];

    /** @var array<string, int|null> */
    private array $industryCache = [];

    /** @var array<string, array{0:int,1:int}|null> */
    private array $categoryCache = [];

    public function __construct(
        private readonly CompanyResolver $companies,
        private readonly ContactResolver $contacts,
        private readonly EmailService $emails,
        private readonly LeadListService $lists,
        private readonly ActivityLogger $audit,
    ) {}

    /** Store the upload, read its header and count rows. */
    public function stage(UploadedFile $file, int $userId): CsvImport
    {
        $path = $file->storeAs('imports', Str::uuid().'.csv', 'local');
        $reader = $this->reader(Storage::disk('local')->path($path));

        $headers = [];
        foreach ($reader->first() as $i => $h) {
            $h = trim($this->utf8((string) $h));
            $headers[] = $h !== '' ? $h : 'Column '.($i + 1);
        }
        $total = max(0, $reader->count() - 1);

        if ($total === 0 || $total > self::MAX_ROWS) {
            Storage::disk('local')->delete($path);
            throw new RuntimeException($total === 0
                ? 'The file has no data rows.'
                : 'The file has '.number_format($total).' rows; the maximum is '.number_format(self::MAX_ROWS).'.');
        }

        return CsvImport::create([
            'user_id' => $userId,
            'data_source_id' => DataSource::system(DataSource::CSV_IMPORT)->id,
            'original_filename' => Str::limit($file->getClientOriginalName(), 250, ''),
            'stored_path' => $path,
            'headers' => $headers,
            'total_rows' => $total,
            'status' => ImportStatus::Pending,
        ]);
    }

    /** @return array<string, int|null> field => column index guess */
    public function guessMapping(array $headers): array
    {
        $norm = array_map(fn ($h) => strtolower(trim(preg_replace('/[_\-]+/', ' ', $h))), $headers);
        $mapping = [];
        foreach (self::FIELDS as $field => $synonyms) {
            $index = null;
            foreach ($synonyms as $syn) {
                $found = array_search($syn, $norm, true);
                if ($found !== false && ! in_array($found, $mapping, true)) {
                    $index = $found;
                    break;
                }
            }
            $mapping[$field] = $index;
        }

        return $mapping;
    }

    /** Save the mapping and options; the import is then picked up by processChunk(). */
    public function configure(CsvImport $import, array $mapping, array $options): CsvImport
    {
        $mapping = array_filter($mapping, fn ($v) => $v !== null && $v !== '');
        if (! isset($mapping['company.name'])) {
            throw new RuntimeException('Map a column to "Company name".');
        }
        if (! isset($mapping['company.country']) && empty($options['default_country_code'])) {
            throw new RuntimeException('Map a country column or choose a default country.');
        }
        $classification = EmailClassification::from($options['email_classification'] ?? 'published');
        if (! in_array($classification->value, EmailClassification::manuallyAssignable(), true)) {
            throw new RuntimeException('Imported emails cannot be marked verified.');
        }

        $import->update([
            'mapping' => array_map('intval', $mapping),
            'default_country_code' => $options['default_country_code'] ?? null,
            'lead_list_id' => $options['lead_list_id'] ?? null,
            'email_classification' => $classification,
            'source_note' => $options['source_note'] ?? null,
            'status' => ImportStatus::Processing,
        ]);
        $this->audit->log('csv_import.started', $import, ['rows' => $import->total_rows, 'file' => $import->original_filename]);

        return $import;
    }

    /**
     * Process rows until the deadline or the batch size is reached.
     *
     * @return int rows processed in this call
     */
    public function processChunk(CsvImport $import, Deadline $deadline, int $maxRows = 500): int
    {
        if (! $this->claim($import)) {
            return 0;
        }
        $import->refresh();
        $done = 0;

        try {
            $reader = $this->reader(Storage::disk('local')->path($import->stored_path));
            $rows = Statement::create()->offset($import->processed_rows + 1)->limit($maxRows)->process($reader);
            $list = $import->lead_list_id ? LeadList::find($import->lead_list_id) : null;

            foreach ($rows as $row) {
                if ($deadline->expired()) {
                    break;
                }
                $rowNumber = $import->processed_rows + 2; // 1-based, header is row 1
                try {
                    DB::transaction(fn () => $this->importRow($import, array_values($row), $rowNumber, $list));
                } catch (Throwable $e) {
                    $import->failed_rows++;
                    $errors = $import->errors ?? [];
                    if (count($errors) < self::MAX_ERRORS_KEPT) {
                        $errors[] = ['row' => $rowNumber, 'message' => Str::limit($e->getMessage(), 200)];
                        $import->errors = $errors;
                    }
                }
                $import->processed_rows++;
                $import->save();
                $done++;
            }

            if ($import->processed_rows >= $import->total_rows) {
                $this->complete($import);
            }
        } catch (Throwable $e) {
            $import->update(['status' => ImportStatus::Failed, 'errors' => [...($import->errors ?? []), ['row' => null, 'message' => Str::limit($e->getMessage(), 200)]]]);
            report($e);
        } finally {
            $import->update(['locked_until' => null]);
        }

        return $done;
    }

    /** Import pending work across all imports until the deadline (used by cron). */
    public function tick(Deadline $deadline): int
    {
        $total = 0;
        foreach (CsvImport::where('status', ImportStatus::Processing)->orderBy('id')->get() as $import) {
            if ($deadline->expired()) {
                break;
            }
            $total += $this->processChunk($import, $deadline);
        }

        return $total;
    }

    private function importRow(CsvImport $import, array $row, int $rowNumber, ?LeadList $list): void
    {
        $get = function (string $field) use ($import, $row): ?string {
            $i = $import->mapping[$field] ?? null;
            if ($i === null || ! array_key_exists($i, $row)) {
                return null;
            }
            $v = trim($this->utf8((string) $row[$i]));

            return $v === '' ? null : $v;
        };

        $country = Country::resolve($get('company.country')) ?? $import->default_country_code;
        if (! $country) {
            throw new RuntimeException('Unknown or missing country.');
        }
        [$industryId, $categoryId] = $this->taxonomy($get('company.industry'), $get('company.category'));

        $ctx = new ProvenanceContext(
            method: ExtractionMethod::Csv,
            dataSourceId: $import->data_source_id,
            sourceUrl: Str::limit('csv://'.$import->original_filename.'#row='.$rowNumber, 490, ''),
            userId: $import->user_id,
        );

        [$company, $created] = $this->companies->resolve([
            'name' => $get('company.name'),
            'registered_name' => $get('company.registered_name'),
            'website' => $get('company.website'),
            'country_code' => $country,
            'region' => $get('company.region'),
            'city' => $get('company.city'),
            'address' => $get('company.address'),
            'postal_code' => $get('company.postal_code'),
            'phone' => $get('company.phone'),
            'general_email' => $get('company.general_email'),
            'industry_id' => $industryId,
            'business_category_id' => $categoryId,
            'description' => $get('company.description'),
            'linkedin_url' => $get('company.linkedin_url'),
        ], $ctx);
        $created ? $import->companies_created++ : $import->companies_matched++;

        if ($generalEmail = $get('company.general_email')) {
            $this->emails->attach($company, null, $generalEmail, $import->email_classification, $ctx);
        }

        $name = $get('contact.full_name') ?? trim(($get('contact.first_name') ?? '').' '.($get('contact.last_name') ?? ''));
        if ($name !== '') {
            [$contact, $contactCreated] = $this->contacts->resolve($company, [
                'full_name' => $name,
                'job_title' => $get('contact.job_title'),
                'phone' => $get('contact.phone'),
                'linkedin_url' => $get('contact.linkedin_url'),
            ], $ctx);
            if ($contactCreated) {
                $import->contacts_created++;
            }
            if ($email = $get('contact.email')) {
                $this->emails->attach($company, $contact, $email, $import->email_classification, $ctx);
            }
        } elseif ($email = $get('contact.email')) {
            $this->emails->attach($company, null, $email, $import->email_classification, $ctx);
        }

        if ($list) {
            $this->lists->addCompanies($list, [$company->id], $import->user_id, 'csv');
        }
        app(ContactRanker::class)->refresh($company);
        if (config('guild.enrichment.auto_after_discovery')) {
            app(EnrichmentRunner::class)->queue($company);
        }
        app(\App\Services\AI\AiWorkflow::class)->afterCreated($company);   // no website: score from what we have
    }

    /** @return array{0: int|null, 1: int|null} */
    private function taxonomy(?string $industry, ?string $category): array
    {
        $industryId = null;
        if ($industry) {
            $key = strtolower($industry);
            $industryId = $this->industryCache[$key] ??= Industry::whereRaw('LOWER(name) = ?', [$key])->value('id');
        }
        if ($category) {
            $key = strtolower($category);
            $found = $this->categoryCache[$key] ??= (function () use ($key) {
                $c = BusinessCategory::whereRaw('LOWER(name) = ?', [$key])->first(['id', 'industry_id']);

                return $c ? [$c->id, $c->industry_id] : null;
            })();
            if ($found) {
                return [$industryId ?? $found[1], $found[0]];
            }
        }

        return [$industryId, null];
    }

    /** Atomically take the import's processing lease (prevents two runs on one file). */
    private function claim(CsvImport $import): bool
    {
        return CsvImport::whereKey($import->id)
            ->where('status', ImportStatus::Processing->value)
            ->where(fn ($q) => $q->whereNull('locked_until')->orWhere('locked_until', '<', now()))
            ->update(['locked_until' => now()->addSeconds((int) config('guild.processing.task_lease_seconds'))]) === 1;
    }

    private function complete(CsvImport $import): void
    {
        $import->update(['status' => ImportStatus::Completed, 'completed_at' => now()]);
        Storage::disk('local')->delete($import->stored_path); // do not keep personal data longer than needed
        $this->audit->log('csv_import.completed', $import, $import->only([
            'total_rows', 'companies_created', 'companies_matched', 'contacts_created', 'failed_rows',
        ]), $import->user_id);
    }

    private function reader(string $path): Reader
    {
        $reader = Reader::createFromPath($path, 'r');
        $handle = fopen($path, 'r');
        $firstLine = (string) fgets($handle);
        fclose($handle);
        $counts = [',' => substr_count($firstLine, ','), ';' => substr_count($firstLine, ';'), "\t" => substr_count($firstLine, "\t")];
        arsort($counts);
        $reader->setDelimiter((string) array_key_first($counts));

        return $reader;
    }

    private function utf8(string $value): string
    {
        $value = preg_replace('/^\xEF\xBB\xBF/', '', $value);

        return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
    }
}
