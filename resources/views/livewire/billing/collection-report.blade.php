@php
    $categories = \App\Services\BillingCollectionReport::CATEGORIES;
    $periods = \App\Services\BillingCollectionReport::PERIODS;
    $qty = fn ($value) => rtrim(rtrim(number_format((float) $value, 2, '.', ','), '0'), '.');
    $pill = 'rounded-full border px-3 py-1.5 text-sm font-medium transition';
    $pillOn = 'border-primary bg-primary text-white';
    $pillOff = 'border-slate-300 text-slate-700 hover:bg-slate-50 dark:border-slate-700 dark:text-slate-200 dark:hover:bg-slate-800';
    $field = 'h-11 rounded-xl border border-slate-200 bg-white px-3.5 text-sm text-slate-800 shadow-sm outline-none focus:border-primary focus:ring-2 focus:ring-primary/20 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-100';
@endphp

<div class="space-y-5">
    <x-billing.report-header :title="$title" :query="$query" :back="['label' => 'Billing dashboard', 'url' => route('billing.dashboard', $query)]"
        subtitle="Kila huduma iliyolipiwa kwa kipindi na filters ulizochagua." />

    {{-- Filters --}}
    <div class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-card-dark">
        <div class="flex flex-wrap gap-2">
            <input type="search" wire:model.live.debounce.400ms="search" placeholder="Mgonjwa, huduma, risiti..." aria-label="Tafuta"
                class="{{ $field }} w-full bg-slate-50 sm:w-56 dark:bg-slate-800/60">
            <select wire:model.live="view" aria-label="Mwonekano" class="{{ $field }} w-40">
                <option value="details">Kila huduma</option>
                <option value="summary">Muhtasari tu</option>
            </select>
            <select wire:model.live="category" aria-label="Aina ya huduma" class="{{ $field }} w-48">
                <option value="">Huduma zote</option>
                @foreach($categories as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach
            </select>
            <select wire:model.live="methodId" aria-label="Njia ya malipo" class="{{ $field }} w-44">
                <option value="">Njia zote za malipo</option>
                @foreach($methods as $method)<option value="{{ $method->id }}">{{ $method->name }}</option>@endforeach
            </select>
            <select wire:model.live="cashier" aria-label="Cashier" class="{{ $field }} w-44">
                <option value="">Cashiers wote</option>
                @foreach($cashiers as $user)<option value="{{ $user->id }}">{{ $user->name }}</option>@endforeach
            </select>
        </div>
        <div class="mt-2 flex flex-wrap items-center gap-2">
            <input type="date" wire:model.live="from" aria-label="Kuanzia" class="{{ $field }} w-40">
            <input type="date" wire:model.live="to" aria-label="Hadi" class="{{ $field }} w-40">
            <div class="flex flex-wrap gap-1.5">
                @foreach(['today' => 'Leo', 'yesterday' => 'Jana', 'week' => 'Wiki hii', 'month' => 'Mwezi huu'] as $value => $label)
                    <button type="button" wire:click="setPeriod('{{ $value }}')" @class(['rounded-lg px-3 py-2 text-xs font-semibold transition',
                        'bg-primary text-white' => $period === $value,
                        'bg-slate-100 text-slate-600 hover:bg-slate-200 dark:bg-slate-800 dark:text-slate-300' => $period !== $value])>{{ $label }}</button>
                @endforeach
            </div>
            <span wire:loading.delay.long class="text-sm text-primary">Inapakia…</span>
        </div>
    </div>

    {{-- Summary --}}
    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
        @foreach([
            ['Jumla iliyokusanywa', 'TSh '.number_format($summary['amount']), 'banknote'],
            ['Huduma zilizolipiwa', number_format($summary['lines']), 'list-checks'],
            ['Malipo', number_format($summary['payments']), 'receipt'],
            ['Wagonjwa', number_format($summary['patients']), 'users'],
        ] as [$label, $value, $icon])
            <div class="rounded-lg border border-slate-200 bg-white p-4 shadow-sm dark:border-slate-800 dark:bg-card-dark">
                <div class="flex items-start justify-between gap-3">
                    <p class="text-sm font-medium text-slate-500">{{ $label }}</p>
                    <span class="rounded-md bg-primary/10 p-2 text-primary"><x-dynamic-component :component="'lucide-'.$icon" class="h-4 w-4" /></span>
                </div>
                <p class="mt-2 text-2xl font-bold tabular-nums text-slate-900 dark:text-slate-100">{{ $value }}</p>
            </div>
        @endforeach
    </div>

    {{-- Per service --}}
    <x-card>
        <h3 class="mb-3 font-semibold">Muhtasari kwa huduma</h3>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[32rem] text-sm">
                <thead class="text-left text-xs uppercase tracking-wide text-slate-500">
                    <tr class="border-b border-slate-200 dark:border-slate-700">
                        <th class="py-2 pr-3">Huduma</th>
                        @if($category === '')<th class="py-2 pr-3">Aina</th>@endif
                        <th class="py-2 pr-3 text-right">Mara</th>
                        <th class="py-2 pr-3 text-right">Idadi</th>
                        <th class="py-2 text-right">Kiasi (TSh)</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    @forelse($services as $row)
                        <tr>
                            <td class="py-2 pr-3 font-medium">{{ $row->name }}</td>
                            @if($category === '')<td class="py-2 pr-3 text-slate-500">{{ $categories[$row->item_type] ?? $row->item_type }}</td>@endif
                            <td class="py-2 pr-3 text-right tabular-nums">{{ number_format((int) $row->times) }}</td>
                            <td class="py-2 pr-3 text-right tabular-nums">{{ $qty($row->quantity) }}</td>
                            <td class="py-2 text-right font-semibold tabular-nums">{{ number_format((float) $row->amount) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="py-8 text-center text-slate-500">Hakuna malipo kwa vigezo hivi.</td></tr>
                    @endforelse
                </tbody>
                @if($services->isNotEmpty())
                    <tfoot>
                        <tr class="border-t-2 border-slate-300 font-bold dark:border-slate-600">
                            <td class="py-2 pr-3" colspan="{{ $category === '' ? 4 : 3 }}">Jumla</td>
                            <td class="py-2 text-right tabular-nums">{{ number_format($summary['amount']) }}</td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </x-card>

    {{-- Every paid line --}}
    @if($lines)
    <x-card>
        <div class="mb-3 flex items-baseline justify-between gap-3">
            <h3 class="font-semibold">Malipo yote ({{ number_format($lines->total()) }})</h3>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full min-w-[48rem] text-sm">
                <thead class="text-left text-xs uppercase tracking-wide text-slate-500">
                    <tr class="border-b border-slate-200 dark:border-slate-700">
                        <th class="py-2 pr-3">Tarehe</th>
                        <th class="py-2 pr-3">Risiti</th>
                        <th class="py-2 pr-3">Mgonjwa</th>
                        <th class="py-2 pr-3">Huduma</th>
                        <th class="py-2 pr-3 text-right">Idadi</th>
                        <th class="py-2 pr-3">Njia</th>
                        <th class="py-2 pr-3">Cashier</th>
                        <th class="py-2 text-right">Kiasi (TSh)</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    @forelse($lines as $line)
                        <tr wire:key="line-{{ $line->id }}">
                            <td class="whitespace-nowrap py-2 pr-3 tabular-nums">{{ \Illuminate\Support\Carbon::parse($line->payment_date)->format('d/m/Y H:i') }}</td>
                            <td class="whitespace-nowrap py-2 pr-3">{{ $line->receipt_number ?? $line->payment_number }}</td>
                            <td class="py-2 pr-3">{{ $line->patient_name }}</td>
                            <td class="py-2 pr-3">{{ $line->service_name }}@if($category === '')<span class="block text-xs text-slate-500">{{ $line->category_label }}</span>@endif</td>
                            <td class="py-2 pr-3 text-right tabular-nums">{{ $qty($line->quantity) }}</td>
                            <td class="py-2 pr-3">{{ $line->method_name }}</td>
                            <td class="py-2 pr-3">{{ $line->cashier_name }}</td>
                            <td class="py-2 text-right font-semibold tabular-nums">{{ number_format((float) $line->amount) }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="py-8 text-center text-slate-500">Hakuna malipo kwa vigezo hivi.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $lines->links() }}</div>
    </x-card>
    @endif
</div>
