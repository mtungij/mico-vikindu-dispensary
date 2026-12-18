<?php

namespace App\Livewire\Billing;

use App\Models\CashierSession;
use App\Models\InvoiceItem;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentMethod;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;

class Dashboard extends Component
{
    /** Invoice item types, in display order, with Swahili labels. */
    public const CATEGORIES = [
        'consultation' => 'Consultation',
        'laboratory_test' => 'Vipimo vya maabara',
        'medicine' => 'Dawa',
        'procedure' => 'Procedure',
        'registration' => 'Usajili',
        'dental_service' => 'Meno (Dental)',
        'rch_service' => 'RCH',
        'bed_rest' => 'Bed rest / Observation',
        'nursing_service' => 'Huduma za uuguzi',
        'administrative_service' => 'Huduma za utawala',
        'other' => 'Nyingine',
    ];

    public const PERIODS = [
        'today' => 'Leo',
        'yesterday' => 'Jana',
        'week' => 'Wiki hii',
        'month' => 'Mwezi huu',
        'custom' => 'Chagua tarehe',
    ];

    public const FOCUSES = ['collected', 'outstanding', 'partial', 'sessions'];

    private const INACTIVE_ITEM_STATUSES = ['cancelled', 'reversed', 'non_billable'];

    private const DETAIL_LIMIT = 50;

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
    public string $focus = 'collected';

    public function mount(): void
    {
        Gate::authorize('billing.view-dashboard');
        $this->normalizeFilters();
    }

    public function updated(): void
    {
        $this->normalizeFilters();
    }

    public function setFocus(string $focus): void
    {
        $this->focus = in_array($focus, self::FOCUSES, true) ? $focus : 'collected';
    }

    public function setCategory(string $category): void
    {
        $this->category = $this->category === $category ? '' : $category;
        $this->normalizeFilters();
    }

    public function resetFilters(): void
    {
        $this->reset(['period', 'from', 'to', 'category', 'methodId']);
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public function range(): array
    {
        return match ($this->period) {
            'yesterday' => [today()->subDay()->startOfDay(), today()->subDay()->endOfDay()],
            'week' => [today()->startOfWeek(), today()->endOfDay()],
            'month' => [today()->startOfMonth(), today()->endOfDay()],
            'custom' => [
                Carbon::parse($this->from ?: today())->startOfDay(),
                Carbon::parse($this->to ?: $this->from ?: today())->endOfDay(),
            ],
            default => [today()->startOfDay(), today()->endOfDay()],
        };
    }

    public function render(): View
    {
        $user = auth()->user();
        [$start, $end] = $this->range();

        $collectedByCategory = $this->allocations(withCategory: false)
            ->selectRaw('invoice_items.item_type as item_type, SUM(payment_allocations.allocated_amount) as amount, COUNT(DISTINCT payment_allocations.payment_id) as payments')
            ->groupBy('invoice_items.item_type')
            ->get()
            ->keyBy('item_type');

        $collected = $this->allocations()
            ->selectRaw('SUM(payment_allocations.allocated_amount) as amount, COUNT(DISTINCT payment_allocations.payment_id) as payments, COUNT(DISTINCT payments.patient_id) as patients')
            ->first();

        $outstanding = $this->unpaidItems()
            ->selectRaw('SUM(invoice_items.patient_amount - invoice_items.paid_amount) as amount, COUNT(*) as items, COUNT(DISTINCT invoice_items.invoice_id) as invoices')
            ->first();

        $partial = $this->unpaidItems()->where('invoice_items.paid_amount', '>', 0)
            ->selectRaw('COUNT(*) as items, SUM(invoice_items.patient_amount - invoice_items.paid_amount) as amount')
            ->first();

        $openSessions = CashierSession::query()->where('facility_id', currentFacility()?->id)->where('status', 'open');

        $byMethod = $this->allocations()
            ->join('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')
            ->selectRaw('payment_methods.name as name, SUM(payment_allocations.allocated_amount) as amount, COUNT(DISTINCT payment_allocations.payment_id) as payments')
            ->groupBy('payment_methods.name')
            ->orderByDesc('amount')
            ->get();

        $topServices = $this->allocations()
            ->selectRaw('COALESCE(invoice_items.description_snapshot, invoice_items.description) as name, invoice_items.item_type as item_type, SUM(payment_allocations.allocated_amount) as amount, COUNT(DISTINCT payment_allocations.invoice_item_id) as times')
            ->groupBy('name', 'invoice_items.item_type')
            ->orderByDesc('amount')
            ->limit(8)
            ->get();

        $categories = collect(self::CATEGORIES)
            ->filter(fn ($label, $type) => in_array($type, ['consultation', 'laboratory_test', 'medicine', 'procedure'], true)
                || $collectedByCategory->has($type) || $this->category === $type)
            ->map(fn ($label, $type) => [
                'label' => $label,
                'amount' => (float) ($collectedByCategory->get($type)?->amount ?? 0),
                'payments' => (int) ($collectedByCategory->get($type)?->payments ?? 0),
            ]);

        return view('livewire.billing.dashboard', [
            'start' => $start,
            'end' => $end,
            'cards' => [
                'collected' => ['label' => 'Fedha iliyokusanywa', 'value' => 'TSh '.number_format((float) ($collected?->amount ?? 0)), 'hint' => ((int) ($collected?->payments ?? 0)).' malipo · '.((int) ($collected?->patients ?? 0)).' wagonjwa', 'icon' => 'banknote', 'tone' => 'emerald'],
                'outstanding' => ['label' => 'Madeni yasiyolipwa', 'value' => 'TSh '.number_format((float) ($outstanding?->amount ?? 0)), 'hint' => ((int) ($outstanding?->items ?? 0)).' huduma · '.((int) ($outstanding?->invoices ?? 0)).' bili', 'icon' => 'hourglass', 'tone' => 'rose'],
                'partial' => ['label' => 'Zilizolipwa kiasi', 'value' => number_format((int) ($partial?->items ?? 0)), 'hint' => 'Zimebaki TSh '.number_format((float) ($partial?->amount ?? 0)), 'icon' => 'circle-dashed', 'tone' => 'amber'],
                'sessions' => ['label' => 'Cashier sessions wazi', 'value' => number_format($openSessions->count()), 'hint' => 'Zamu zinazoendelea sasa', 'icon' => 'wallet', 'tone' => 'sky'],
            ],
            'categories' => $categories,
            'byMethod' => $byMethod,
            'topServices' => $topServices,
            'methods' => PaymentMethod::query()->forCurrentFacility()->orderBy('name')->get(['id', 'name']),
            'details' => $this->details(),
            'canOpenInvoices' => (bool) $user?->can('billing.view-queue') || (bool) $user?->can('billing.receive-payment'),
            'reportsUrl' => $user?->can('billing.reports.view') ? route('reports.billing.payments') : null,
        ])->layout('components.layouts.app', [
            'title' => 'Billing Dashboard',
            'description' => 'Muhtasari wa malipo, madeni na cashier sessions.',
        ]);
    }

    private function details(): Collection
    {
        return match ($this->focus) {
            'outstanding', 'partial' => $this->unpaidItems()
                ->when($this->focus === 'partial', fn ($query) => $query->where('invoice_items.paid_amount', '>', 0))
                ->select('invoice_items.*')
                ->with(['invoice.patient'])
                ->latest('invoice_items.created_at')
                ->limit(self::DETAIL_LIMIT)
                ->get(),
            'sessions' => CashierSession::query()
                ->where('facility_id', currentFacility()?->id)
                ->where('status', 'open')
                ->with('cashier')
                ->latest('opened_at')
                ->get(),
            default => $this->collectedPayments(),
        };
    }

    /** Payments in the period, with the amount that matches the active filters. */
    private function collectedPayments(): Collection
    {
        $amounts = $this->allocations()
            ->selectRaw('payment_allocations.payment_id as payment_id, SUM(payment_allocations.allocated_amount) as amount')
            ->groupBy('payment_allocations.payment_id')
            ->orderByDesc('payment_allocations.payment_id')
            ->limit(self::DETAIL_LIMIT)
            ->pluck('amount', 'payment_id');

        return Payment::query()
            ->whereIn('id', $amounts->keys())
            ->with(['invoice.patient', 'method', 'receivedBy', 'receipt', 'allocations.invoiceItem'])
            ->orderByDesc('payment_date')
            ->orderByDesc('id')
            ->get()
            ->each(fn (Payment $payment) => $payment->setAttribute('filtered_amount', (float) $amounts[$payment->id]));
    }

    private function allocations(bool $withCategory = true): Builder
    {
        [$start, $end] = $this->range();

        return PaymentAllocation::query()
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->join('invoice_items', 'invoice_items.id', '=', 'payment_allocations.invoice_item_id')
            ->where('payments.facility_id', currentFacility()?->id)
            ->where('payments.status', 'confirmed')
            ->whereNull('payments.reversed_at')
            ->whereNull('payments.deleted_at')
            ->whereNull('payment_allocations.reversed_at')
            ->whereBetween('payments.payment_date', [$start, $end])
            ->when($withCategory && $this->category !== '', fn ($query) => $query->where('invoice_items.item_type', $this->category))
            ->when($this->methodId !== '', fn ($query) => $query->where('payments.payment_method_id', (int) $this->methodId));
    }

    private function unpaidItems(): Builder
    {
        [$start, $end] = $this->range();

        return InvoiceItem::query()
            ->where('invoice_items.facility_id', currentFacility()?->id)
            ->whereNotIn('invoice_items.status', self::INACTIVE_ITEM_STATUSES)
            ->whereColumn('invoice_items.paid_amount', '<', 'invoice_items.patient_amount')
            ->whereBetween('invoice_items.created_at', [$start, $end])
            ->when($this->category !== '', fn ($query) => $query->where('invoice_items.item_type', $this->category));
    }

    private function normalizeFilters(): void
    {
        $this->period = array_key_exists($this->period, self::PERIODS) ? $this->period : 'today';
        $this->category = array_key_exists($this->category, self::CATEGORIES) ? $this->category : '';
        $this->methodId = ctype_digit($this->methodId) ? $this->methodId : '';
        $this->focus = in_array($this->focus, self::FOCUSES, true) ? $this->focus : 'collected';
        foreach (['from', 'to'] as $field) {
            if ($this->{$field} !== null && $this->{$field} !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $this->{$field})) {
                $this->{$field} = null;
            }
        }
        if ($this->period === 'custom') {
            $this->from ??= today()->toDateString();
            $this->to ??= $this->from;
            if ($this->to < $this->from) {
                [$this->from, $this->to] = [$this->to, $this->from];
            }
        }
    }
}
