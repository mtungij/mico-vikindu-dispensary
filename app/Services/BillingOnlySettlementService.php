<?php

namespace App\Services;

use App\Enums\ClinicalOrderStatus;
use App\Enums\ClinicalPaymentStatus;
use App\Enums\PrescriptionStatus;
use App\Enums\ProcedureOrderStatus;
use App\Enums\VisitStatus;
use App\Models\ActivityLog;
use App\Models\ClinicalEncounter;
use App\Models\ClinicalProcedureOrder;
use App\Models\Department;
use App\Models\Invoice;
use App\Models\LaboratoryOrder;
use App\Models\Prescription;
use App\Models\Visit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Billing-only visits track money, not clinical follow-through: the doctor's
 * laboratory, medicine and procedure orders are only charges. Once a charge
 * is paid the order is settled here instead of being queued at the
 * laboratory, pharmacy or procedure room, and no stock moves.
 */
class BillingOnlySettlementService
{
    private const INACTIVE_LAB_ITEM_STATUSES = ['cancelled', 'not_performed', 'entered_in_error'];

    public function __construct(
        private readonly WorkflowModeService $modes,
        private readonly WorkflowService $workflow,
    ) {}

    public function applies(?Visit $visit): bool
    {
        return $visit !== null && $this->modes->isBillingOnly($visit);
    }

    public function appliesToInvoice(Invoice $invoice): bool
    {
        return $invoice->visit_id !== null && $this->applies($invoice->visit()->first());
    }

    /**
     * After the doctor finishes: send the patient to the cashier when anything
     * is owed, otherwise settle and close the visit.
     */
    public function routeAfterConsultation(ClinicalEncounter $encounter, $actor): void
    {
        $visit = Visit::query()->lockForUpdate()->findOrFail($encounter->visit_id);
        $this->settlePaidWork($visit, $actor);

        if ($this->outstandingBalance($visit) > 0) {
            $billing = Department::query()
                ->where('facility_id', $visit->facility_id)
                ->where('code', 'BIL')
                ->where('is_active', true)
                ->where('queue_enabled', true)
                ->first();
            if (! $billing) {
                throw ValidationException::withMessages(['destination' => 'Foleni ya Cashier (Billing) haijawashwa.']);
            }
            $this->workflow->createQueue($visit, $billing, $actor, VisitStatus::AwaitingPayment, 'Malipo ya huduma alizoagiza daktari', true);
        }

        app(VisitClosureService::class)->evaluate($visit->refresh(), $actor);
    }

    /** Mark every fully paid laboratory, medicine and procedure order as done. */
    public function settlePaidWork(Visit $visit, $actor): void
    {
        DB::transaction(function () use ($visit, $actor): void {
            $settled = [
                'laboratory_order_ids' => $this->settleLaboratory($visit, $actor),
                'prescription_ids' => $this->settlePrescriptions($visit, $actor),
                'procedure_order_ids' => $this->settleProcedures($visit, $actor),
            ];

            if (array_filter($settled) !== []) {
                ActivityLog::query()->create([
                    'user_id' => $actor?->id,
                    'event' => 'billing_only_work_settled',
                    'subject_type' => Visit::class,
                    'subject_id' => $visit->id,
                    'new_values' => $settled,
                ]);
            }
        });
    }

    private function outstandingBalance(Visit $visit): float
    {
        return (float) Invoice::query()
            ->where('visit_id', $visit->id)
            ->where('facility_id', $visit->facility_id)
            ->whereNotIn('invoice_status', ['voided', 'cancelled'])
            ->sum('balance_amount');
    }

    /** @return list<int> */
    private function settleLaboratory(Visit $visit, $actor): array
    {
        $settled = [];
        $orders = LaboratoryOrder::query()
            ->where('facility_id', $visit->facility_id)
            ->where('visit_id', $visit->id)
            ->whereNotIn('status', [ClinicalOrderStatus::Completed->value, ClinicalOrderStatus::Cancelled->value])
            ->lockForUpdate()
            ->get();

        foreach ($orders as $order) {
            $paidIds = $order->items()->financiallyCleared()->pluck('id');
            if ($paidIds->isNotEmpty()) {
                $order->items()->whereIn('id', $paidIds)->where('status', '!=', 'completed')
                    ->update(['status' => 'completed', 'updated_at' => now()]);
            }

            $active = $order->items()->whereNotIn('status', self::INACTIVE_LAB_ITEM_STATUSES)->get();
            if ($active->isNotEmpty() && $active->every(fn ($item) => $item->status === 'completed')) {
                $order->update([
                    'status' => ClinicalOrderStatus::Completed,
                    'payment_status' => ClinicalPaymentStatus::Paid,
                    'updated_by' => $actor?->id,
                ]);
                $settled[] = $order->id;
            }
        }

        return $settled;
    }

    /** @return list<int> */
    private function settlePrescriptions(Visit $visit, $actor): array
    {
        $billing = app(PrescriptionBillingService::class);
        $settled = [];
        Prescription::query()
            ->where('facility_id', $visit->facility_id)
            ->where('visit_id', $visit->id)
            ->whereIn('status', [
                PrescriptionStatus::Prescribed->value,
                PrescriptionStatus::AwaitingPayment->value,
                PrescriptionStatus::PartiallyDispensed->value,
            ])
            ->lockForUpdate()
            ->get()
            ->each(function (Prescription $prescription) use ($billing, $actor, &$settled): void {
                if ($billing->isCleared($prescription)) {
                    // Paid in full: the medicine is handed over outside the system; no stock is tracked.
                    $prescription->update(['status' => PrescriptionStatus::Dispensed, 'updated_by' => $actor?->id]);
                    $settled[] = $prescription->id;
                }
            });

        return $settled;
    }

    /** @return list<int> */
    private function settleProcedures(Visit $visit, $actor): array
    {
        $settled = [];
        ClinicalProcedureOrder::query()
            ->where('facility_id', $visit->facility_id)
            ->where('visit_id', $visit->id)
            ->whereIn('status', [ProcedureOrderStatus::Ordered->value, ProcedureOrderStatus::AwaitingPayment->value])
            ->whereHas('invoiceItem', fn ($charge) => $charge
                ->whereNotIn('status', ['cancelled', 'reversed', 'non_billable'])
                ->whereColumn('paid_amount', '>=', 'patient_amount'))
            ->lockForUpdate()
            ->get()
            ->each(function (ClinicalProcedureOrder $order) use ($actor, &$settled): void {
                $order->update(['status' => ProcedureOrderStatus::Completed, 'updated_by' => $actor?->id]);
                $settled[] = $order->id;
            });

        return $settled;
    }
}
