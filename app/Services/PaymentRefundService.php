<?php

namespace App\Services;

use App\Models\ActivityLog;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\PaymentAllocation;
use App\Models\PaymentRefund;
use App\Models\WorkflowSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Give back money for a paid medicine, procedure or laboratory test the patient no longer needs
 * (e.g. the test came back negative). An admin switches it on in workflow settings.
 * There is no approval step: whoever takes payments can refund, but only today's
 * payments, never more than was paid, and always with a reason.
 *
 * The item is reduced (or cancelled when fully returned), its payment allocation is
 * reversed for the refunded amount, and the invoice's refunded total grows, so
 * collections, the dashboard and the cashier's expected cash all drop by the refund.
 */
class PaymentRefundService
{
    public const REFUNDABLE_TYPES = ['medicine', 'procedure', 'laboratory_test'];

    public function __construct(
        private readonly BillingNumberService $numbers,
        private readonly InvoiceStatusService $statuses,
        private readonly CashierSessionService $sessions,
    ) {}

    public const SETTING_KEY = 'allow_payment_refunds';

    public function canRefund($user): bool
    {
        return $user !== null && $user->can('billing.receive-payment') && $this->enabled();
    }

    /** Turned on or off by an admin in workflow settings; off until then. */
    public function enabled(): bool
    {
        $value = WorkflowSetting::query()->forCurrentFacility()->where('key', self::SETTING_KEY)->value('value');

        return filter_var(is_array($value) ? reset($value) : ($value ?? false), FILTER_VALIDATE_BOOL);
    }

    /** Paid amount of the item that came from today's payments, i.e. what may still be refunded. */
    public function refundableAmount(InvoiceItem $item): float
    {
        if (! in_array($item->item_type, self::REFUNDABLE_TYPES, true) || in_array($item->status, ['cancelled', 'reversed'], true)) {
            return 0.0;
        }

        return round((float) $this->todaysAllocations($item)->sum('allocated_amount'), 2);
    }

    public function refund(InvoiceItem $item, float $quantity, string $reason, $actor): PaymentRefund
    {
        abort_unless($this->canRefund($actor), 403);
        abort_unless($item->facility_id === currentFacility()?->id, 403);
        $reason = trim($reason);
        if (mb_strlen($reason) < 3) {
            throw ValidationException::withMessages(['refundReason' => 'Andika sababu ya kurudisha pesa.']);
        }

        return DB::transaction(function () use ($item, $quantity, $reason, $actor): PaymentRefund {
            $invoice = Invoice::query()->lockForUpdate()->findOrFail($item->invoice_id);
            $item = InvoiceItem::query()->lockForUpdate()->findOrFail($item->id);
            if (! in_array($item->item_type, self::REFUNDABLE_TYPES, true)) {
                throw ValidationException::withMessages(['refundQuantity' => 'Pesa inarudishwa kwa dawa, procedure au kipimo cha maabara tu.']);
            }
            if (in_array($item->status, ['cancelled', 'reversed'], true)) {
                throw ValidationException::withMessages(['refundQuantity' => 'Huduma hii imeshafutwa.']);
            }
            $itemQuantity = (float) $item->quantity;
            if ($quantity <= 0 || $quantity > $itemQuantity) {
                throw ValidationException::withMessages(['refundQuantity' => 'Idadi iwe kati ya 1 na '.rtrim(rtrim(number_format($itemQuantity, 2, '.', ''), '0'), '.').'.']);
            }

            $unitPatient = $itemQuantity > 0 ? (float) $item->patient_amount / $itemQuantity : 0.0;
            $amount = round($unitPatient * $quantity, 2);
            $allocations = $this->todaysAllocations($item)->lockForUpdate()->get();
            if ($amount <= 0 || $amount > round((float) $allocations->sum('allocated_amount'), 2) + 0.005) {
                throw ValidationException::withMessages(['refundQuantity' => 'Kiasi kinazidi kilicholipwa leo kwa huduma hii.']);
            }

            // Reverse the paid allocation for the refunded part; keep the rest as a new allocation.
            $remaining = $amount;
            $payment = null;
            foreach ($allocations as $allocation) {
                if ($remaining <= 0.005) {
                    break;
                }
                $take = min($remaining, (float) $allocation->allocated_amount);
                $allocation->update(['reversed_at' => now(), 'reversal_reason' => 'Refund: '.$reason]);
                if ((float) $allocation->allocated_amount - $take > 0.005) {
                    PaymentAllocation::query()->create([
                        ...$allocation->only(['facility_id', 'payment_id', 'invoice_id', 'invoice_item_id', 'allocation_type']),
                        'allocated_amount' => round((float) $allocation->allocated_amount - $take, 2),
                        'allocated_by' => $actor->id,
                        'allocated_at' => now(),
                    ]);
                }
                $payment ??= $allocation->payment;
                $remaining = round($remaining - $take, 2);
            }

            $left = round($itemQuantity - $quantity, 4);
            if ($left <= 0) {
                $item->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => $actor->id, 'cancellation_reason' => 'Refund: '.$reason, 'updated_by' => $actor->id]);
            } else {
                $ratio = $left / $itemQuantity;
                $item->update([
                    'quantity' => $left,
                    'gross_amount' => round((float) $item->gross_amount * $ratio, 2),
                    'total_amount' => round((float) $item->total_amount * $ratio, 2),
                    'net_amount' => round((float) $item->net_amount * $ratio, 2),
                    'payer_amount' => round((float) $item->payer_amount * $ratio, 2),
                    'patient_amount' => round((float) $item->patient_amount - $amount, 2),
                    'updated_by' => $actor->id,
                ]);
            }

            $refund = PaymentRefund::query()->create([
                'facility_id' => $invoice->facility_id,
                'patient_id' => $invoice->patient_id,
                'invoice_id' => $invoice->id,
                'payment_id' => $payment?->id,
                'refund_number' => $this->numbers->refund($invoice->facility_id),
                'amount' => $amount,
                'refund_method_id' => $payment?->payment_method_id,
                'reason' => $reason,
                'status' => 'processed',
                'requested_by' => $actor->id,
                'processed_by' => $actor->id,
                'processed_at' => now(),
                'cashier_session_id' => $this->sessions->getActiveSession($actor, currentFacility())?->id,
                'notes' => 'invoice_item_id='.$item->id.'; quantity='.$quantity.'; item='.($item->description_snapshot ?? $item->description),
            ]);

            $invoice->update(['refunded_amount' => round((float) $invoice->refunded_amount + $amount, 2)]);
            $this->statuses->recalculate($invoice);

            ActivityLog::query()->create([
                'user_id' => $actor->id,
                'event' => 'payment_refunded',
                'subject_type' => PaymentRefund::class,
                'subject_id' => $refund->id,
                'old_values' => [],
                'new_values' => ['invoice_item_id' => $item->id, 'quantity' => $quantity, 'amount' => $amount, 'reason' => $reason],
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);

            return $refund;
        });
    }

    private function todaysAllocations(InvoiceItem $item)
    {
        return PaymentAllocation::query()
            ->where('invoice_item_id', $item->id)
            ->whereNull('reversed_at')
            ->whereHas('payment', fn ($payment) => $payment
                ->where('status', 'confirmed')
                ->whereNull('reversed_at')
                ->whereDate('payment_date', today()))
            ->latest('id');
    }
}
