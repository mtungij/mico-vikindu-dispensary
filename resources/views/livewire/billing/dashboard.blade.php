@php
    $tones = [
        'emerald' => ['ring' => 'ring-emerald-500', 'icon' => 'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-300'],
        'rose' => ['ring' => 'ring-rose-500', 'icon' => 'bg-rose-50 text-rose-700 dark:bg-rose-950/40 dark:text-rose-300'],
        'amber' => ['ring' => 'ring-amber-500', 'icon' => 'bg-amber-50 text-amber-700 dark:bg-amber-950/40 dark:text-amber-300'],
        'sky' => ['ring' => 'ring-sky-500', 'icon' => 'bg-sky-50 text-sky-700 dark:bg-sky-950/40 dark:text-sky-300'],
    ];
    $categoryLabels = \App\Livewire\Billing\Dashboard::CATEGORIES;
    $periodText = $start->isSameDay($end) ? $start->format('d/m/Y') : $start->format('d/m/Y').' – '.$end->format('d/m/Y');
@endphp

<div class="space-y-5">
    <x-billing.report-header title="Billing Dashboard" :query="$reportQuery"
        subtitle="Muhtasari wa malipo, madeni na cashier sessions kwa kipindi ulichochagua.">
        <a href="{{ route('billing.dashboard.report', $reportQuery) }}" wire:navigate
            class="inline-flex items-center gap-2 rounded-xl bg-primary px-4 py-2.5 text-sm font-semibold text-white shadow-sm transition hover:bg-teal-800">
            <x-lucide-file-chart-column class="h-4 w-4" /> Fungua ripoti
        </a>
    </x-billing.report-header>

    {{-- Filters --}}
    @php
        $field = 'h-11 rounded-xl border border-slate-200 bg-white px-3.5 text-sm text-slate-800 shadow-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100';
    @endphp
    <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-card-dark">
        <div class="flex flex-wrap items-center gap-2">
            <select wire:model.live="category" aria-label="Aina ya huduma" class="{{ $field }} w-48">
                <option value="">Huduma zote</option>
                @foreach($categoryLabels as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
            </select>
            <select wire:model.live="methodId" aria-label="Njia ya malipo" class="{{ $field }} w-44">
                <option value="">Njia zote za malipo</option>
                @foreach($methods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach
            </select>
            <input type="date" wire:model.live="from" aria-label="Kuanzia" class="{{ $field }} w-40">
            <input type="date" wire:model.live="to" aria-label="Hadi" class="{{ $field }} w-40">
            <div class="flex flex-wrap gap-1.5">
                @foreach(['today' => 'Leo', 'yesterday' => 'Jana', 'week' => 'Wiki hii', 'month' => 'Mwezi huu'] as $value => $label)
                    <button type="button" wire:click="setPeriod('{{ $value }}')" @class(['rounded-lg px-3 py-2 text-xs font-semibold transition',
                        'bg-primary text-white' => $period === $value,
                        'bg-slate-100 text-slate-600 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-300' => $period !== $value])>{{ $label }}</button>
                @endforeach
            </div>
            @if($period !== 'today' || $category !== '' || $methodId !== '')
                <button type="button" wire:click="resetFilters" class="rounded-lg px-3 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-100 dark:text-slate-300 dark:hover:bg-slate-800">Futa filters</button>
            @endif
            <span wire:loading.delay.long class="text-sm text-primary">Inapakia…</span>
        </div>
        <p class="mt-3 text-sm text-slate-500">
            Inaonyesha: <span class="font-semibold text-slate-700 dark:text-slate-200">{{ $periodText }}</span>
            @if($category !== '') · <span class="font-semibold text-slate-700 dark:text-slate-200">{{ $categoryLabels[$category] }}</span>@endif
            @if($methodId !== '') · <span class="font-semibold text-slate-700 dark:text-slate-200">{{ $methods->firstWhere('id', (int) $methodId)?->name }}</span>@endif
        </p>
    </div>

    {{-- Headline cards: click to open the list below --}}
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach($cards as $key => $card)
            <button type="button" wire:click="setFocus('{{ $key }}')" aria-pressed="{{ $focus === $key ? 'true' : 'false' }}"
                @class(['group rounded-lg border bg-white p-4 text-left shadow-sm transition hover:-translate-y-0.5 hover:shadow-md focus:outline-none focus-visible:ring-2 dark:bg-card-dark',
                    'border-transparent ring-2 '.$tones[$card['tone']]['ring'] => $focus === $key,
                    'border-slate-200 dark:border-slate-800' => $focus !== $key])>
                <div class="flex items-start justify-between gap-3">
                    <p class="text-sm font-medium text-slate-500">{{ $card['label'] }}</p>
                    <span class="rounded-md p-2 {{ $tones[$card['tone']]['icon'] }}"><x-dynamic-component :component="'lucide-'.$card['icon']" class="h-4 w-4" /></span>
                </div>
                <p class="mt-2 text-2xl font-bold tabular-nums text-slate-900 dark:text-slate-100">{{ $card['value'] }}</p>
                <p class="mt-1 text-xs text-slate-500">{{ $card['hint'] }}</p>
                <p class="mt-3 text-xs font-semibold text-primary opacity-0 transition group-hover:opacity-100">{{ $focus === $key ? 'Inaonyeshwa chini' : 'Bonyeza kuona orodha' }} ↓</p>
            </button>
        @endforeach
    </div>

    {{-- Collections by service type: click to filter --}}
    <x-card>
        <div class="mb-3 flex items-baseline justify-between gap-3">
            <h3 class="font-semibold">Makusanyo kwa aina ya huduma</h3>
            <p class="text-xs text-slate-500">Bonyeza aina kufungua ripoti yake</p>
        </div>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            @foreach($categories as $type => $row)
                <a href="{{ route('billing.dashboard.report', ['category' => $type] + $reportQuery) }}" wire:navigate
                    @class(['group rounded-md border p-3 text-left transition hover:border-primary/50 hover:bg-primary/5',
                        'border-primary bg-primary/5' => $category === $type,
                        'border-slate-200 dark:border-slate-700' => $category !== $type])>
                    <p class="text-sm font-medium text-slate-600 dark:text-slate-300">{{ $row['label'] }}</p>
                    <p class="mt-1 text-lg font-bold tabular-nums">TSh {{ number_format($row['amount']) }}</p>
                    <p class="flex items-center justify-between text-xs text-slate-500">{{ $row['payments'] }} malipo <span class="font-semibold text-primary opacity-0 transition group-hover:opacity-100">Ripoti →</span></p>
                </a>
            @endforeach
        </div>
    </x-card>

    <div class="grid gap-5 xl:grid-cols-3">
        {{-- Detail list for the selected card --}}
        <x-card class="xl:col-span-2">
            @php
                $titles = ['collected' => 'Malipo yaliyopokelewa', 'outstanding' => 'Huduma ambazo hazijalipwa', 'partial' => 'Huduma zilizolipwa kiasi', 'sessions' => 'Cashier sessions zilizo wazi'];
            @endphp
            <div class="mb-3 flex flex-wrap items-baseline justify-between gap-2">
                <h3 class="font-semibold">{{ $titles[$focus] }}</h3>
                @if($focus === 'collected' && $reportsUrl)
                    <a href="{{ $reportsUrl }}" class="text-sm font-medium text-primary hover:underline">Ripoti kamili →</a>
                @endif
            </div>
            <div class="divide-y divide-slate-100 dark:divide-slate-800">
                @if($focus === 'collected')
                    @forelse($details as $payment)
                        <div wire:key="pay-{{ $payment->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                            <div class="min-w-0">
                                <p class="font-medium">{{ $payment->invoice?->patient?->fullName() ?? '—' }}</p>
                                <p class="text-xs text-slate-500">{{ $payment->payment_date?->format('d/m H:i') }} · {{ $payment->method?->name }} · {{ $payment->receivedBy?->name }}</p>
                                <p class="truncate text-xs text-slate-500">{{ $payment->allocations->whereNull('reversed_at')->when($category !== '', fn ($rows) => $rows->filter(fn ($row) => $row->invoiceItem?->item_type === $category))->map(fn ($row) => $row->invoiceItem?->description_snapshot ?? $row->invoiceItem?->description)->filter()->unique()->join(', ') }}</p>
                            </div>
                            <div class="flex items-center gap-2">
                                <span class="font-semibold tabular-nums">TSh {{ number_format($payment->filtered_amount) }}</span>
                                @if($payment->receipt && auth()->user()?->can('print', $payment->receipt))
                                    <a href="{{ route('billing.receipts.print', $payment->receipt) }}" target="_blank" rel="noopener" class="rounded-md border border-slate-300 px-2 py-1 text-xs font-semibold hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800">Risiti</a>
                                @endif
                                @if($canOpenInvoices)
                                    <a href="{{ route('billing.invoices.show', $payment->invoice_id) }}" class="rounded-md border border-slate-300 px-2 py-1 text-xs font-semibold hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800">Bili</a>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="py-8 text-center text-sm text-slate-500">Hakuna malipo kwa kipindi hiki.</p>
                    @endforelse
                @elseif($focus === 'sessions')
                    @forelse($details as $session)
                        <a wire:key="session-{{ $session->id }}" href="{{ route('cashier.sessions.show', $session) }}" class="flex items-center justify-between gap-3 py-3 text-sm hover:bg-slate-50 dark:hover:bg-slate-800/50">
                            <span><span class="font-medium">{{ $session->cashier?->name }}</span><span class="block text-xs text-slate-500">{{ $session->session_number }} · Ilifunguliwa {{ $session->opened_at?->format('d/m H:i') }}</span></span>
                            <span class="text-xs font-semibold text-primary">Fungua →</span>
                        </a>
                    @empty
                        <p class="py-8 text-center text-sm text-slate-500">Hakuna cashier session iliyo wazi.</p>
                    @endforelse
                @else
                    @forelse($details as $item)
                        <div wire:key="item-{{ $item->id }}" class="flex flex-wrap items-center justify-between gap-3 py-3 text-sm">
                            <div class="min-w-0">
                                <p class="font-medium">{{ $item->invoice?->patient?->fullName() ?? '—' }}</p>
                                <p class="text-xs text-slate-500">{{ $item->description_snapshot ?? $item->description }} · {{ $categoryLabels[$item->item_type] ?? $item->item_type }} · {{ $item->created_at?->format('d/m H:i') }}</p>
                            </div>
                            <div class="flex items-center gap-2">
                                <span class="text-right">
                                    <span class="block font-semibold tabular-nums text-rose-700 dark:text-rose-300">TSh {{ number_format((float) $item->patient_amount - (float) $item->paid_amount) }}</span>
                                    @if((float) $item->paid_amount > 0)<span class="block text-xs text-slate-500">ya TSh {{ number_format((float) $item->patient_amount) }}</span>@endif
                                </span>
                                @if($canOpenInvoices)
                                    <a href="{{ route('billing.invoices.show', $item->invoice_id) }}" class="rounded-md border border-slate-300 px-2 py-1 text-xs font-semibold hover:bg-slate-50 dark:border-slate-700 dark:hover:bg-slate-800">Bili</a>
                                @endif
                            </div>
                        </div>
                    @empty
                        <p class="py-8 text-center text-sm text-slate-500">Hakuna huduma zinazodaiwa kwa kipindi hiki.</p>
                    @endforelse
                @endif
            </div>
        </x-card>

        <div class="space-y-5">
            <x-card>
                <h3 class="mb-3 font-semibold">Njia za malipo</h3>
                @php
                    $methodTotal = max(1, (float) $byMethod->sum('amount'));
                @endphp
                <div class="space-y-3">
                    @forelse($byMethod as $row)
                        <div>
                            <div class="flex justify-between text-sm"><span>{{ $row->name }}</span><span class="font-semibold tabular-nums">TSh {{ number_format((float) $row->amount) }}</span></div>
                            <div class="mt-1 h-2 rounded-full bg-slate-100 dark:bg-slate-800"><div class="h-2 rounded-full bg-primary" style="width: {{ round((float) $row->amount / $methodTotal * 100) }}%"></div></div>
                        </div>
                    @empty
                        <p class="text-sm text-slate-500">Hakuna malipo.</p>
                    @endforelse
                </div>
            </x-card>
            <x-card>
                <h3 class="mb-3 font-semibold">Huduma zilizoingiza zaidi</h3>
                <ol class="space-y-2 text-sm">
                    @forelse($topServices as $row)
                        <li class="flex items-center justify-between gap-3">
                            <span class="min-w-0"><span class="block truncate">{{ $row->name }}</span><span class="text-xs text-slate-500">{{ $categoryLabels[$row->item_type] ?? $row->item_type }} · mara {{ $row->times }}</span></span>
                            <span class="shrink-0 font-semibold tabular-nums">TSh {{ number_format((float) $row->amount) }}</span>
                        </li>
                    @empty
                        <li class="text-slate-500">Hakuna huduma iliyolipiwa.</li>
                    @endforelse
                </ol>
            </x-card>
        </div>
    </div>
</div>
