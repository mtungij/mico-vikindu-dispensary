<?php

namespace App\Livewire\Billing;

use App\Models\PaymentMethod;
use App\Services\BillingCollectionReport as Report;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Collections report for one filter set (for example: procedures, today),
 * with a per-service summary, every paid line and CSV/PDF downloads.
 */
class CollectionReport extends Component
{
    use WithPagination;

    #[Url]
    public string $period = 'today';

    #[Url]
    public ?string $from = null;

    #[Url]
    public ?string $to = null;

    #[Url]
    public string $category = '';

    #[Url(as: 'method')]
    public string $methodId = '';

    #[Url]
    public string $cashier = '';

    #[Url(as: 'q')]
    public string $search = '';

    /** details: every paid line; summary: totals per service only. */
    #[Url]
    public string $view = 'details';

    public function mount(): void
    {
        Gate::authorize('billing.view-dashboard');
        $this->normalizeFilters();
    }

    public function updated(string $property): void
    {
        // Picking a date means a custom range, whatever quick period was set.
        if (in_array($property, ['from', 'to'], true)) {
            $this->period = 'custom';
        }
        $this->normalizeFilters();
        $this->resetPage();
    }

    public function setPeriod(string $period): void
    {
        $this->period = $period;
        $this->from = $this->to = null;
        $this->normalizeFilters();
        $this->resetPage();
    }

    public function filters(): array
    {
        return Report::normalize([
            'period' => $this->period,
            'from' => $this->from,
            'to' => $this->to,
            'category' => $this->category,
            'method' => $this->methodId,
            'cashier' => $this->cashier,
            'search' => $this->search,
        ]);
    }

    public function render(): View
    {
        $filters = $this->filters();
        $lines = $this->view === 'summary' ? null : Report::lineQuery($filters)->paginate(50);
        if ($lines) {
            Report::hydrate($lines->getCollection());
        }

        return view('livewire.billing.collection-report', [
            'filters' => $filters,
            'title' => Report::title($filters),
            'periodText' => Report::periodText($filters),
            'methodName' => Report::methodName($filters),
            'summary' => Report::summary($filters),
            'services' => Report::byService($filters),
            'lines' => $lines,
            'methods' => PaymentMethod::query()->forCurrentFacility()->orderBy('name')->get(['id', 'name']),
            'cashiers' => Report::cashiers(),
            'range' => Report::range($filters),
            'query' => Report::query($filters),
        ])->layout('components.layouts.app', [
            'title' => 'Ripoti ya Makusanyo',
            'description' => Report::title($filters),
            'pageHeader' => false,
        ]);
    }

    private function normalizeFilters(): void
    {
        $filters = $this->filters();
        $this->period = $filters['period'];
        $this->from = $filters['from'];
        $this->to = $filters['to'];
        $this->category = $filters['category'];
        $this->methodId = $filters['method'];
        $this->cashier = $filters['cashier'];
        // Search is left as typed (Report trims it) so the input never jumps while typing.
        if ($filters['period'] !== 'custom') {
            // Show the quick period's dates in the date inputs.
            [$start, $end] = Report::range($filters);
            $this->from = $start->toDateString();
            $this->to = $end->toDateString();
        }
        $this->view = in_array($this->view, ['details', 'summary'], true) ? $this->view : 'details';
    }
}
