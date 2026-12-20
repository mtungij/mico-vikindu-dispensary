@php
    $statusStyles = [
        'waiting' => ['card' => 'text-slate-700 dark:text-slate-200', 'badge' => 'bg-slate-100 text-slate-700 dark:bg-slate-800 dark:text-slate-200', 'ring' => 'ring-slate-400', 'icon' => 'clock'],
        'called' => ['card' => 'text-sky-700 dark:text-sky-300', 'badge' => 'bg-sky-100 text-sky-800 dark:bg-sky-950/50 dark:text-sky-300', 'ring' => 'ring-sky-500', 'icon' => 'megaphone'],
        'serving' => ['card' => 'text-violet-700 dark:text-violet-300', 'badge' => 'bg-violet-100 text-violet-800 dark:bg-violet-950/50 dark:text-violet-300', 'ring' => 'ring-violet-500', 'icon' => 'stethoscope'],
        'skipped' => ['card' => 'text-amber-700 dark:text-amber-300', 'badge' => 'bg-amber-100 text-amber-800 dark:bg-amber-950/50 dark:text-amber-300', 'ring' => 'ring-amber-500', 'icon' => 'skip-forward'],
        'completed' => ['card' => 'text-emerald-700 dark:text-emerald-300', 'badge' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300', 'ring' => 'ring-emerald-500', 'icon' => 'check-circle'],
    ];
    $priorityStyles = [
        'emergency' => 'bg-rose-600 text-white',
        'urgent' => 'bg-amber-500 text-white',
        'normal' => 'bg-slate-100 text-slate-600 dark:bg-slate-800 dark:text-slate-300',
    ];
    $statuses = \App\Livewire\Reception\Queue::STATUSES;
    $priorities = \App\Livewire\Reception\Queue::PRIORITIES;
@endphp

<div class="space-y-5" wire:poll.30s>
    {{-- Status summary: click to filter --}}
    <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-5">
        @foreach($statuses as $value => $label)
            <button type="button" wire:click="setStatus('{{ $value }}')" aria-pressed="{{ $status === $value ? 'true' : 'false' }}"
                @class(['rounded-lg border bg-white p-4 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md dark:bg-card-dark',
                    'border-transparent ring-2 '.$statusStyles[$value]['ring'] => $status === $value,
                    'border-slate-200 dark:border-slate-800' => $status !== $value])>
                <div class="flex items-center justify-between gap-2">
                    <span class="text-sm font-medium text-slate-500">{{ $label }}</span>
                    <x-dynamic-component :component="'lucide-'.$statusStyles[$value]['icon']" class="h-4 w-4 {{ $statusStyles[$value]['card'] }}" />
                </div>
                <p class="mt-1 text-3xl font-bold tabular-nums {{ $statusStyles[$value]['card'] }}">{{ (int) ($counts[$value] ?? 0) }}</p>
            </button>
        @endforeach
    </div>

    <x-card>
        {{-- Department tabs --}}
        <div class="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1">
            <button type="button" wire:click="setDepartment('')"
                @class(['shrink-0 rounded-full border px-3 py-1.5 text-sm font-medium transition',
                    'border-primary bg-primary text-white' => $department === '',
                    'border-slate-300 text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800' => $department !== ''])>
                Idara zote <span class="ml-1 opacity-80">{{ $departmentCounts->sum() }}</span>
            </button>
            @foreach($departments as $item)
                <button type="button" wire:click="setDepartment('{{ $item->id }}')"
                    @class(['shrink-0 rounded-full border px-3 py-1.5 text-sm font-medium transition',
                        'border-primary bg-primary text-white' => $department === (string) $item->id,
                        'border-slate-300 text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800' => $department !== (string) $item->id])>
                    {{ $item->name }} <span class="ml-1 opacity-80">{{ (int) ($departmentCounts[$item->id] ?? 0) }}</span>
                </button>
            @endforeach
        </div>

        {{-- Search and priority --}}
        <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:items-center">
            <div class="relative flex-1">
                <x-lucide-search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-slate-400" />
                <x-text-input type="search" wire:model.live.debounce.300ms="search" placeholder="Tafuta kwa jina, namba ya foleni, visit au simu..." class="pl-9" />
            </div>
            <x-select-input wire:model.live="priority" class="sm:w-48">
                <option value="">Kipaumbele: vyote</option>
                @foreach($priorities as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
            </x-select-input>
        </div>
        <p class="mt-3 text-xs text-slate-500">
            {{ $status === '' ? 'Inaonyesha wagonjwa wote wa leo: wanaosubiri juu, waliomaliza chini.' : 'Inaonyesha: '.$statuses[$status].'.' }}
            Inajisasisha kila sekunde 30. <span wire:loading.delay.long class="text-primary">Inapakia…</span>
        </p>
    </x-card>

    {{-- Queue list --}}
    <div class="space-y-3">
        @forelse($queues as $queue)
            @php
                $state = $queue->queue_status->value;
                $level = $queue->priority?->value ?? 'normal';
                $waited = $queue->created_at ? (int) $queue->created_at->diffInMinutes(now()) : null;
                $finished = in_array($state, ['completed', 'cancelled', 'transferred'], true);
            @endphp
            <article wire:key="queue-{{ $queue->id }}"
                @class(['flex flex-col gap-4 rounded-lg border bg-white p-4 shadow-sm dark:bg-card-dark sm:flex-row sm:items-center',
                    'opacity-70' => $finished,
                    'border-l-4 border-l-rose-600 border-slate-200 dark:border-slate-800' => $level === 'emergency',
                    'border-l-4 border-l-amber-500 border-slate-200 dark:border-slate-800' => $level === 'urgent',
                    'border-slate-200 dark:border-slate-800' => $level === 'normal'])>
                <div class="flex min-w-0 flex-1 items-center gap-4">
                    <div class="flex h-14 min-w-[4.5rem] shrink-0 items-center justify-center rounded-md bg-slate-100 px-2 text-center font-mono text-base font-bold text-slate-800 dark:bg-slate-800 dark:text-slate-100">{{ $queue->queue_number }}</div>
                    <div class="min-w-0">
                        <p class="truncate text-base font-semibold text-slate-900 dark:text-slate-100">{{ $queue->patient?->fullName() }}</p>
                        <p class="truncate text-xs text-slate-500">{{ $queue->patient?->patient_number }} · {{ $queue->visit?->visit_number }}</p>
                        <div class="mt-1.5 flex flex-wrap items-center gap-1.5 text-xs">
                            <span class="rounded bg-primary/10 px-2 py-0.5 font-medium text-primary">{{ $queue->department?->name }}</span>
                            <span class="rounded px-2 py-0.5 font-semibold {{ $statusStyles[$state]['badge'] ?? 'bg-slate-100 text-slate-700' }}">{{ $statuses[$state] ?? $queue->queue_status->label() }}</span>
                            @if($level !== 'normal')<span class="rounded px-2 py-0.5 font-semibold {{ $priorityStyles[$level] }}">{{ $priorities[$level] }}</span>@endif
                            @if($waited !== null && ! $finished)
                                <span @class(['inline-flex items-center gap-1', 'font-semibold text-rose-600' => $waited >= 60, 'text-slate-500' => $waited < 60])><x-lucide-timer class="h-3.5 w-3.5" /> {{ $waited < 60 ? $waited.' dak' : ($waited < 1440 ? intdiv($waited, 60).' saa '.($waited % 60).' dak' : intdiv($waited, 1440).' siku') }}</span>
                            @endif
                        </div>
                    </div>
                </div>

                <div class="flex flex-wrap items-center gap-2 sm:justify-end">
                    @foreach($queue->visit->laboratoryOrders->filter->isDirectLaboratory() as $order)
                        @if($reportEligibility[$order->id] ?? false)
                            @can('viewReport', $order)<a href="{{ route('laboratory.orders.report.view', $order) }}" target="_blank" class="inline-flex rounded-md border border-slate-200 p-2 text-primary hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800" aria-label="Angalia Majibu" title="Angalia Majibu"><x-lucide-eye class="h-4 w-4" /></a>@endcan
                            @can('downloadReport', $order)<a href="{{ route('laboratory.orders.report.download', $order) }}" class="inline-flex rounded-md border border-slate-200 p-2 text-primary hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800" aria-label="Pakua Majibu" title="Pakua Majibu"><x-lucide-download class="h-4 w-4" /></a>@endcan
                            @can('printReport', $order)<a href="{{ route('laboratory.orders.report.print', $order) }}" target="_blank" class="inline-flex rounded-md border border-slate-200 p-2 text-primary hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800" aria-label="Chapisha Majibu" title="Chapisha Majibu"><x-lucide-printer class="h-4 w-4" /></a>@endcan
                        @endif
                    @endforeach
                    @if(in_array($queue->id, $returnable, true))
                        <button type="button" wire:click="returnToDoctor({{ $queue->id }})" wire:confirm="Mrudishe {{ $queue->patient?->fullName() }} kwa daktari bila kumsajili upya?" wire:loading.attr="disabled" class="inline-flex items-center gap-1.5 rounded-md border border-primary/40 px-3 py-2 text-sm font-semibold text-primary hover:bg-primary/5 disabled:opacity-60"><x-lucide-undo-2 class="h-4 w-4" /> Rudisha kwa daktari</button>
                    @endif
                    @if($canCancelVisits && ! in_array($queue->visit->visit_status->value, ['completed', 'cancelled', 'referred', 'discharged'], true))
                        <button type="button" wire:click="confirmCancelVisit({{ $queue->id }})" wire:loading.attr="disabled" class="inline-flex items-center gap-1.5 rounded-md border border-rose-300 px-3 py-2 text-sm font-semibold text-rose-700 hover:bg-rose-50 disabled:opacity-60 dark:border-rose-800 dark:text-rose-300 dark:hover:bg-rose-950/40"><x-lucide-ban class="h-4 w-4" /> Ghairi ziara</button>
                    @endif
                    @unless($finished)
                        @if(in_array($state, ['waiting', 'skipped', 'called'], true))
                            <button type="button" wire:click="callPatient({{ $queue->id }})" wire:loading.attr="disabled" class="inline-flex items-center gap-1.5 rounded-md bg-primary px-3 py-2 text-sm font-semibold text-white hover:bg-primary/90 disabled:opacity-60"><x-lucide-megaphone class="h-4 w-4" /> {{ $state === 'called' ? 'Ita tena' : 'Ita' }}</button>
                        @endif
                        @if(in_array($state, ['waiting', 'called'], true))
                            <button type="button" wire:click="skip({{ $queue->id }})" wire:loading.attr="disabled" class="inline-flex items-center gap-1.5 rounded-md border border-slate-300 px-3 py-2 text-sm font-semibold text-slate-700 hover:bg-slate-50 disabled:opacity-60 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800"><x-lucide-skip-forward class="h-4 w-4" /> Ruka</button>
                        @endif
                        <button type="button" wire:click="complete({{ $queue->id }})" wire:confirm="Thibitisha: {{ $queue->patient?->fullName() }} amemaliza katika foleni hii?" wire:loading.attr="disabled" class="inline-flex items-center gap-1.5 rounded-md border border-emerald-300 px-3 py-2 text-sm font-semibold text-emerald-700 hover:bg-emerald-50 disabled:opacity-60 dark:border-emerald-800 dark:text-emerald-300 dark:hover:bg-emerald-950/40"><x-lucide-check class="h-4 w-4" /> Maliza</button>
                    @endunless
                </div>
            </article>
        @empty
            <div class="rounded-lg border border-dashed border-slate-300 bg-white p-10 text-center dark:border-slate-700 dark:bg-card-dark">
                <x-lucide-users class="mx-auto h-8 w-8 text-slate-400" />
                <p class="mt-2 font-medium text-slate-700 dark:text-slate-200">Hakuna mgonjwa kwenye foleni hii.</p>
                <p class="text-sm text-slate-500">Badilisha filters au subiri wagonjwa wapya wasajiliwe.</p>
            </div>
        @endforelse
    </div>

    <x-modal :show="$cancelQueue !== null" title="Ghairi ziara" close="$set('cancelQueueId', null)" maxWidth="md">
        @if($cancelQueue)
            <form wire:submit="cancelVisit" class="space-y-4">
                <p class="text-sm text-slate-600 dark:text-slate-300">
                    Ziara ya <span class="font-semibold text-slate-900 dark:text-slate-100">{{ $cancelQueue->patient?->fullName() }}</span> ({{ $cancelQueue->visit->visit_number }}) itafungwa pamoja na foleni zake na bili isiyolipwa. Taarifa hazifutwi, zinabaki kwenye historia.
                </p>
                <div>
                    <label for="cancel-reason" class="text-sm font-medium text-slate-700 dark:text-slate-200">Sababu</label>
                    <textarea id="cancel-reason" wire:model="cancelReason" rows="3" placeholder="Mfano: amesajiliwa mara mbili, ameondoka bila huduma" class="mt-1 w-full rounded-md border-slate-300 text-sm dark:border-slate-700 dark:bg-slate-900"></textarea>
                    @error('cancelReason')<p class="mt-1 text-sm text-rose-600">{{ $message }}</p>@enderror
                </div>
                <div class="flex justify-end gap-2">
                    <x-secondary-button type="button" wire:click="$set('cancelQueueId', null)">Acha</x-secondary-button>
                    <button type="submit" wire:loading.attr="disabled" class="inline-flex items-center gap-1.5 rounded-md bg-rose-600 px-3 py-2 text-sm font-semibold text-white hover:bg-rose-700 disabled:opacity-60"><x-lucide-ban class="h-4 w-4" /> Ghairi ziara</button>
                </div>
            </form>
        @endif
    </x-modal>
</div>
