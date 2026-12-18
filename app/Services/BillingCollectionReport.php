<?php

namespace App\Services;

use App\Models\Patient;
use App\Models\PaymentAllocation;
use App\Models\PaymentMethod;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Money collected per paid service line, filtered by period, service type and
 * payment method. Shared by the billing dashboard, its report page and exports
 * so all three always agree.
 */
class BillingCollectionReport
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

    /**
     * @param  array<string, mixed>  $input
     * @return array{period: string, from: ?string, to: ?string, category: string, method: string, cashier: string, search: string}
     */
    public static function normalize(array $input): array
    {
        $date = fn ($value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value : null;
        $period = is_string($input['period'] ?? null) && array_key_exists($input['period'], self::PERIODS) ? $input['period'] : 'today';
        $category = is_string($input['category'] ?? null) && array_key_exists($input['category'], self::CATEGORIES) ? $input['category'] : '';
        $method = is_string($input['method'] ?? null) && ctype_digit($input['method']) ? $input['method'] : '';
        $from = $date($input['from'] ?? null);
        $to = $date($input['to'] ?? null);
        $cashier = is_string($input['cashier'] ?? null) && ctype_digit($input['cashier']) ? $input['cashier'] : '';
        $search = is_string($input['search'] ?? null) ? mb_substr(trim($input['search']), 0, 80) : '';

        if ($period === 'custom') {
            $from ??= today()->toDateString();
            $to ??= $from;
            if ($to < $from) {
                [$from, $to] = [$to, $from];
            }
        }

        return compact('period', 'from', 'to', 'category', 'method', 'cashier', 'search');
    }

    /**
     * @param  array{period: string, from: ?string, to: ?string}  $filters
     * @return array{0: Carbon, 1: Carbon}
     */
    public static function range(array $filters): array
    {
        return match ($filters['period']) {
            'yesterday' => [today()->subDay()->startOfDay(), today()->subDay()->endOfDay()],
            'week' => [today()->startOfWeek(), today()->endOfDay()],
            'month' => [today()->startOfMonth(), today()->endOfDay()],
            'custom' => [
                Carbon::parse($filters['from'] ?: today())->startOfDay(),
                Carbon::parse($filters['to'] ?: $filters['from'] ?: today())->endOfDay(),
            ],
            default => [today()->startOfDay(), today()->endOfDay()],
        };
    }

    /** Confirmed, unreversed allocations in the period. */
    public static function allocations(array $filters, bool $withCategory = true): Builder
    {
        [$start, $end] = self::range($filters);

        return PaymentAllocation::query()
            ->join('payments', 'payments.id', '=', 'payment_allocations.payment_id')
            ->join('invoice_items', 'invoice_items.id', '=', 'payment_allocations.invoice_item_id')
            ->where('payments.facility_id', currentFacility()?->id)
            ->where('payments.status', 'confirmed')
            ->whereNull('payments.reversed_at')
            ->whereNull('payments.deleted_at')
            ->whereNull('payment_allocations.reversed_at')
            ->whereBetween('payments.payment_date', [$start, $end])
            ->when($withCategory && $filters['category'] !== '', fn ($query) => $query->where('invoice_items.item_type', $filters['category']))
            ->when($filters['method'] !== '', fn ($query) => $query->where('payments.payment_method_id', (int) $filters['method']))
            ->when(($filters['cashier'] ?? '') !== '', fn ($query) => $query->where('payments.received_by', (int) $filters['cashier']))
            ->when(($filters['search'] ?? '') !== '', function ($query) use ($filters): void {
                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $filters['search']).'%';
                $query->where(fn ($q) => $q
                    ->where('invoice_items.description_snapshot', 'like', $like)
                    ->orWhere('invoice_items.description', 'like', $like)
                    ->orWhere('payments.payment_number', 'like', $like)
                    ->orWhereIn('payments.id', fn ($sub) => $sub->select('payment_id')->from('receipts')->where('receipt_number', 'like', $like))
                    ->orWhereIn('payments.patient_id', fn ($sub) => $sub->select('id')->from('patients')
                        ->where(fn ($p) => $p->where('first_name', 'like', $like)->orWhere('last_name', 'like', $like)->orWhere('patient_number', 'like', $like)->orWhere('primary_phone', 'like', $like))));
            });
    }

    /** "Ripoti ya Procedure · Leo (18/12/2026)". */
    public static function title(array $filters): string
    {
        $what = $filters['category'] !== '' ? self::CATEGORIES[$filters['category']] : 'Makusanyo yote';

        return 'Ripoti ya '.$what.' · '.self::periodText($filters);
    }

    public static function periodText(array $filters): string
    {
        [$start, $end] = self::range($filters);
        $dates = $start->isSameDay($end) ? $start->format('d/m/Y') : $start->format('d/m/Y').' – '.$end->format('d/m/Y');

        return $filters['period'] === 'custom' ? $dates : self::PERIODS[$filters['period']].' ('.$dates.')';
    }

    /** Staff who received payments at this facility, for the cashier filter. */
    public static function cashiers(): Collection
    {
        return User::query()
            ->whereIn('id', fn ($query) => $query->select('received_by')->from('payments')->where('facility_id', currentFacility()?->id)->distinct())
            ->orderBy('name')
            ->get(['id', 'name']);
    }

    public static function methodName(array $filters): ?string
    {
        return $filters['method'] === '' ? null : PaymentMethod::query()->forCurrentFacility()->whereKey((int) $filters['method'])->value('name');
    }

    /** @return array{amount: float, lines: int, payments: int, patients: int} */
    public static function summary(array $filters): array
    {
        $row = self::allocations($filters)
            ->selectRaw('SUM(payment_allocations.allocated_amount) as amount, COUNT(DISTINCT payment_allocations.invoice_item_id) as line_count, COUNT(DISTINCT payment_allocations.payment_id) as payments, COUNT(DISTINCT payments.patient_id) as patients')
            ->first();

        return [
            'amount' => (float) ($row?->amount ?? 0),
            'lines' => (int) ($row?->line_count ?? 0),
            'payments' => (int) ($row?->payments ?? 0),
            'patients' => (int) ($row?->patients ?? 0),
        ];
    }

    /** Totals per service name, highest first. */
    public static function byService(array $filters): Collection
    {
        return self::allocations($filters)
            ->selectRaw('COALESCE(invoice_items.description_snapshot, invoice_items.description) as name, invoice_items.item_type as item_type, COUNT(DISTINCT payment_allocations.invoice_item_id) as times, SUM(invoice_items.quantity) as quantity, SUM(payment_allocations.allocated_amount) as amount')
            ->groupBy('name', 'invoice_items.item_type')
            ->orderByDesc('amount')
            ->get();
    }

    /** Detail rows query (one per paid service line), newest first. */
    public static function lineQuery(array $filters): Builder
    {
        return self::allocations($filters)
            ->leftJoin('payment_methods', 'payment_methods.id', '=', 'payments.payment_method_id')
            ->select([
                'payment_allocations.id',
                'payment_allocations.allocated_amount as amount',
                'payments.id as payment_id',
                'payments.payment_number',
                'payments.payment_date',
                'payments.patient_id',
                'payments.invoice_id',
                'payments.received_by',
                'payment_methods.name as method_name',
                'invoice_items.item_type',
                'invoice_items.quantity',
            ])
            ->selectRaw('COALESCE(invoice_items.description_snapshot, invoice_items.description) as service_name')
            ->selectSub(fn ($query) => $query->from('receipts')->select('receipt_number')->whereColumn('receipts.payment_id', 'payments.id')->whereNull('receipts.original_receipt_id')->orderBy('receipts.id')->limit(1), 'receipt_number')
            ->orderByDesc('payments.payment_date')
            ->orderByDesc('payment_allocations.id');
    }

    /** Attach patient and cashier names to detail rows without N+1 queries. */
    public static function hydrate(Collection $rows): Collection
    {
        $patients = Patient::query()->whereIn('id', $rows->pluck('patient_id')->unique())->get()->keyBy('id');
        $cashiers = User::query()->whereIn('id', $rows->pluck('received_by')->unique())->pluck('name', 'id');

        return $rows->each(function ($row) use ($patients, $cashiers): void {
            $row->setAttribute('patient_name', $patients->get($row->patient_id)?->fullName() ?? '—');
            $row->setAttribute('patient_number', $patients->get($row->patient_id)?->patient_number);
            $row->setAttribute('cashier_name', $cashiers->get($row->received_by) ?? '—');
            $row->setAttribute('category_label', self::CATEGORIES[$row->item_type] ?? $row->item_type);
        });
    }

    /** Query-string parameters for links that keep the current filters. */
    public static function query(array $filters): array
    {
        return array_filter([
            'period' => $filters['period'] === 'today' ? null : $filters['period'],
            'from' => $filters['period'] === 'custom' ? $filters['from'] : null,
            'to' => $filters['period'] === 'custom' ? $filters['to'] : null,
            'category' => $filters['category'] ?: null,
            'method' => $filters['method'] ?: null,
            'cashier' => ($filters['cashier'] ?? '') ?: null,
            'search' => ($filters['search'] ?? '') ?: null,
        ]);
    }
}
