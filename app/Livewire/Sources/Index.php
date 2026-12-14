<?php

namespace App\Livewire\Sources;

use App\Enums\PermissionStatus;
use App\Enums\RobotsStatus;
use App\Enums\SourceType;
use App\Models\Country;
use App\Models\DataSource;
use App\Services\Audit\ActivityLogger;
use App\Services\Discovery\AdapterRegistry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/** Source Registry (PRD §11): only approved + enabled sources are used by automated discovery. */
#[Layout('layouts.app')]
#[Title('Source registry')]
class Index extends Component
{
    public ?int $editingId = null;

    public bool $showForm = false;

    public array $form = [];

    public function mount(): void
    {
        $this->authorize('viewAny', DataSource::class);
        $this->resetForm();
    }

    private function resetForm(): void
    {
        $this->form = [
            'name' => '', 'domain' => '', 'type' => SourceType::Directory->value, 'country_code' => '', 'terms_url' => '',
            'robots_status' => RobotsStatus::NotReviewed->value, 'crawl_delay_seconds' => 10, 'max_pages_per_day' => 500,
            'review_notes' => '', 'adapter' => '', 'config' => '',
        ];
        $this->editingId = null;
    }

    public function create(): void
    {
        $this->authorize('create', DataSource::class);
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $s = DataSource::findOrFail($id);
        $this->authorize('update', $s);
        $this->editingId = $s->id;
        $this->form = [
            'name' => $s->name, 'domain' => (string) $s->domain, 'type' => $s->type->value, 'country_code' => (string) $s->country_code,
            'terms_url' => (string) $s->terms_url, 'robots_status' => $s->robots_status->value,
            'crawl_delay_seconds' => $s->crawl_delay_seconds, 'max_pages_per_day' => $s->max_pages_per_day,
            'review_notes' => (string) $s->review_notes, 'adapter' => (string) $s->adapter,
            'config' => $s->config ? json_encode($s->config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) : '',
        ];
        $this->showForm = true;
    }

    public function save(ActivityLogger $audit): void
    {
        $data = $this->validate([
            'form.name' => ['required', 'string', 'max:150'],
            'form.domain' => ['nullable', 'string', 'max:190', 'regex:/^[a-z0-9.\-]+\.[a-z]{2,}$/i'],
            'form.type' => ['required', Rule::enum(SourceType::class)],
            'form.country_code' => ['nullable', 'exists:countries,code'],
            'form.terms_url' => ['nullable', 'url', 'max:500'],
            'form.robots_status' => ['required', Rule::enum(RobotsStatus::class)],
            'form.crawl_delay_seconds' => ['required', 'integer', 'min:1', 'max:3600'],
            'form.max_pages_per_day' => ['required', 'integer', 'min:1', 'max:100000'],
            'form.review_notes' => ['nullable', 'string', 'max:2000'],
            'form.adapter' => ['nullable', Rule::in(array_keys(AdapterRegistry::options()))],
            'form.config' => ['nullable', 'string', 'max:10000', 'json'],
        ])['form'];
        $data['config'] = filled($data['config']) ? json_decode($data['config'], true) : null;
        if ($data['config'] !== null && ! is_array($data['config'])) {
            $this->addError('form.config', 'Configuration must be a JSON object.');

            return;
        }
        $data = array_map(fn ($v) => $v === '' ? null : $v, $data);
        $data['domain'] = $data['domain'] ? strtolower($data['domain']) : null;

        if (in_array(strtolower((string) $data['domain']), ['linkedin.com', 'www.linkedin.com', 'google.com', 'maps.google.com'], true)) {
            $this->addError('form.domain', 'LinkedIn and Google Maps cannot be registered as automated sources (PRD §4.2, §4.3).');

            return;
        }

        if ($this->editingId) {
            $source = DataSource::findOrFail($this->editingId);
            $this->authorize('update', $source);
            $source->fill($data);
            // Material changes require a fresh approval.
            if ($source->isDirty(['domain', 'type', 'terms_url', 'adapter', 'config']) && $source->permission_status === PermissionStatus::Approved && ! $source->is_system) {
                $source->permission_status = PermissionStatus::Pending;
                $source->is_enabled = false;
            }
            $source->save();
            $audit->log('source.updated', $source, ['changes' => array_keys($source->getChanges())]);
        } else {
            $this->authorize('create', DataSource::class);
            $source = DataSource::create($data + ['permission_status' => PermissionStatus::Pending, 'is_enabled' => false]);
            $audit->log('source.created', $source);
        }

        $this->showForm = false;
        $this->resetForm();
        session()->flash('success', "Saved \"{$source->name}\".");
    }

    public function review(int $id, string $decision, ActivityLogger $audit): void
    {
        $source = DataSource::findOrFail($id);
        $this->authorize('approve', $source);
        $status = PermissionStatus::from($decision);

        if ($status === PermissionStatus::Approved && ! $source->terms_url) {
            session()->flash('error', 'Record the terms-of-use URL before approving a source.');

            return;
        }
        if ($status === PermissionStatus::Approved && $source->robots_status === RobotsStatus::Disallowed) {
            session()->flash('error', 'robots.txt disallows crawling this source; it cannot be approved for automated use.');

            return;
        }

        $source->update([
            'permission_status' => $status,
            'is_enabled' => $status === PermissionStatus::Approved ? $source->is_enabled : false,
            'last_reviewed_at' => now(),
            'reviewed_by' => Auth::id(),
        ]);
        $audit->log('source.reviewed', $source, ['decision' => $status->value]);
    }

    public function toggle(int $id, ActivityLogger $audit): void
    {
        $source = DataSource::findOrFail($id);
        $this->authorize('update', $source);
        if (! $source->is_enabled && $source->permission_status !== PermissionStatus::Approved) {
            session()->flash('error', 'Only approved sources can be enabled.');

            return;
        }
        $source->update(['is_enabled' => ! $source->is_enabled]);
        $audit->log($source->is_enabled ? 'source.enabled' : 'source.disabled', $source);
    }

    public function delete(int $id, ActivityLogger $audit): void
    {
        $source = DataSource::findOrFail($id);
        $this->authorize('delete', $source);
        $audit->log('source.deleted', null, ['name' => $source->name, 'domain' => $source->domain]);
        $source->delete();
    }

    public function render()
    {
        return view('livewire.sources.index', [
            'sources' => DataSource::with('reviewer')->orderByDesc('is_system')->orderBy('name')->get(),
            'types' => SourceType::options(),
            'robots' => RobotsStatus::options(),
            'adapters' => AdapterRegistry::options(),
            'countries' => Country::options(),
            'reviewAge' => (int) config('guild.sources.review_max_age_days'),
        ]);
    }
}
