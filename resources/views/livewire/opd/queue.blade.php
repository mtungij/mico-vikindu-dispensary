@php
    $stages = \App\Livewire\Opd\Queue::STAGES;
    $stageStyles = [
        'waiting' => ['text' => 'text-slate-700 dark:text-slate-200', 'ring' => 'ring-slate-400', 'icon' => 'clock'],
        'consulting' => ['text' => 'text-violet-700 dark:text-violet-300', 'ring' => 'ring-violet-500', 'icon' => 'stethoscope'],
        'review' => ['text' => 'text-sky-700 dark:text-sky-300', 'ring' => 'ring-sky-500', 'icon' => 'flask-conical'],
    ];
    $statusBadges = [
        'awaiting_department' => ['Anasubiri', 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200'],
        'in_queue' => ['Anasubiri', 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200'],
        'registered' => ['Anasubiri', 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200'],
        'waiting' => ['Anasubiri', 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200'],
        'called' => ['Ameitwa', 'bg-amber-100 text-amber-800 dark:bg-amber-950/50 dark:text-amber-300'],
        'serving' => ['Yuko na daktari', 'bg-violet-100 text-violet-800 dark:bg-violet-950/50 dark:text-violet-300'],
        'in_progress' => ['Yuko na daktari', 'bg-violet-100 text-violet-800 dark:bg-violet-950/50 dark:text-violet-300'],
        'in_consultation' => ['Yuko na daktari', 'bg-violet-100 text-violet-800 dark:bg-violet-950/50 dark:text-violet-300'],
        'awaiting_doctor_review' => ['Majibu yako tayari', 'bg-sky-100 text-sky-800 dark:bg-sky-950/50 dark:text-sky-300'],
    ];
    $priorityBadges = ['emergency' => ['Dharura', 'bg-rose-600 text-white'], 'urgent' => ['Haraka', 'bg-amber-500 text-white']];
@endphp

<div class="space-y-5" wire:poll.30s>
    {{-- Summary cards: click to filter --}}
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        @foreach($stages as $key => $item)
            <button type="button" wire:click="setStage('{{ $key }}')" aria-pressed="{{ $stage === $key ? 'true' : 'false' }}"
                @class(['rounded-lg border bg-white p-4 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md dark:bg-card-dark',
                    'border-transparent ring-2 '.$stageStyles[$key]['ring'] => $stage === $key,
                    'border-slate-200 dark:border-slate-800' => $stage !== $key])>
                <div class="flex items-center justify-between gap-2">
                    <span class="text-sm font-medium text-slate-500">{{ $item['label'] }}</span>
                    <x-dynamic-component :component="'lucide-'.$stageStyles[$key]['icon']" class="h-4 w-4 {{ $stageStyles[$key]['text'] }}" />
                </div>
                <p class="mt-1 text-3xl font-bold tabular-nums {{ $stageStyles[$key]['text'] }}">{{ $stageCounts[$key] }}</p>
            </button>
        @endforeach
        <button type="button" wire:click="$set('priority', '{{ $priority === 'emergency' ? '' : 'emergency' }}')" aria-pressed="{{ $priority === 'emergency' ? 'true' : 'false' }}"
            @class(['rounded-lg border bg-white p-4 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md dark:bg-card-dark',
                'border-transparent ring-2 ring-rose-500' => $priority === 'emergency',
                'border-slate-200 dark:border-slate-800' => $priority !== 'emergency'])>
            <div class="flex items-center justify-between gap-2">
                <span class="text-sm font-medium text-slate-500">Dharura</span>
                <x-lucide-siren class="h-4 w-4 text-rose-600" />
            </div>
            <p class="mt-1 text-3xl font-bold tabular-nums text-rose-600">{{ $emergencyCount }}</p>
        </button>
    </div>

    {{-- Filters --}}
    <x-card>
        <div class="flex flex-col gap-3 md:flex-row md:items-center">
            <div class="relative flex-1">
                <x-lucide-search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                <x-text-input type="search" wire:model.live.debounce.300ms="search" placeholder="Tafuta kwa jina, namba ya mgonjwa, foleni, visit au simu..." class="pl-9" />
            </div>
            <x-select-input wire:model.live="priority" class="md:w-44 md:flex-none">
                <option value="">Kipaumbele: vyote</option><option value="emergency">Dharura</option><option value="urgent">Haraka</option><option value="normal">Kawaida</option>
            </x-select-input>
            <x-select-input wire:model.live="payerType" class="md:w-44 md:flex-none">
                <option value="">Malipo: yote</option><option value="cash">Cash</option><option value="insurance">Insurance</option><option value="corporate">Corporate</option>
            </x-select-input>
        </div>
        <p class="mt-3 text-xs text-slate-500">
            {{ $stage === '' ? 'Inaonyesha wagonjwa wote walio OPD.' : 'Inaonyesha: '.$stages[$stage]['label'].'.' }}
            Wa leo kwanza, dharura juu, kisha waliofika mapema. Inajisasisha kila sekunde 30. <span wire:loading.delay.long class="text-primary">Inapakia…</span>
        </p>
    </x-card>

    {{-- Patients --}}
    <div class="space-y-3">
        @forelse($visits as $visit)
            @php
                $triage = $visit->latestCompletedTriageAssessment;
                $level = $visit->priority?->value ?? 'normal';
                $state = $visit->visit_status->value;
                $queueNumber = $visit->currentQueue?->department_id === $visit->current_department_id ? $visit->currentQueue?->queue_number : null;
                $waited = $visit->registered_at ? (int) $visit->registered_at->diffInMinutes(now()) : null;
                $badge = $statusBadges[$state] ?? [str($state)->replace('_', ' ')->title(), 'bg-slate-100 text-slate-700'];
                $action = match (true) {
                    $state === 'awaiting_doctor_review' => 'Pitia majibu',
                    $visit->activeClinicalEncounter !== null => 'Endelea na consultation',
                    default => 'Anza consultation',
                };
            @endphp
            <article wire:key="opd-visit-{{ $visit->id }}"
                @class(['rounded-lg border bg-white p-4 shadow-sm dark:bg-card-dark',
                    'border-l-4 border-l-rose-600 border-slate-200 dark:border-slate-800' => $level === 'emergency',
                    'border-l-4 border-l-amber-500 border-slate-200 dark:border-slate-800' => $level === 'urgent',
                    'border-slate-200 dark:border-slate-800' => $level === 'normal'])>
                <div class="flex flex-col gap-4 lg:flex-row lg:items-start">
                    <div class="flex min-w-0 flex-1 items-start gap-4">
                        <div class="flex h-14 min-w-[4.5rem] shrink-0 items-center justify-center rounded-md bg-slate-100 px-2 text-center font-mono text-base font-bold text-slate-800 dark:bg-slate-800 dark:text-slate-100">{{ $queueNumber ?? '—' }}</div>
                        <div class="min-w-0">
                            <a href="{{ route('patients.show', $visit->patient) }}" class="block truncate text-base font-semibold text-slate-900 hover:text-primary dark:text-slate-100">{{ $visit->patient->fullName() }}</a>
                            <p class="truncate text-xs text-slate-500">{{ $visit->patient->patient_number }} · {{ $visit->visit_number }} · {{ $visit->patient->ageLabel() }} · {{ $visit->patient->gender->label() }}</p>
                            <div class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
                                <span class="rounded px-2 py-0.5 font-semibold {{ $badge[1] }}">{{ $badge[0] }}</span>
                                @isset($priorityBadges[$level])<span class="rounded px-2 py-0.5 font-semibold {{ $priorityBadges[$level][1] }}">{{ $priorityBadges[$level][0] }}</span>@endisset
                                <span class="rounded bg-slate-100 px-2 py-0.5 font-medium capitalize text-slate-600 dark:bg-slate-800 dark:text-slate-300">{{ $visit->payer_type->value }}</span>
                                @if($waited !== null)
                                    <span @class(['inline-flex items-center gap-1', 'font-semibold text-rose-600' => $waited >= 60, 'text-slate-500' => $waited < 60])><x-lucide-timer class="h-3.5 w-3.5" /> {{ $waited < 60 ? $waited.' dak' : ($waited < 1440 ? intdiv($waited, 60).' saa '.($waited % 60).' dak' : intdiv($waited, 1440).' siku') }}</span>
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="flex shrink-0 justify-end lg:pt-1">
                        @can('opd.start-consultation')
                            <a href="{{ route('opd.consultation', $visit) }}" title="{{ $action }}" aria-label="{{ $action }}"
                                x-data="{ opening: false }" x-on:click="opening = true" :class="opening && 'pointer-events-none opacity-70'"
                                class="inline-flex h-11 w-11 items-center justify-center rounded-full bg-primary text-white shadow-sm transition hover:scale-105 hover:bg-primary/90 focus:outline-none focus-visible:ring-2 focus-visible:ring-primary focus-visible:ring-offset-2">
                                <x-lucide-stethoscope class="h-5 w-5" x-show="! opening" />
                                <x-lucide-loader-circle class="h-5 w-5 animate-spin" x-show="opening" x-cloak />
                            </a>
                        @endcan
                    </div>
                </div>
                @if($triage)
                    <div class="mt-3 border-t border-slate-100 pt-3 dark:border-slate-800">
                        <p class="mb-1 text-[11px] font-semibold uppercase tracking-wide text-slate-500">Triage Summary</p>
                        @include('livewire.opd.partials.triage-summary', ['triage' => $triage, 'patient' => $visit->patient, 'compact' => true])
                    </div>
                @endif
            </article>
        @empty
            <div class="rounded-lg border border-dashed border-slate-300 bg-white p-10 text-center dark:border-slate-700 dark:bg-card-dark">
                <x-lucide-users class="mx-auto h-8 w-8 text-slate-400" />
                <p class="mt-2 font-medium text-slate-700 dark:text-slate-200">Hakuna mgonjwa OPD queue.</p>
                <p class="text-sm text-slate-500">Wagonjwa wapya wataonekana hapa wakisajiliwa.</p>
            </div>
        @endforelse
    </div>
    <div>{{ $visits->links() }}</div>
</div>
