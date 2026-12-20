<?php

namespace App\Services;

use App\Models\FacilitySetting;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\PrescriptionItem;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentConfirmationService
{
    public function __construct(
        private readonly BillingNumberService $numbers,
        private readonly InvoiceStatusService $statuses,
        private readonly ReceiptService $receipts,
        private readonly CashierSessionService $sessions,
        private readonly BillingAuditService $audit,
        private readonly BillingWorkflowService $workflow,
    ) {}

    public function confirmPayment(Invoice $invoice, PaymentMethod $method, float $amount, $actor, array $data = []): Payment
    {
        $visitId = $invoice->visit_id;
        $facilityId = currentFacility()?->id;
        abort_unless($invoice->facility_id === $facilityId && $actor->belongsToCurrentFacility(), 403);

        return DB::transaction(function () use ($invoice, $method, $amount, $actor, $data, $visitId, $facilityId): Payment {
            // Laboratory release and order creation also lock the visit before billing or laboratory rows.
            if ($visitId !== null) {
                Visit::query()->where('facility_id', $facilityId)->lockForUpdate()->findOrFail($visitId);
            }
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($invoice->id);
            if ($invoice->visit_id !== $visitId) {
                throw ValidationException::withMessages(['invoice' => 'The invoice visit changed. Refresh the invoice and try again.']);
            }
            abort_unless($invoice->facility_id === $facilityId, 403);
            abort_unless(
                $actor->can('billing.receive-payment') && $actor->can('billing.confirm-payment'),
                403
            );
            $items = $invoice->items()->orderBy('id')->lockForUpdate()->get();
            if ($items->contains(fn ($item) => $item->facility_id !== null && $item->facility_id !== $invoice->facility_id)) {
                throw ValidationException::withMessages(['allocations' => 'Every selected item must belong to this invoice and facility.']);
            }

            $this->statuses->recalculate($invoice);
            $invoice = $invoice->refresh();

            $existing = $this->existingRetry($invoice, $method, $amount, $data);
            if ($existing) {
                return $existing;
            }

            $invoice = $this->statuses->ensureCanReceivePayment($invoice, false);

            if (! is_finite($amount) || $amount <= 0 || abs($amount - round($amount, 2)) > 0.000001) {
                throw ValidationException::withMessages(['amount' => 'Kiasi cha malipo lazima kiwe zaidi ya sifuri.']);
            }
            if ((float) $invoice->balance_amount <= 0) {
                throw ValidationException::withMessages(['amount' => 'Invoice hii tayari imelipwa kikamilifu.']);
            }
            if ($amount < (float) $invoice->balance_amount && ! $actor->can('billing.receive-partial-payment')) {
                throw ValidationException::withMessages(['amount' => 'Huna ruhusa ya kupokea malipo ya sehemu.']);
            }
            if ($amount > (float) $invoice->balance_amount && ! $this->setting('billing_allow_overpayment', false)) {
                throw ValidationException::withMessages(['amount' => 'Malipo hayawezi kuzidi salio la invoice.']);
            }
            if (! $method->is_active || ($method->facility_id !== null && $method->facility_id !== $invoice->facility_id)) {
                throw ValidationException::withMessages(['payment_method_id' => 'Njia ya malipo haipatikani kwa facility hii.']);
            }
            if ($method->requires_reference && blank($data['transaction_reference'] ?? null)) {
                throw ValidationException::withMessages(['transaction_reference' => 'Reference ya malipo inahitajika.']);
            }

            $session = $this->sessions->getActiveSession($actor, currentFacility());
            $balanceBefore = round((float) $invoice->balance_amount, 2);

            $payment = Payment::query()->create([
                'facility_id' => $invoice->facility_id,
                'patient_id' => $invoice->patient_id,
                'visit_id' => $invoice->visit_id,
                'invoice_id' => $invoice->id,
                'cashier_session_id' => $session?->id,
                'payment_number' => $this->numbers->payment($invoice->facility_id),
                'payment_method_id' => $method->id,
                'amount' => $amount,
                'currency' => $invoice->currency,
                'transaction_reference' => $data['transaction_reference'] ?? null,
                'idempotency_key' => $data['idempotency_key'] ?? null,
                'payer_name' => $data['payer_name'] ?? null,
                'payer_phone' => $data['payer_phone'] ?? null,
                'bank_name' => $data['bank_name'] ?? null,
                'card_last_four' => $data['card_last_four'] ?? null,
                'payment_date' => now(),
                'status' => 'confirmed',
                'received_by' => $actor->id,
                'confirmed_by' => $actor->id,
                'confirmed_at' => now(),
                'notes' => $data['notes'] ?? null,
                'metadata' => [
                    ...(array) ($data['metadata'] ?? []),
                    'allocation_mode' => array_key_exists('allocations', $data) ? 'explicit' : 'automatic',
                    'invoice_balance_before' => number_format($balanceBefore, 2, '.', ''),
                    'invoice_balance_after' => number_format(max(0, $balanceBefore - $amount), 2, '.', ''),
                ],
            ]);

            if (array_key_exists('allocations', $data)) {
                $this->allocateExplicitly($payment, $invoice, $amount, $actor, $data['allocations']);
            } else {
                $this->allocateToItems($payment, $invoice, $amount, $actor);
            }
            $invoice = $this->statuses->recalculate($invoice);
            $this->receipts->createForPayment($payment);
            $this->audit->record('payment_confirmed', $payment, [
                'payment_id' => $payment->id,
                'invoice_id' => $invoice->id,
                'patient_id' => $invoice->patient_id,
                'amount' => (float) $payment->amount,
                'payment_method_id' => $method->id,
                'payment_method' => $method->name,
                'received_by' => $actor->id,
                'received_by_name' => $actor->name,
                'payment_date' => $payment->payment_date?->toISOString(),
                'facility_id' => $invoice->facility_id,
                'cashier_session_id' => $payment->cashier_session_id,
                'invoice_item_allocations' => $payment->allocations()
                    ->whereNotNull('invoice_item_id')
                    ->get(['invoice_item_id', 'allocated_amount'])
                    ->map(fn ($allocation) => [
                        'invoice_item_id' => $allocation->invoice_item_id,
                        'allocated_amount' => (string) $allocation->allocated_amount,
                    ])->all(),
            ]);

            $this->workflow->releasePaidInvoice($invoice->refresh(), $actor);
            app(PrescriptionBillingService::class)->releasePaidInvoice($invoice->refresh(), $actor);
            app(LaboratoryPaymentReleaseService::class)->releaseForInvoice($invoice->refresh(), $actor);
            app(ProcedureOrderService::class)->releasePaidInvoice($invoice->refresh(), $actor);
            $settlement = app(BillingOnlySettlementService::class);
            if ($invoice->visit && $settlement->applies($invoice->visit) && ($invoice->visit->clinicalEncounters()->exists()
                || app(ReceptionDirectProcedureService::class)->isDirectVisit($invoice->visit))) {
                // After the doctor, or for procedures charged at reception: settle what was
                // paid and close the visit once nothing is owed.
                $settlement->settlePaidWork($invoice->visit, $actor);
                app(VisitClosureService::class)->evaluate($invoice->visit->refresh(), $actor);
            }

            return $payment->refresh();
        });
    }

    protected function setting(string $key, bool $default): bool
    {
        $value = FacilitySetting::query()->where('facility_id', currentFacility()?->id)->where('key', $key)->value('value');

        return $value === null ? $default : filter_var($value, FILTER_VALIDATE_BOOL);
    }

    private function existingRetry(Invoice $invoice, PaymentMethod $method, float $amount, array $data): ?Payment
    {
        $query = Payment::query()->where('facility_id', $invoice->facility_id)->where('status', 'confirmed');
        if (filled($data['idempotency_key'] ?? null)) {
            $existing = (clone $query)->where('idempotency_key', $data['idempotency_key'])->lockForUpdate()->first();
        } elseif (filled($data['transaction_reference'] ?? null)) {
            $existing = (clone $query)
                ->where('payment_method_id', $method->id)
                ->where('transaction_reference', $data['transaction_reference'])
                ->lockForUpdate()
                ->first();
        } else {
            return null;
        }
        if (! $existing) {
            return null;
        }
        if ($existing->invoice_id !== $invoice->id || abs((float) $existing->amount - $amount) > 0.005) {
            throw ValidationException::withMessages(['payment' => 'This payment reference was already used for a different payment.']);
        }

        if ($existing->payment_method_id !== $method->id) {
            throw ValidationException::withMessages(['payment' => 'This payment reference was already used with another method.']);
        }
        if (array_key_exists('allocations', $data)) {
            $requested = $this->normalizeAllocations($data['allocations']);
            $stored = $existing->allocations()->whereNotNull('invoice_item_id')->get()
                ->mapWithKeys(fn ($row) => [$row->invoice_item_id => number_format((float) $row->allocated_amount, 2, '.', '')])->all();
            ksort($stored);
            if ($requested !== $stored) {
                throw ValidationException::withMessages(['allocations' => 'This payment reference was already used with a different item selection.']);
            }
        }

        return $existing;
    }

    private function normalizeAllocations(mixed $allocations): array
    {
        if (! is_array($allocations) || $allocations === []) {
            throw ValidationException::withMessages(['allocations' => 'Select at least one outstanding item.']);
        }
        $normalized = [];
        foreach ($allocations as $id => $value) {
            if (! ctype_digit((string) $id) || (int) $id <= 0 || ! is_numeric($value)
                || ! is_finite((float) $value) || (float) $value <= 0
                || abs((float) $value - round((float) $value, 2)) > 0.000001) {
                throw ValidationException::withMessages(['allocations' => 'Each selected item requires a positive amount with at most two decimal places.']);
            }
            if (array_key_exists((int) $id, $normalized)) {
                throw ValidationException::withMessages(['allocations' => 'Duplicate item allocation.']);
            }
            $normalized[(int) $id] = number_format((float) $value, 2, '.', '');
        }
        ksort($normalized);

        return $normalized;
    }

    private function allocateExplicitly(Payment $payment, Invoice $invoice, float $amount, $actor, mixed $allocations): void
    {
        $allocations = $this->normalizeAllocations($allocations);
        $total = array_sum(array_map(fn ($value) => (int) round((float) $value * 100), $allocations));
        if ($total !== (int) round($amount * 100)) {
            throw ValidationException::withMessages(['allocations' => 'Selected total must equal the amount received.']);
        }
        $items = $invoice->items()
            ->whereIn('id', array_keys($allocations))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->keyBy('id');
        if ($items->count() !== count($allocations)) {
            throw ValidationException::withMessages(['allocations' => 'Every selected item must belong to this invoice and facility.']);
        }
        foreach ($allocations as $id => $allocated) {
            $item = $items[$id];
            $balance = round((float) $item->patient_amount - (float) $item->paid_amount, 2);
            if (in_array($item->status, ['cancelled', 'reversed', 'non_billable'], true)
                || $balance <= 0 || (float) $allocated > $balance) {
                throw ValidationException::withMessages(['allocations' => "{$item->description}: allocation exceeds the payable balance or the item is inactive."]);
            }
            $payment->allocations()->create([
                'facility_id' => $invoice->facility_id,
                'invoice_id' => $invoice->id,
                'invoice_item_id' => $id,
                'allocated_amount' => $allocated,
                'allocation_type' => 'invoice_item',
                'allocated_by' => $actor->id,
                'allocated_at' => now(),
            ]);
            $item->update(['paid_amount' => round((float) $item->paid_amount + (float) $allocated, 2)]);
        }
    }

    private function allocateToItems(Payment $payment, Invoice $invoice, float $amount, $actor): void
    {
        $remaining = $amount;
        $items = $invoice->items()
            ->whereNotIn('status', ['cancelled', 'reversed', 'non_billable'])
            ->orderByRaw('case when reference_type = ? then 0 else 1 end', [PrescriptionItem::class])
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($items as $item) {
            if ($remaining <= 0.005) {
                break;
            }
            $outstanding = max(0, (float) $item->patient_amount - (float) $item->paid_amount);
            $allocated = min($remaining, $outstanding);
            if ($allocated <= 0) {
                continue;
            }
            $payment->allocations()->create([
                'facility_id' => $invoice->facility_id,
                'invoice_id' => $invoice->id,
                'invoice_item_id' => $item->id,
                'allocated_amount' => $allocated,
                'allocation_type' => 'invoice_item',
                'allocated_by' => $actor->id,
                'allocated_at' => now(),
            ]);
            $item->update(['paid_amount' => (float) $item->paid_amount + $allocated]);
            $remaining -= $allocated;
        }

        if ($remaining > 0.005) {
            $payment->allocations()->create([
                'facility_id' => $invoice->facility_id,
                'invoice_id' => $invoice->id,
                'allocated_amount' => $remaining,
                'allocation_type' => 'invoice',
                'allocated_by' => $actor->id,
                'allocated_at' => now(),
            ]);
        }
    }
}
