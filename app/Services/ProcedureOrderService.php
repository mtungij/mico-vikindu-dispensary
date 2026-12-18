<?php

namespace App\Services;

use App\Enums\ClinicalEncounterType;
use App\Enums\PayerType;
use App\Enums\ProcedureOrderStatus;
use App\Enums\RchService;
use App\Enums\ServiceType;
use App\Enums\VisitStatus;
use App\Models\ActivityLog;
use App\Models\ClinicalEncounter;
use App\Models\ClinicalProcedureOrder;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ProcedureOrderService
{
    public function __construct(
        private readonly InvoiceService $invoices,
        private readonly BillingChargeService $charges,
        private readonly VisitClosureService $visitClosure,
        private readonly WorkflowService $workflow,
    ) {}

    public function createOrder(ClinicalEncounter $encounter, array $data, $actor, ?InvoiceItem $receptionCharge = null): ClinicalProcedureOrder
    {
        return DB::transaction(function () use ($encounter, $data, $actor, $receptionCharge) {
            $encounter = ClinicalEncounter::query()->with('visit')->lockForUpdate()->findOrFail($encounter->id);
            Gate::forUser($actor)->authorize('create', ClinicalProcedureOrder::class);
            $this->ensureEncounterMutable($encounter, $actor);
            $service = $this->validatedService($encounter, $data);
            if ($receptionCharge) {
                $receptionCharge = $encounter->visit->invoice->items()->lockForUpdate()->findOrFail($receptionCharge->id);
                abort_unless($encounter->encounter_type === ClinicalEncounterType::Rch
                    && $receptionCharge->service_id === $service?->id
                    && ($receptionCharge->metadata['charge_source'] ?? null) === 'reception_rch_service'
                    && $receptionCharge->reference_id === null
                    && ! in_array($receptionCharge->status, ['cancelled', 'reversed', 'non_billable'], true)
                    && (float) $receptionCharge->paid_amount >= (float) $receptionCharge->patient_amount, 409);
            }

            $billable = $service?->requires_payment || ($encounter->encounter_type === ClinicalEncounterType::Rch
                && $service?->code === RchService::Ultrasound->value);
            $order = ClinicalProcedureOrder::query()->create([
                'facility_id' => $encounter->facility_id,
                'patient_id' => $encounter->patient_id,
                'visit_id' => $encounter->visit_id,
                'clinical_encounter_id' => $encounter->id,
                'service_id' => $service?->id,
                'ordered_by' => $actor->id,
                'procedure_name_snapshot' => $service?->name ?? $data['procedure_name_snapshot'],
                'instructions' => $data['instructions'] ?? null,
                'priority' => $data['priority'] ?? 'normal',
                'status' => ! $receptionCharge && $encounter->visit->payer_type === PayerType::Cash && $billable ? ProcedureOrderStatus::AwaitingPayment : ProcedureOrderStatus::Ordered,
                'scheduled_at' => $data['scheduled_at'] ?? null,
                'notes' => $data['notes'] ?? null,
                'created_by' => $actor->id,
            ]);
            ActivityLog::query()->create(['user_id' => $actor->id, 'event' => 'procedure_order_created', 'subject_type' => $order::class, 'subject_id' => $order->id]);

            if ($receptionCharge) {
                $receptionCharge->update(['reference_type' => ClinicalProcedureOrder::class, 'reference_id' => $order->id]);
                $order->update(['invoice_item_id' => $receptionCharge->id]);
            } elseif ($billable) {
                $invoice = $encounter->visit->invoice ?: $this->invoices->createVisitInvoice($encounter->visit, [], $actor);
                $invoiceItem = $invoice->items()->where('reference_type', ClinicalProcedureOrder::class)->where('reference_id', $order->id)->first();
                if (! $invoiceItem) {
                    $invoiceItem = $this->invoices->addServiceItem($invoice, $service, $actor);
                    $invoiceItem->update(['reference_type' => ClinicalProcedureOrder::class, 'reference_id' => $order->id, 'metadata' => [...($invoiceItem->metadata ?? []), 'clinical_procedure_order_id' => $order->id]]);
                    ActivityLog::query()->create(['user_id' => $actor->id, 'event' => 'procedure_charge_created', 'subject_type' => $order::class, 'subject_id' => $order->id, 'new_values' => ['invoice_id' => $invoice->id, 'invoice_item_id' => $invoiceItem->id]]);
                }
                $order->update(['invoice_item_id' => $invoiceItem->id]);
                $this->invoices->calculateTotals($invoice);
            }

            return $order->refresh();
        });
    }

    public function assertOrderEditable(ClinicalProcedureOrder $order, $actor): void
    {
        $order->loadMissing(['encounter.visit', 'invoiceItem']);
        Gate::forUser($actor)->authorize('update', $order);
        $this->ensureEncounterMutable($order->encounter, $actor);
        $this->ensureOrderEditable($order);
    }

    public function updateOrder(ClinicalProcedureOrder $order, array $data, $actor): ClinicalProcedureOrder
    {
        return DB::transaction(function () use ($order, $data, $actor): ClinicalProcedureOrder {
            $this->lockInvoiceForOrder($order->id);
            $order = ClinicalProcedureOrder::query()->with(['encounter.visit', 'invoiceItem'])->lockForUpdate()->findOrFail($order->id);
            $this->assertOrderEditable($order, $actor);
            $service = $this->validatedService($order->encounter, $data);
            $old = $order->only(['service_id', 'procedure_name_snapshot', 'instructions', 'priority', 'scheduled_at', 'notes']);
            $serviceChanged = (int) $order->service_id !== (int) $service?->id;

            if ($serviceChanged && $order->invoiceItem) {
                $this->charges->cancelCharge($order->invoiceItem, $actor, 'Procedure order corrected before payment', 'procedure');
                $order->update(['invoice_item_id' => null]);
            }
            $order->update([
                'service_id' => $service?->id,
                'procedure_name_snapshot' => $service?->name ?? $data['procedure_name_snapshot'],
                'instructions' => $data['instructions'] ?? null,
                'priority' => $data['priority'] ?? 'normal',
                'scheduled_at' => $data['scheduled_at'] ?? null,
                'notes' => $data['notes'] ?? null,
                'updated_by' => $actor->id,
            ]);

            if ($serviceChanged && $service?->requires_payment) {
                $invoice = $order->visit->invoice ?: $this->invoices->createVisitInvoice($order->visit, [], $actor);
                $invoiceItem = $this->invoices->addServiceItem($invoice, $service, $actor);
                $invoiceItem->update([
                    'reference_type' => ClinicalProcedureOrder::class,
                    'reference_id' => $order->id,
                    'metadata' => [...($invoiceItem->metadata ?? []), 'clinical_procedure_order_id' => $order->id],
                ]);
                $order->update([
                    'invoice_item_id' => $invoiceItem->id,
                    'status' => $order->visit->payer_type === PayerType::Cash ? ProcedureOrderStatus::AwaitingPayment : ProcedureOrderStatus::Ordered,
                ]);
                $this->invoices->calculateTotals($invoice);
            } elseif ($serviceChanged) {
                $order->update(['status' => ProcedureOrderStatus::Ordered]);
            }
            ActivityLog::query()->create([
                'user_id' => $actor->id,
                'event' => 'procedure_order_updated',
                'subject_type' => $order::class,
                'subject_id' => $order->id,
                'old_values' => $old,
                'new_values' => $order->fresh()->only(array_keys($old)),
            ]);

            return $order->refresh();
        });
    }

    public function removeOrder(ClinicalProcedureOrder $order, $actor): void
    {
        DB::transaction(function () use ($order, $actor): void {
            $order = ClinicalProcedureOrder::query()->with(['encounter.visit', 'invoiceItem'])->lockForUpdate()->findOrFail($order->id);
            Gate::forUser($actor)->authorize('cancel', $order);
            $this->ensureEncounterMutable($order->encounter, $actor);
            $this->ensureOrderSafelyEditable($order);
            $old = $order->toArray();
            $order->delete();
            ActivityLog::query()->create([
                'user_id' => $actor->id,
                'event' => 'procedure_order_removed',
                'subject_type' => $order::class,
                'subject_id' => $order->id,
                'old_values' => $old,
                'new_values' => [],
            ]);
        });
    }

    public function releasePaidInvoice(Invoice $invoice, $actor): void
    {
        // Billing-only visits settle paid procedures instead of queuing them.
        if (app(BillingOnlySettlementService::class)->appliesToInvoice($invoice)) {
            return;
        }

        DB::transaction(function () use ($invoice, $actor): void {
            $invoice = $this->invoices->calculateTotals($invoice);
            ClinicalProcedureOrder::query()->where('facility_id', $invoice->facility_id)->where('visit_id', $invoice->visit_id)->where('status', ProcedureOrderStatus::AwaitingPayment)
                ->whereHas('invoiceItem', fn ($charge) => $charge->where('invoice_id', $invoice->id)
                    ->whereNotIn('status', ['cancelled', 'reversed', 'non_billable'])
                    ->whereColumn('paid_amount', '>=', 'patient_amount'))
                ->with(['service', 'visit'])->lockForUpdate()->get()->each(function ($order) use ($actor, $invoice): void {
                    $order->update(['status' => ProcedureOrderStatus::Ordered, 'updated_by' => $actor->id]);
                    ActivityLog::query()->create(['user_id' => $actor->id, 'event' => 'procedure_payment_confirmed', 'subject_type' => $order::class, 'subject_id' => $order->id, 'new_values' => ['invoice_id' => $invoice->id]]);
                    if ($order->service?->department && $order->service->department->queue_enabled) {
                        $this->workflow->createQueue($order->visit, $order->service->department, $actor, VisitStatus::AwaitingDepartment, 'Procedure item payment cleared', true, false);
                    }
                    ActivityLog::query()->create(['user_id' => $actor->id, 'event' => 'procedure_released', 'subject_type' => $order::class, 'subject_id' => $order->id]);
                    if ($order->encounter?->encounter_type === ClinicalEncounterType::Rch) {
                        $this->visitClosure->evaluate($order->visit, $actor);
                    }
                });
        });
    }

    public function cancelOrder(ClinicalProcedureOrder $order, string $reason, $actor): ClinicalProcedureOrder
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'Sababu inahitajika.']);
        }

        return DB::transaction(function () use ($order, $reason, $actor): ClinicalProcedureOrder {
            $this->lockInvoiceForOrder($order->id);
            $order = ClinicalProcedureOrder::query()->with(['encounter.visit', 'invoiceItem.paymentAllocations'])->lockForUpdate()->findOrFail($order->id);
            Gate::forUser($actor)->authorize('cancel', $order);
            abort_unless($order->facility_id === currentFacility()?->id && $actor->belongsToCurrentFacility(), 403);
            if ($order->isPerformed()) {
                throw ValidationException::withMessages(['procedure' => 'This procedure has already been performed and must be corrected through an amendment.']);
            }
            if ($order->status === ProcedureOrderStatus::Cancelled) {
                return $order;
            }

            $old = $order->only(['status', 'invoice_item_id', 'notes']);
            $received = $this->receivedAmount($order);
            if ($order->invoiceItem && ! in_array($order->invoiceItem->status, ['cancelled', 'reversed'], true)) {
                $this->charges->cancelCharge($order->invoiceItem, $actor, $reason, 'procedure');
            }
            $order->update([
                'status' => ProcedureOrderStatus::Cancelled,
                'updated_by' => $actor->id,
                'notes' => trim(($order->notes ? $order->notes."\n" : '').'Cancelled: '.$reason),
            ]);
            ActivityLog::query()->create([
                'user_id' => $actor->id,
                'event' => $received > 0.005 ? 'paid_procedure_cancellation_requested' : 'procedure_order_cancelled',
                'subject_type' => $order::class,
                'subject_id' => $order->id,
                'old_values' => $old,
                'new_values' => [
                    'status' => ProcedureOrderStatus::Cancelled->value,
                    'reason' => $reason,
                    'received_amount' => $received,
                    'invoice_item_id' => $order->invoice_item_id,
                    'visit_id' => $order->visit_id,
                    'clinical_encounter_id' => $order->clinical_encounter_id,
                ],
            ]);
            $this->finishPatientFacingWorkflowIfTerminal($order->refresh(), $actor);

            return $order->refresh();
        });
    }

    public function amendPerformedOrder(ClinicalProcedureOrder $order, ?string $notes, string $reason, $actor): ClinicalProcedureOrder
    {
        if (blank($reason)) {
            throw ValidationException::withMessages(['reason' => 'A reason is required to amend a performed procedure.']);
        }

        return DB::transaction(function () use ($order, $notes, $reason, $actor): ClinicalProcedureOrder {
            $order = ClinicalProcedureOrder::query()->with('encounter')->lockForUpdate()->findOrFail($order->id);
            abort_unless($order->facility_id === currentFacility()?->id && $actor->belongsToCurrentFacility(), 403);
            abort_unless($actor->can('clinical-encounters.amend'), 403);
            if (! $order->isPerformed()) {
                throw ValidationException::withMessages(['procedure' => 'Only a performed procedure requires this amendment workflow.']);
            }
            $old = ['notes' => $order->notes];
            $order->update(['notes' => $notes, 'updated_by' => $actor->id]);
            ActivityLog::query()->create([
                'user_id' => $actor->id,
                'event' => 'performed_procedure_amended',
                'subject_type' => $order::class,
                'subject_id' => $order->id,
                'old_values' => $old,
                'new_values' => ['notes' => $notes, 'reason' => $reason, 'visit_id' => $order->visit_id, 'clinical_encounter_id' => $order->clinical_encounter_id],
            ]);

            return $order->refresh();
        });
    }

    public function completeOrder(ClinicalProcedureOrder $order, $actor, ?string $notes = null): ClinicalProcedureOrder
    {
        return DB::transaction(function () use ($order, $actor, $notes): ClinicalProcedureOrder {
            if ($order->encounter?->encounter_type === ClinicalEncounterType::Rch) {
                $this->lockInvoiceForOrder($order->id);
            }
            $order = ClinicalProcedureOrder::query()->lockForUpdate()->findOrFail($order->id);
            if (in_array($order->status, [ProcedureOrderStatus::Completed, ProcedureOrderStatus::Cancelled], true)) {
                throw ValidationException::withMessages(['procedure' => 'Procedure order tayari imefungwa.']);
            }
            if ($order->facility_id !== currentFacility()?->id || ! $actor->belongsToCurrentFacility()) {
                abort(403);
            }
            if (! $actor->can('procedure-orders.view')) {
                abort(403);
            }
            if ($order->encounter?->encounter_type === ClinicalEncounterType::Rch
                && ($order->invoice_item_id || $order->service?->requires_payment || $order->service?->code === RchService::Ultrasound->value)) {
                $charge = $order->invoiceItem()->lockForUpdate()->first();
                if (! $charge || $charge->facility_id !== $order->facility_id || $charge->visit_id !== $order->visit_id
                    || $charge->patient_id !== $order->patient_id || (float) $charge->paid_amount < (float) $charge->patient_amount
                    || in_array($charge->status, ['cancelled', 'reversed', 'non_billable'], true)
                    || in_array($charge->invoice?->status, ['cancelled', 'void', 'voided', 'refunded', 'reversed', 'replaced'], true)) {
                    throw ValidationException::withMessages(['procedure' => 'Clear the procedure charge before recording the procedure.']);
                }
            }
            if ($order->status === ProcedureOrderStatus::AwaitingPayment && ! $actor->can('procedure-orders.override-payment')) {
                throw ValidationException::withMessages(['procedure' => 'Procedure haiwezi kufanywa kabla ya malipo kamili bila ruhusa ya override.']);
            }
            $order->update([
                'status' => ProcedureOrderStatus::Completed,
                'performed_at' => now(),
                'performed_by' => $actor->id,
                'notes' => $notes ?? $order->notes,
                'updated_by' => $actor->id,
            ]);
            ActivityLog::query()->create(['user_id' => $actor->id, 'event' => 'procedure_order_completed', 'subject_type' => $order::class, 'subject_id' => $order->id]);
            $this->finishPatientFacingWorkflowIfTerminal($order, $actor);

            return $order->refresh();
        });
    }

    private function finishPatientFacingWorkflowIfTerminal(ClinicalProcedureOrder $order, $actor): void
    {
        if (ClinicalProcedureOrder::query()
            ->where('visit_id', $order->visit_id)
            ->whereKeyNot($order->id)
            ->whereIn('status', ['ordered', 'awaiting_payment', 'scheduled', 'in_progress'])
            ->exists()) {
            return;
        }

        $departmentIds = ClinicalProcedureOrder::query()
            ->where('visit_id', $order->visit_id)
            ->with('service:id,department_id')
            ->get()
            ->pluck('service.department_id')
            ->filter(fn ($id) => $id && ($order->encounter?->encounter_type !== ClinicalEncounterType::Rch || $id !== $order->encounter->department_id))
            ->unique()
            ->values()
            ->all();
        $this->visitClosure->completeQueuesForDepartments($order->visit, $departmentIds, $actor);
        $this->visitClosure->evaluate($order->visit->refresh(), $actor);
    }

    private function validatedService(ClinicalEncounter $encounter, array $data): ?Service
    {
        validator($data, [
            'service_id' => ['nullable', 'integer'],
            'procedure_name_snapshot' => ['required_without:service_id', 'nullable', 'string', 'max:255'],
            'priority' => ['sometimes', 'required'],
            'scheduled_at' => ['nullable', 'date'],
        ])->validate();
        $service = isset($data['service_id'])
            ? Service::query()->where('facility_id', $encounter->facility_id)->findOrFail($data['service_id'])
            : null;
        if ($service && $service->service_type !== ServiceType::Procedure) {
            throw ValidationException::withMessages(['service_id' => 'Huduma ya procedure pekee ndiyo inaruhusiwa.']);
        }

        return $service;
    }

    private function ensureEncounterMutable(ClinicalEncounter $encounter, $actor): void
    {
        abort_unless($encounter->facility_id === currentFacility()?->id && $actor->belongsToCurrentFacility(), 403);
        if ($encounter->isReadOnly()) {
            throw ValidationException::withMessages(['procedure' => 'Consultation hii tayari imekamilika na procedure haiwezi kubadilishwa.']);
        }
    }

    private function ensureOrderSafelyEditable(ClinicalProcedureOrder $order): void
    {
        if (! $order->isSafelyEditable()) {
            throw ValidationException::withMessages([
                'procedure' => 'Procedure hii haiwezi kuhaririwa au kuondolewa kwa sababu tayari imetumwa Billing, imelipiwa, imepangwa, imeanza, au imekamilika.',
            ]);
        }
    }

    private function ensureOrderEditable(ClinicalProcedureOrder $order): void
    {
        if ($order->isSafelyEditable()) {
            return;
        }
        if ($order->isPerformed()) {
            throw ValidationException::withMessages(['procedure' => 'This procedure has already been performed and must be corrected through an amendment.']);
        }
        if ($order->invoiceItem && $this->receivedAmount($order) > 0.005) {
            throw ValidationException::withMessages(['procedure' => 'This procedure has received payment and cannot be edited directly. Use the controlled cancellation/reversal workflow.']);
        }
        if ($order->isBilledUnpaid() && ! $order->scheduled_at) {
            return;
        }

        throw ValidationException::withMessages(['procedure' => 'This procedure cannot be edited in its current clinical or financial state.']);
    }

    private function receivedAmount(ClinicalProcedureOrder $order): float
    {
        if (! $order->invoiceItem) {
            return 0.0;
        }

        return max(
            (float) $order->invoiceItem->paid_amount,
            (float) $order->invoiceItem->paymentAllocations()->whereNull('reversed_at')->sum('allocated_amount'),
        );
    }

    private function lockInvoiceForOrder(int $orderId): ?Invoice
    {
        $invoiceId = ClinicalProcedureOrder::query()->whereKey($orderId)->with('invoiceItem:id,invoice_id')->firstOrFail()->invoiceItem?->invoice_id;

        return $invoiceId ? Invoice::query()->lockForUpdate()->findOrFail($invoiceId) : null;
    }
}
