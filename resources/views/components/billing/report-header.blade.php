@props(['title', 'subtitle' => null, 'query' => [], 'back' => null])

{{-- Page title with PDF / Excel / Print actions that follow the current filters. --}}
<div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
    <div class="min-w-0">
        <x-breadcrumb :items="array_values(array_filter([
            ['label' => 'Dashibodi', 'url' => route('dashboard')],
            $back,
            ['label' => $title],
        ]))" />
        <h1 class="mt-2 text-2xl font-bold tracking-tight text-slate-950 sm:text-3xl dark:text-white">{{ $title }}</h1>
        @if ($subtitle)
            <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">{{ $subtitle }}</p>
        @endif
    </div>
    <div class="flex flex-wrap gap-2 lg:justify-end">
        <a href="{{ route('billing.dashboard.report.export', ['format' => 'pdf'] + $query) }}"
            class="inline-flex items-center gap-2 rounded-xl border border-rose-200 bg-white px-4 py-2.5 text-sm font-semibold text-rose-700 shadow-sm transition hover:bg-rose-50 dark:border-rose-900 dark:bg-slate-900 dark:text-rose-300 dark:hover:bg-rose-950/40">
            <span class="text-xs font-extrabold tracking-wide">PDF</span> Pakua PDF
        </a>
        <a href="{{ route('billing.dashboard.report.export', ['format' => 'csv'] + $query) }}"
            class="inline-flex items-center gap-2 rounded-xl border border-emerald-200 bg-white px-4 py-2.5 text-sm font-semibold text-emerald-700 shadow-sm transition hover:bg-emerald-50 dark:border-emerald-900 dark:bg-slate-900 dark:text-emerald-300 dark:hover:bg-emerald-950/40">
            <span class="text-xs font-extrabold tracking-wide">XLS</span> Pakua Excel
        </a>
        <a href="{{ route('billing.dashboard.report.export', ['format' => 'pdf', 'inline' => 1] + $query) }}" target="_blank" rel="noopener"
            class="inline-flex items-center gap-2 rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-semibold text-slate-700 shadow-sm transition hover:bg-slate-50 dark:border-slate-700 dark:bg-slate-900 dark:text-slate-200 dark:hover:bg-slate-800">
            <x-lucide-printer class="h-4 w-4" /> Print
        </a>
        {{ $slot }}
    </div>
</div>
