<div @if ($analysing) wire:poll.5s="continueAnalysis" @elseif ($qualifying) wire:poll.3s="continueQualification" @endif>
    <x-slot name="header">
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div>
                <h2 class="font-semibold text-xl text-gray-800 leading-tight">
                    {{ $company->name }}
                    @if ($company->owner_identified === true)<x-badge color="green" class="ml-2 align-middle">Owner identified</x-badge>
                    @elseif ($company->owner_identified === false)<x-badge color="amber" class="ml-2 align-middle" title="No owner found yet; the next decision-makers by priority are used">Owner not identified</x-badge>@endif
                </h2>
                <p class="text-sm text-gray-500">
                    {{ collect([$company->city, $company->region, $company->country?->name])->filter()->implode(', ') }}
                    @if ($company->website) · <a href="{{ $company->website }}" target="_blank" rel="noopener noreferrer" class="text-indigo-600 hover:underline">{{ $company->primary_domain }}</a>@endif
                </p>
            </div>
            <div class="flex gap-2">
                <a href="{{ route('companies.edit', $company) }}" wire:navigate><x-secondary-button>Edit</x-secondary-button></a>
                @can('delete', $company)
                    <x-danger-button wire:click="deleteCompany" wire:confirm="Permanently delete this company, its contacts, emails and list memberships? This cannot be undone.">Delete</x-danger-button>
                @endcan
            </div>
        </div>
    </x-slot>

    <div class="py-6 max-w-7xl mx-auto sm:px-6 lg:px-8 grid gap-6 lg:grid-cols-3">
        <div class="lg:col-span-3"><x-flash /></div>

        @if ($duplicates->isNotEmpty())
            <div class="lg:col-span-3 rounded-lg border border-amber-200 bg-amber-50 p-4">
                <h3 class="font-semibold text-amber-900">Possible duplicate{{ $duplicates->count() > 1 ? 's' : '' }}</h3>
                <p class="text-sm text-amber-800">These records have a very similar name in the same city. Merging moves contacts, emails, list memberships and provenance to the record you keep and fills its blank fields.</p>
                <ul class="mt-2 space-y-2">
                    @foreach ($duplicates as $d)
                        @php $other = $d->company_id === $company->id ? $d->duplicateOf : $d->company; @endphp
                        <li wire:key="dup-{{ $d->id }}" class="flex flex-wrap items-center justify-between gap-2 rounded bg-white px-3 py-2 text-sm">
                            <span>
                                <a href="{{ route('companies.show', $other) }}" wire:navigate class="font-medium text-indigo-700 hover:underline">{{ $other->name }}</a>
                                <span class="text-gray-500">{{ $other->primary_domain }} · {{ $other->city }} {{ $other->country_code }} · {{ $d->similarity }}% similar</span>
                            </span>
                            @can('leads.review')
                                <span class="flex gap-3">
                                    <button wire:click="mergeDuplicate({{ $d->id }}, 'this')" wire:confirm="Merge &quot;{{ $other->name }}&quot; into this company? The other record is deleted." class="text-indigo-700 hover:underline">Keep this, merge other in</button>
                                    <button wire:click="mergeDuplicate({{ $d->id }}, 'other')" wire:confirm="Merge this company into &quot;{{ $other->name }}&quot;? This record is deleted." class="text-indigo-700 hover:underline">Keep other</button>
                                    <button wire:click="dismissDuplicate({{ $d->id }})" class="text-gray-600 hover:underline">Not a duplicate</button>
                                </span>
                            @endcan
                        </li>
                    @endforeach
                </ul>
            </div>
        @endif

        <div class="lg:col-span-2 space-y-6">
            <x-card title="AI qualification">
                <x-slot name="actions">
                    @can('leads.review')
                        <span class="flex gap-2">
                            <x-secondary-button wire:click="qualify" wire:loading.attr="disabled" wire:target="qualify,deepAnalysis">{{ $score ? 'Re-qualify' : 'Qualify with AI' }}</x-secondary-button>
                            <x-secondary-button wire:click="deepAnalysis" wire:loading.attr="disabled" wire:target="qualify,deepAnalysis"
                                title="Detailed qualification with Claude. Uses the daily Claude budget (${{ number_format($claudeBudget['remaining'], 3) }} left today); falls back to Gemini if the request does not fit.">Deep analysis (Claude)</x-secondary-button>
                        </span>
                    @endcan
                </x-slot>

                @if ($qualifying)
                    <p class="mb-3 text-sm text-indigo-700" wire:loading.remove>AI analysis in progress…</p>
                @endif

                @if ($score)
                    @php $suitColor = ['high' => 'green', 'medium' => 'blue', 'low' => 'amber', 'unsuitable' => 'red'][$score->suitability] ?? 'gray'; @endphp
                    <div class="flex flex-wrap items-center gap-4">
                        <div class="text-4xl font-semibold tabular-nums">{{ $score->total }}<span class="text-base text-gray-400">/100</span></div>
                        <div>
                            @if ($score->suitability)<x-badge :color="$suitColor">{{ ucfirst($score->suitability) }} suitability</x-badge>@endif
                            @if ($score->recommended_service)<div class="mt-1 text-sm">Recommended: <span class="font-medium">{{ $score->recommended_service }}</span></div>@endif
                        </div>
                        <div class="ml-auto text-xs text-gray-500 text-right">
                            {{ $score->task_type === 'complex_qualification' ? 'Detailed qualification' : 'Initial scoring' }} by {{ ucfirst($score->provider) }}<br>
                            {{ $score->model }} · {{ $score->created_at->diffForHumans() }}
                        </div>
                    </div>

                    <dl class="mt-4 space-y-2">
                        @foreach ($scoreLabels as $key => $label)
                            @php $v = (int) ($score->criteria[$key] ?? 0); $w = (int) ($score->weights[$key] ?? 0); @endphp
                            <div class="grid grid-cols-12 items-center gap-2 text-sm">
                                <dt class="col-span-5 text-gray-600">{{ $label }} <span class="text-xs text-gray-400">({{ $w }}%)</span></dt>
                                <dd class="col-span-6 h-2 rounded bg-gray-100 overflow-hidden" aria-hidden="true"><div class="h-2 bg-indigo-500" style="width: {{ $v }}%"></div></dd>
                                <dd class="col-span-1 text-right tabular-nums">{{ $v }}</dd>
                            </div>
                        @endforeach
                    </dl>

                    @if ($score->reasoning)<p class="mt-4 text-sm text-gray-700">{{ $score->reasoning }}</p>@endif
                    @if ($score->outreach_angle)<p class="mt-2 text-sm"><span class="font-medium">Outreach angle:</span> {{ $score->outreach_angle }}</p>@endif

                    <div class="mt-4 grid md:grid-cols-2 gap-4 text-sm">
                        @if ($score->requirements)
                            <div><h4 class="font-medium text-gray-700">Likely requirements</h4><ul class="mt-1 list-disc pl-5 space-y-0.5">@foreach ($score->requirements as $r)<li>{{ $r }}</li>@endforeach</ul></div>
                        @endif
                        @if ($score->challenges)
                            <div><h4 class="font-medium text-gray-700">Business challenges</h4><ul class="mt-1 list-disc pl-5 space-y-0.5">@foreach ($score->challenges as $c)<li>{{ $c }}</li>@endforeach</ul></div>
                        @endif
                    </div>

                    <div class="mt-4 text-sm">
                        <h4 class="font-medium text-gray-700">Facts (from the website)</h4>
                        <ul class="mt-1 space-y-1">
                            @forelse ($score->facts ?? [] as $f)
                                <li>{{ $f['statement'] }} <a href="{{ $f['source_url'] }}" target="_blank" rel="noopener noreferrer" class="text-xs text-indigo-600 hover:underline">source</a></li>
                            @empty
                                <li class="text-gray-500">No sourced facts.</li>
                            @endforelse
                        </ul>
                    </div>
                    @if ($score->assumptions)
                        <div class="mt-3 rounded border border-dashed border-amber-300 bg-amber-50 p-3 text-sm">
                            <h4 class="font-medium text-amber-900">AI assumptions (not verified)</h4>
                            <ul class="mt-1 list-disc pl-5 italic text-amber-900 space-y-0.5">@foreach ($score->assumptions as $a)<li>{{ $a }}</li>@endforeach</ul>
                        </div>
                    @endif
                @elseif (! $qualifying)
                    <p class="text-sm text-gray-500">Not qualified yet. "Qualify with AI" analyses the website text already collected and scores the lead (PRD §8).</p>
                @endif

                @if ($insight && ! empty($insight->payload['opportunities']))
                    <div class="mt-4 text-sm">
                        <h4 class="font-medium text-gray-700">Opportunities <span class="text-xs font-normal text-gray-400">(AI website analysis)</span></h4>
                        <ul class="mt-1 list-disc pl-5 space-y-0.5">
                            @foreach ($insight->payload['opportunities'] as $o)
                                <li>{{ $o['opportunity'] ?? '' }} @if (! empty($o['guild_service']))<span class="text-gray-500">→ {{ $o['guild_service'] }}</span>@endif</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @if ($aiTasks->isNotEmpty())
                    <div class="mt-4 border-t pt-3">
                        <h4 class="text-xs uppercase tracking-wide text-gray-500">Recent AI tasks</h4>
                        <ul class="mt-1 space-y-1 text-xs">
                            @foreach ($aiTasks as $t)
                                <li class="flex flex-wrap items-center gap-2">
                                    <x-badge :color="$t->status->color()">{{ str_replace('_', ' ', $t->status->value) }}</x-badge>
                                    <span>{{ $t->task_type->label() }}</span>
                                    @if ($t->provider)<span class="text-gray-500">· {{ ucfirst($t->provider) }}</span>@endif
                                    <span class="text-gray-400">· {{ $t->updated_at->diffForHumans() }}</span>
                                    @if ($t->last_error)<span class="w-full text-gray-500">{{ \Illuminate\Support\Str::limit($t->last_error, 160) }}</span>@endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </x-card>

            <x-card title="Contacts ({{ $company->contacts->count() }})">
                @forelse ($company->contacts as $p)
                    <div wire:key="ct-{{ $p->id }}" class="py-3 border-b last:border-0 border-gray-100">
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <span class="font-medium">{{ $p->full_name }}</span>
                                <span class="text-sm text-gray-500">{{ $p->job_title }}</span>
                                <div class="mt-1 flex flex-wrap gap-1">
                                    @if ($p->is_primary)<x-badge color="green" title="Contacted first: highest-priority decision-maker">Primary contact</x-badge>@endif
                                    <x-badge color="{{ $p->priority === 1 ? 'green' : 'gray' }}">P{{ $p->priority }} · {{ $p->contact_role->label() }}</x-badge>
                                    @if ($p->relevance_score !== null)<x-badge color="blue" title="Relevance to the promoted service × confidence">Relevance {{ $p->relevance_score }}</x-badge>@endif
                                    @if ($p->confidence !== null)<span class="text-xs text-gray-500">confidence {{ $p->confidence }}%</span>@endif
                                    <x-badge>{{ $p->status->label() }}</x-badge>
                                    @if ($p->linkedin_url)<a href="{{ $p->linkedin_url }}" target="_blank" rel="noopener noreferrer" class="text-xs text-indigo-600 hover:underline">LinkedIn</a>@endif
                                    @if ($p->phone_e164)<span class="text-xs text-gray-600">{{ $p->phone_e164 }}</span>@endif
                                </div>
                            </div>
                            <div class="flex gap-3 text-sm">
                                <a href="{{ route('contacts.edit', $p) }}" wire:navigate class="text-gray-600 hover:text-gray-900">Edit</a>
                                @can('delete', $p)
                                    <button wire:click="deleteContact({{ $p->id }})" wire:confirm="Delete {{ $p->full_name }}?" class="text-red-600">Delete</button>
                                @endcan
                            </div>
                        </div>
                        @foreach ($p->emails as $e)
                            @include('livewire.companies.partials.email-row', ['e' => $e])
                        @endforeach
                    </div>
                @empty
                    <p class="text-sm text-gray-500">No decision-makers identified yet.</p>
                @endforelse

                <form wire:submit="addContact" class="mt-4 grid gap-3 md:grid-cols-3 border-t pt-4">
                    <div><x-text-input wire:model="contact.full_name" placeholder="Full name" class="w-full text-sm" /><x-input-error :messages="$errors->get('contact.full_name')" /></div>
                    <div><x-text-input wire:model="contact.job_title" placeholder="Job title" class="w-full text-sm" /></div>
                    <div><x-select wire:model="contact.contact_role" :options="$roles" placeholder="Role: detect from title" class="w-full" /></div>
                    <div><x-text-input wire:model="contact.email" placeholder="Business email" class="w-full text-sm" /><x-input-error :messages="$errors->get('contact.email')" /></div>
                    <div><x-select wire:model="contact.email_classification" :options="$classifications" class="w-full" /></div>
                    <div><x-text-input wire:model="contact.phone" placeholder="Phone" class="w-full text-sm" /></div>
                    <div class="md:col-span-2"><x-text-input wire:model="contact.linkedin_url" placeholder="LinkedIn URL (manual entry only)" class="w-full text-sm" /><x-input-error :messages="$errors->get('contact.linkedin_url')" /></div>
                    <div><x-primary-button class="w-full justify-center">Add contact</x-primary-button></div>
                </form>
            </x-card>

            <x-card title="Data provenance">
                <x-table>
                    <x-slot name="head"><tr><th class="px-3 py-2">Field</th><th class="px-3 py-2">Value</th><th class="px-3 py-2">Method</th><th class="px-3 py-2">Source</th><th class="px-3 py-2">Retrieved</th></tr></x-slot>
                    @forelse ($company->provenance->take(50) as $pv)
                        <tr>
                            <td class="px-3 py-2">{{ $pv->field }}</td>
                            <td class="px-3 py-2 max-w-xs truncate">{{ $pv->value_snapshot }}</td>
                            <td class="px-3 py-2">{{ $pv->extraction_method->label() }} @if ($pv->is_ai_inference)<x-badge color="amber">AI inference</x-badge>@endif</td>
                            <td class="px-3 py-2 max-w-xs truncate text-gray-600">{{ $pv->source_url ?? $pv->dataSource?->name }}</td>
                            <td class="px-3 py-2 text-gray-500">{{ $pv->retrieved_at->format('Y-m-d') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="px-3 py-4 text-gray-500">No provenance recorded.</td></tr>
                    @endforelse
                </x-table>
            </x-card>
        </div>

        <div class="space-y-6">
            <x-card title="Website analysis">
                @if (! $company->website)
                    <p class="text-sm text-gray-500">No website on record. Add one (Edit) to analyse it.</p>
                @else
                    @if ($enrichment)
                        <div class="flex flex-wrap items-center gap-2 text-sm">
                            <x-badge :color="$enrichment->status->color()">{{ $enrichment->status->label() }}</x-badge>
                            <span class="text-gray-600">{{ $enrichment->pages_fetched }} page(s) read</span>
                            @if ($enrichment->finished_at)<span class="text-gray-500">· {{ $enrichment->finished_at->diffForHumans() }}</span>@endif
                        </div>
                        @if ($enrichment->isActive())
                            <p class="mt-1 text-xs text-gray-500">{{ count($enrichment->queued_urls ?? []) }} page(s) left. Pages of one site are read at least {{ (int) \App\Models\DataSource::system(\App\Models\DataSource::COMPANY_WEBSITES)->crawl_delay_seconds }} s apart.</p>
                        @endif
                        @if ($enrichment->last_error)<p class="mt-2 text-sm text-amber-800">{{ $enrichment->last_error }}</p>@endif
                        @if ($sum = $enrichment->summary)
                            <p class="mt-2 text-sm text-gray-700">
                                Found {{ $sum['people_found'] ?? 0 }} decision-maker(s) ({{ $sum['contacts_created'] ?? 0 }} new),
                                {{ $sum['published_emails'] ?? 0 }} published and {{ $sum['inferred_emails'] ?? 0 }} inferred email(s).
                            </p>
                        @endif
                    @else
                        <p class="text-sm text-gray-500">Not analysed yet.</p>
                    @endif

                    @php $tech = $company->tech_indicators; @endphp
                    @if ($tech)
                        <div class="mt-3 flex flex-wrap gap-1">
                            @foreach ($tech['technologies'] ?? [] as $t)<x-badge title="{{ $t['category'] }}">{{ $t['name'] }}</x-badge>@endforeach
                            @if (! ($tech['https'] ?? true))<x-badge color="amber">No HTTPS</x-badge>@endif
                            @if (! ($tech['mobile_viewport'] ?? true))<x-badge color="amber">No mobile layout</x-badge>@endif
                            @if (! empty($tech['copyright_year']))<x-badge>© {{ $tech['copyright_year'] }}</x-badge>@endif
                            @if (! collect($tech['technologies'] ?? [])->whereIn('category', ['booking', 'ordering'])->count())<x-badge color="amber" title="No online booking or ordering widget detected">No online booking/ordering</x-badge>@endif
                        </div>
                    @endif
                    @if ($company->email_pattern)
                        <p class="mt-2 text-xs text-gray-600">Email pattern: <span class="font-mono">{{ $company->email_pattern.'@'.$company->email_domain }}</span>
                            · MX {{ $company->mx_valid ? 'found' : 'not found' }}</p>
                    @endif
                    @if ($company->social_links)
                        <p class="mt-2 text-xs">@foreach ($company->social_links as $link)<a href="{{ $link }}" target="_blank" rel="noopener noreferrer" class="mr-2 text-indigo-600 hover:underline">{{ parse_url($link, PHP_URL_HOST) }}</a>@endforeach</p>
                    @endif

                    @can('discovery.run')
                        <div class="mt-3">
                            @if ($enrichment?->isActive())
                                <span class="text-sm text-gray-600" wire:loading.remove wire:target="continueAnalysis">{{ $analysing ? 'Analysing…' : 'Queued: the server cron continues it every 15 minutes.' }}</span>
                                @unless ($analysing)<x-secondary-button wire:click="$set('analysing', true)">Continue now</x-secondary-button>@endunless
                            @else
                                <x-secondary-button wire:click="analyseWebsite" wire:loading.attr="disabled">{{ $enrichment ? 'Analyse again' : 'Analyse website' }}</x-secondary-button>
                            @endif
                        </div>
                    @endcan
                @endif
            </x-card>

            <x-card title="Details">
                <dl class="space-y-2 text-sm">
                    @foreach (['Registered name' => $company->registered_name, 'Industry' => $company->industry?->name, 'Category' => $company->category?->name, 'Phone' => $company->phone_e164, 'Address' => trim($company->address.' '.$company->postal_code), 'LinkedIn' => $company->linkedin_url, 'Review status' => $company->review_status->label()] as $label => $value)
                        <div class="flex justify-between gap-3"><dt class="text-gray-500">{{ $label }}</dt><dd class="text-right break-all">{{ $value ?: '—' }}</dd></div>
                    @endforeach
                </dl>
                @if ($company->description)<p class="mt-3 text-sm text-gray-700">{{ $company->description }}</p>@endif
            </x-card>

            <x-card title="General emails">
                @forelse ($company->emails as $e)
                    @include('livewire.companies.partials.email-row', ['e' => $e])
                @empty
                    <p class="text-sm text-gray-500">None.</p>
                @endforelse
                <form wire:submit="addGeneralEmail" class="mt-3 flex gap-2">
                    <x-text-input wire:model="generalEmail" placeholder="info@…" class="flex-1 text-sm" />
                    <x-select wire:model="generalEmailClassification" :options="$classifications" />
                    <x-secondary-button type="submit">Add</x-secondary-button>
                </form>
                <x-input-error :messages="$errors->get('generalEmail')" class="mt-1" />
            </x-card>

            <x-card title="Lead lists">
                <ul class="space-y-1 text-sm">
                    @forelse ($company->leadLists as $l)
                        <li class="flex justify-between"><a href="{{ route('lead-lists.show', $l) }}" wire:navigate class="text-indigo-700 hover:underline">{{ $l->name }}</a><x-badge>{{ $l->pivot->status->label() }}</x-badge></li>
                    @empty
                        <li class="text-gray-500">Not in any list.</li>
                    @endforelse
                </ul>
                @if ($availableLists)
                    <div class="mt-3 flex gap-2">
                        <x-select wire:model="listId" :options="$availableLists" placeholder="Add to list…" class="flex-1" />
                        <x-secondary-button wire:click="addToList">Add</x-secondary-button>
                    </div>
                @endif
            </x-card>
        </div>
    </div>
</div>
