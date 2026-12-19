<?php

namespace App\Services;

use App\Enums\ClinicalEncounterType;
use App\Enums\ClinicalOrderStatus;
use App\Enums\LaboratoryResultStatus;
use App\Enums\PrescriptionStatus;
use App\Enums\ProcedureOrderStatus;
use App\Enums\QueueStatus;
use App\Enums\VisitStatus;
use App\Models\ActivityLog;
use App\Models\ClinicalEncounter;
use App\Models\ClinicalProcedureOrder;
use App\Models\Department;
use App\Models\Invoice;
use App\Models\LaboratoryOrder;
use App\Models\LaboratoryResult;
use App\Models\ObservationAdmission;
use App\Models\PatientQueue;
use App\Models\Prescription;
use App\Models\Visit;
use App\Models\WorkflowSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class VisitClosureService
{
    public function __construct(private readonly WorkflowService $workflow) {}

    public function evaluate(Visit $visit, $actor): Visit
    {
        return DB::transaction(function () use ($visit, $actor): Visit {
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);

            if (in_array($visit->visit_status, [
                VisitStatus::Cancelled,
                VisitStatus::Referred,
                VisitStatus::Discharged,
            ], true)) {
                return $visit;
            }

            $activeEncounter = $visit->clinicalEncounters()
                ->whereIn('status', ['waiting', 'in_progress', 'signed_off', 'paused'])
                ->latest('id')->first();
            if ($activeEncounter?->partial_completed_at && app(WorkflowModeService::class)->isBillingOnly($visit)) {
                // Billing-only "send to lab first": wait at the cashier while anything is
                // owed, then return to the doctor, whose consultation is still open.
                $atDoctor = $visit->current_department_id === $activeEncounter->department_id
                    && $visit->queues()->where('department_id', $activeEncounter->department_id)
                        ->whereIn('queue_status', [QueueStatus::Waiting, QueueStatus::Called, QueueStatus::Serving])->exists();
                if ($this->blockers($visit) === [] && ! $atDoctor) {
                    $this->returnToOpd($visit, $activeEncounter, $actor);
                }

                return $visit->refresh();
            }
            if ($activeEncounter?->partial_completed_at && $activeEncounter->department?->code === 'OPD'
                && $activeEncounter->department->facility_id === $visit->facility_id) {
                if (! in_array($visit->visit_status, [VisitStatus::AwaitingBed, VisitStatus::UnderObservation], true)
                    && ($visit->current_department_id === $activeEncounter->department_id
                        || ! $this->hasUnreleasedEligibleLaboratoryWork($visit))) {
                    $this->returnToOpd($visit, $activeEncounter, $actor);
                }

                return $visit->refresh();
            }
            if ($activeEncounter && ! $activeEncounter->partial_completed_at) {
                if ($activeEncounter->encounter_type === ClinicalEncounterType::Rch
                    && $activeEncounter->department_id === $visit->destination_department_id
                    && $activeEncounter->department?->code === 'RCH'
                    && $visit->current_department_id !== $activeEncounter->department_id
                    && ! $visit->queues()->where('department_id', $visit->current_department_id)
                        ->whereIn('queue_status', [QueueStatus::Waiting, QueueStatus::Called, QueueStatus::Serving])->exists()) {
                    $this->workflow->createQueue($visit, $activeEncounter->department, $actor, VisitStatus::InConsultation, 'Return to RCH after downstream service', true);

                    return $visit->refresh();
                }

                return $visit;
            }

            $blockers = $this->blockers($visit);
            if ($blockers === []) {
                if ($activeEncounter) {
                    $visit->update(['visit_status' => VisitStatus::InConsultation, 'completed_at' => null, 'updated_by' => $actor->id]);

                    return $visit->refresh();
                }
                if ($visit->visit_status === VisitStatus::Completed) {
                    return $visit;
                }

                return $this->workflow->completeVisit($visit, $actor, 'All required patient-facing services completed');
            }

            [$status, $queue] = $this->legacyStatusAndQueue($visit, $blockers);
            if ($status === VisitStatus::AwaitingDoctorReview) {
                $queue = $this->ensureDoctorReviewQueue($visit, $actor);
            }
            $updates = [
                'visit_status' => $status,
                'current_queue_id' => $queue?->id,
                'current_assigned_user_id' => $queue?->assigned_to_user_id,
                'completed_at' => null,
                'updated_by' => $actor->id,
            ];
            if ($queue) {
                $updates['current_department_id'] = $queue->department_id;
            }
            $visit->update($updates);

            return $visit->refresh();
        });
    }

    public function returnToOpd(Visit $visit, ClinicalEncounter $encounter, $actor): void
    {
        $this->workflow->createQueue($visit, $encounter->department, $actor,
            VisitStatus::InConsultation, 'Continue OPD consultation', true);
    }

    public function resumeOpdAfterLaboratory(Visit $visit, $actor): Visit
    {
        Gate::forUser($actor)->authorize('opd.consult');
        abort_unless($actor->belongsToCurrentFacility() && $visit->facility_id === currentFacility()?->id, 403);

        if (! $this->canResumeOpdAfterLaboratory($visit)) {
            return $visit;
        }

        return DB::transaction(function () use ($visit, $actor): Visit {
            $visit = Visit::query()->lockForUpdate()->findOrFail($visit->id);
            if ($this->canResumeOpdAfterLaboratory($visit)) {
                $encounter = $visit->activeClinicalEncounter;
                Gate::forUser($actor)->authorize('view', $encounter);
                $previous = ['department_id' => $visit->current_department_id, 'status' => $visit->visit_status->value];
                $this->completeDepartmentQueues($visit, 'LAB', $actor);
                $this->returnToOpd($visit->refresh(), $encounter, $actor);
                ActivityLog::query()->create([
                    'user_id' => $actor->id,
                    'event' => 'opd_consultation_resumed_after_laboratory',
                    'subject_type' => $encounter::class,
                    'subject_id' => $encounter->id,
                    'old_values' => $previous,
                    'new_values' => [
                        'facility_id' => $visit->facility_id,
                        'visit_id' => $visit->id,
                        'department_id' => $encounter->department_id,
                        'status' => VisitStatus::InConsultation->value,
                    ],
                    'ip_address' => request()?->ip(),
                    'user_agent' => request()?->userAgent(),
                ]);
            }

            return $visit->refresh();
        });
    }

    private function canResumeOpdAfterLaboratory(Visit $visit): bool
    {
        if (! in_array($visit->visit_status, [VisitStatus::AwaitingPayment, VisitStatus::AwaitingLab,
            VisitStatus::Serving, VisitStatus::AwaitingResults, VisitStatus::AwaitingVerification,
            VisitStatus::Processing, VisitStatus::ResultsReady], true)
            || ! in_array($visit->currentDepartment?->code, ['LAB', 'BIL', 'OPD'], true)) {
            return false;
        }

        $encounter = $visit->activeClinicalEncounter;

        return $encounter?->department?->code === 'OPD'
            && $encounter->department->facility_id === $visit->facility_id
            && $encounter->facility_id === $visit->facility_id && $encounter->patient_id === $visit->patient_id
            && $encounter->status->value === 'in_progress'
            && ($encounter->partial_completed_at || $encounter->laboratoryOrders()
                ->where('facility_id', $visit->facility_id)
                ->whereHas('items', fn ($query) => $query->where('result_status', LaboratoryResultStatus::Released->value))
                ->exists())
            && ! $visit->observationAdmissions()->where('facility_id', $visit->facility_id)
                ->whereIn('status', ['awaiting_payment', 'awaiting_bed', 'admitted', 'under_observation', 'ready_for_discharge'])
                ->exists()
            && ! $this->hasUnreleasedEligibleLaboratoryWork($visit);
    }

    // The release and item decision callers hold the visit lock.
    public function finishLaboratoryWork(LaboratoryOrder $order, $actor): bool
    {
        $visit = $order->visit;
        if (! $visit || $order->facility_id !== $visit->facility_id) {
            return false;
        }

        $allOrdersTerminal = $visit->laboratoryOrders()->where('facility_id', $visit->facility_id)
            ->whereNotIn('status', [ClinicalOrderStatus::Completed->value, ClinicalOrderStatus::Cancelled->value])
            ->doesntExist();
        if (! $allOrdersTerminal && (! $this->isOpdClinicalVisit($visit)
            || $this->hasUnreleasedEligibleLaboratoryWork($visit))) {
            return false;
        }

        $this->completeDepartmentQueues($visit, 'LAB', $actor);
        $visit->refresh();
        $encounter = $visit->activeClinicalEncounter;
        if (! $order->isDirectLaboratory() && $encounter) {
            if ($encounter->department?->code === 'OPD' && $encounter->department->facility_id === $visit->facility_id) {
                if (! in_array($visit->visit_status, [VisitStatus::Completed, VisitStatus::Cancelled, VisitStatus::Referred, VisitStatus::Discharged, VisitStatus::AwaitingBed, VisitStatus::UnderObservation], true)) {
                    $this->returnToOpd($visit, $encounter, $actor);
                }
            } else {
                $queue = $visit->queues()->where('department_id', $encounter->department_id)
                    ->whereIn('queue_status', ['waiting', 'called', 'serving'])->latest()->first();
                $this->workflow->updateCurrentDepartment($visit, $encounter->department, $actor, $queue);
                $this->workflow->updateVisitStatus($visit, VisitStatus::InConsultation, $actor, $queue);
            }
        }

        return true;
    }

    /** Read-only projection using the same blockers and priority as closure. */
    public function workflowState(Visit $visit): array
    {
        $blockers = $this->blockers($visit);
        [$status, $queue, $reason] = $this->legacyStatusAndQueue($visit, $blockers);
        [, , $afterPayment] = $this->legacyStatusAndQueue($visit, array_values(array_diff($blockers, ['payment'])));

        return compact('blockers', 'status', 'queue', 'reason', 'afterPayment');
    }

    public function completeDepartmentQueues(Visit $visit, string $departmentCode, $actor): void
    {
        DB::transaction(function () use ($visit, $departmentCode, $actor): void {
            Visit::query()->lockForUpdate()->findOrFail($visit->id);
            PatientQueue::query()
                ->where('visit_id', $visit->id)
                ->where('facility_id', $visit->facility_id)
                ->whereHas('department', fn ($query) => $query
                    ->where('facility_id', $visit->facility_id)
                    ->where('code', strtoupper($departmentCode)))
                ->whereIn('queue_status', [
                    QueueStatus::Waiting->value,
                    QueueStatus::Called->value,
                    QueueStatus::Serving->value,
                ])
                ->lockForUpdate()
                ->get()
                ->each(function (PatientQueue $queue) use ($actor): void {
                    if (in_array($queue->queue_status, [QueueStatus::Waiting, QueueStatus::Called], true)) {
                        $this->workflow->startService($queue, $actor);
                    }
                    $this->workflow->completeQueue($queue->refresh(), $actor);
                });
        });
    }

    public function startDepartmentQueues(Visit $visit, string $departmentCode, $actor): void
    {
        DB::transaction(function () use ($visit, $departmentCode, $actor): void {
            Visit::query()->lockForUpdate()->findOrFail($visit->id);
            PatientQueue::query()
                ->where('visit_id', $visit->id)
                ->where('facility_id', $visit->facility_id)
                ->whereHas('department', fn ($query) => $query
                    ->where('facility_id', $visit->facility_id)
                    ->where('code', strtoupper($departmentCode)))
                ->whereIn('queue_status', [QueueStatus::Waiting->value, QueueStatus::Called->value])
                ->lockForUpdate()
                ->get()
                ->each(fn (PatientQueue $queue) => $this->workflow->startService($queue, $actor));
        });
    }

    public function cancelDepartmentQueues(Visit $visit, string $departmentCode, $actor, string $reason): void
    {
        DB::transaction(function () use ($visit, $departmentCode, $actor, $reason): void {
            Visit::query()->lockForUpdate()->findOrFail($visit->id);
            PatientQueue::query()
                ->where('visit_id', $visit->id)
                ->where('facility_id', $visit->facility_id)
                ->whereHas('department', fn ($query) => $query
                    ->where('facility_id', $visit->facility_id)
                    ->where('code', strtoupper($departmentCode)))
                ->whereIn('queue_status', [
                    QueueStatus::Waiting->value,
                    QueueStatus::Called->value,
                    QueueStatus::Serving->value,
                ])
                ->lockForUpdate()
                ->get()
                ->each(fn (PatientQueue $queue) => $this->workflow->cancelQueue($queue, $actor, $reason));
        });
    }

    /** @param array<int, int> $departmentIds */
    public function completeQueuesForDepartments(Visit $visit, array $departmentIds, $actor): void
    {
        if ($departmentIds === []) {
            return;
        }

        DB::transaction(function () use ($visit, $departmentIds, $actor): void {
            Visit::query()->lockForUpdate()->findOrFail($visit->id);
            PatientQueue::query()
                ->where('visit_id', $visit->id)
                ->where('facility_id', $visit->facility_id)
                ->whereIn('department_id', $departmentIds)
                ->whereIn('queue_status', ['waiting', 'called', 'serving'])
                ->lockForUpdate()
                ->get()
                ->each(function (PatientQueue $queue) use ($actor): void {
                    if (in_array($queue->queue_status, [QueueStatus::Waiting, QueueStatus::Called], true)) {
                        $this->workflow->startService($queue, $actor);
                    }
                    $this->workflow->completeQueue($queue->refresh(), $actor);
                });
        });
    }

    private function isOpdClinicalVisit(Visit $visit): bool
    {
        return ! $this->isRchClinicalVisit($visit) && $visit->clinicalEncounters()
            ->where('facility_id', $visit->facility_id)
            ->where('patient_id', $visit->patient_id)
            ->whereHas('department', fn ($query) => $query->where('facility_id', $visit->facility_id)->where('code', 'OPD'))
            ->exists();
    }

    private function hasUnreleasedEligibleLaboratoryWork(Visit $visit): bool
    {
        return $visit->laboratoryOrders()->where('facility_id', $visit->facility_id)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->whereHas('items', fn ($query) => $query
                ->whereNotIn('status', ['completed', 'cancelled', 'not_performed', 'entered_in_error'])
                ->where(fn ($result) => $result->whereNull('result_status')
                    ->orWhere('result_status', '!=', LaboratoryResultStatus::Released->value))
                ->where(fn ($item) => $item->financiallyCleared()
                    // Include work already started under the audited laboratory override.
                    ->orWhereNotNull('sample_id')
                    ->orWhereIn('result_status', ['pending_verification', 'verified'])))
            ->exists();
    }

    private function isRchClinicalVisit(Visit $visit): bool
    {
        return $visit->destinationDepartment?->code === 'RCH'
            && $visit->clinicalEncounters()->where('encounter_type', ClinicalEncounterType::Rch)->exists();
    }

    public function requiresDoctorReview(Visit $visit): bool
    {
        if ($this->isRchClinicalVisit($visit)) {
            return true;
        }

        $hasDirectLaboratoryOrder = LaboratoryOrder::query()
            ->where('visit_id', $visit->id)
            ->where('facility_id', $visit->facility_id)
            ->where('source', LaboratoryOrder::SOURCE_RECEPTION_DIRECT)
            ->exists();
        $hasClinicianLaboratoryOrder = LaboratoryOrder::query()
            ->where('visit_id', $visit->id)
            ->where('facility_id', $visit->facility_id)
            ->where('source', '!=', LaboratoryOrder::SOURCE_RECEPTION_DIRECT)
            ->exists();
        if ($hasDirectLaboratoryOrder && ! $hasClinicianLaboratoryOrder) {
            return false;
        }

        $setting = WorkflowSetting::query()
            ->where('facility_id', $visit->facility_id)
            ->where('key', 'require_doctor_review_after_laboratory')
            ->first();
        $value = $setting?->value ?? false;
        if (is_array($value)) {
            $value = reset($value);
        }

        return filter_var($value, FILTER_VALIDATE_BOOL);
    }

    /** @return array<int, string> */
    private function blockers(Visit $visit): array
    {
        $blockers = [];

        if (Invoice::query()
            ->where('visit_id', $visit->id)
            ->where('facility_id', $visit->facility_id)
            ->where('balance_amount', '>', 0)
            ->whereNotIn('invoice_status', ['voided', 'cancelled'])
            ->exists()) {
            $blockers[] = 'payment';
        }

        // Billing-only visits track money only: an unpaid charge is the sole reason to stay open.
        if (app(WorkflowModeService::class)->isBillingOnly($visit)) {
            return $blockers;
        }

        if (Prescription::query()
            ->where('visit_id', $visit->id)
            ->where('facility_id', $visit->facility_id)
            ->whereIn('status', [
                PrescriptionStatus::Draft->value,
                PrescriptionStatus::Prescribed->value,
                PrescriptionStatus::AwaitingPayment->value,
                PrescriptionStatus::PartiallyDispensed->value,
            ])->exists()) {
            $blockers[] = 'pharmacy';
        }

        $uncollectedLaboratoryWork = LaboratoryOrder::query()
            ->where('visit_id', $visit->id)
            ->where('facility_id', $visit->facility_id)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->whereHas('items', fn ($query) => $query
                ->whereNull('sample_id')
                ->when($this->isOpdClinicalVisit($visit), fn ($items) => $items->financiallyCleared())
                ->where(fn ($query) => $query
                    ->whereNull('result_status')
                    ->orWhereNotIn('result_status', ['verified', 'released', 'cancelled', 'entered_in_error']))
                ->whereNotIn('status', ['completed', 'cancelled', 'not_performed', 'entered_in_error']))
            ->exists();
        if ($uncollectedLaboratoryWork) {
            $blockers[] = 'laboratory';
        }

        if ($this->requiresDoctorReview($visit) && $this->hasPendingLaboratoryReview($visit)) {
            $blockers[] = 'doctor_review';
        }

        if ($visit->clinicalEncounters()
            ->whereHas('procedureOrders', fn ($query) => $query->whereIn('status', [
                ProcedureOrderStatus::Ordered->value,
                ProcedureOrderStatus::AwaitingPayment->value,
                ProcedureOrderStatus::Scheduled->value,
                ProcedureOrderStatus::InProgress->value,
            ]))->exists()) {
            $blockers[] = 'procedure';
        }

        $hasActiveAdmission = ObservationAdmission::query()
            ->where('visit_id', $visit->id)
            ->where('facility_id', $visit->facility_id)
            ->whereIn('status', ['awaiting_payment', 'awaiting_bed', 'admitted', 'under_observation', 'ready_for_discharge'])
            ->exists();
        $hasPendingAdmissionDecision = ClinicalEncounter::query()
            ->where('visit_id', $visit->id)
            ->where('facility_id', $visit->facility_id)
            ->whereIn('outcome', ['admitted_bed_rest', 'observation'])
            ->exists()
            && ObservationAdmission::query()->where('visit_id', $visit->id)
                ->where('facility_id', $visit->facility_id)->doesntExist();
        if ($hasActiveAdmission || $hasPendingAdmissionDecision) {
            $blockers[] = 'admission';
        }

        $activeQueueCodes = PatientQueue::query()
            ->where('visit_id', $visit->id)
            ->where('facility_id', $visit->facility_id)
            ->whereIn('queue_status', [
                QueueStatus::Waiting->value,
                QueueStatus::Called->value,
                QueueStatus::Serving->value,
            ])
            ->whereHas('department', fn ($query) => $query->whereIn('code', ['PHA', 'LAB', 'PRC', 'PRO', 'BED', 'OPD']))
            ->with('department:id,code')
            ->get()
            ->pluck('department.code');

        if ($activeQueueCodes->contains('PHA')) {
            $blockers[] = 'pharmacy';
        }
        if ($activeQueueCodes->contains('LAB')) {
            $blockers[] = 'laboratory';
        }
        if ($activeQueueCodes->intersect(['PRC', 'PRO'])->isNotEmpty()) {
            $blockers[] = 'procedure';
        }
        if ($activeQueueCodes->contains('BED')) {
            $blockers[] = 'admission';
        }

        return array_values(array_unique($blockers));
    }

    private function hasPendingLaboratoryReview(Visit $visit): bool
    {
        if ($this->isOpdClinicalVisit($visit)) {
            return $this->hasUnreleasedEligibleLaboratoryWork($visit) || $this->hasReleasedUnreviewedResult($visit);
        }

        $hasUnreleasedWork = LaboratoryOrder::query()
            ->where('visit_id', $visit->id)
            ->where('facility_id', $visit->facility_id)
            ->whereNotIn('status', ['completed', 'cancelled'])
            ->exists();

        return $hasUnreleasedWork || $this->hasReleasedUnreviewedResult($visit);
    }

    /** @param array<int, string> $blockers */
    private function legacyStatusAndQueue(Visit $visit, array $blockers): array
    {
        $rch = $this->isRchClinicalVisit($visit);
        $priority = [
            'payment' => [VisitStatus::AwaitingPayment, ['BIL']],
            'admission' => [$this->admissionVisitStatus($visit), ['BED']],
            'laboratory' => [VisitStatus::AwaitingLab, ['LAB']],
            'doctor_review' => [
                $this->hasReleasedUnreviewedResult($visit) ? VisitStatus::AwaitingDoctorReview : VisitStatus::AwaitingResults,
                $rch ? ['RCH'] : ['OPD'],
            ],
            'procedure' => [$rch ? VisitStatus::AwaitingDepartment : VisitStatus::AwaitingPayment, ['PRC', 'PRO']],
            'pharmacy' => [VisitStatus::AwaitingPharmacy, ['PHA']],
        ];

        if (in_array('doctor_review', $blockers, true)
            && ! array_intersect($blockers, ['admission', 'laboratory'])
            && $priority['doctor_review'][0] === VisitStatus::AwaitingDoctorReview
            && $this->isOpdClinicalVisit($visit)
            && ! $this->hasUnreleasedEligibleLaboratoryWork($visit)) {
            $priority = ['doctor_review' => $priority['doctor_review']] + $priority;
        }

        foreach ($priority as $blocker => [$status, $codes]) {
            if (! in_array($blocker, $blockers, true)) {
                continue;
            }
            $queue = PatientQueue::query()
                ->where('visit_id', $visit->id)
                ->where('facility_id', $visit->facility_id)
                ->whereIn('queue_status', ['waiting', 'called', 'serving'])
                ->when($rch && $blocker === 'procedure',
                    fn ($query) => $query->whereIn('department_id', ClinicalProcedureOrder::query()
                        ->join('services', 'services.id', '=', 'clinical_procedure_orders.service_id')
                        ->where('clinical_procedure_orders.visit_id', $visit->id)
                        ->where('clinical_procedure_orders.facility_id', $visit->facility_id)
                        ->whereIn('clinical_procedure_orders.status', ['ordered', 'scheduled', 'in_progress'])
                        ->select('services.department_id')),
                    fn ($query) => $query->whereHas('department', fn ($department) => $department->whereIn('code', $codes)))
                ->latest()
                ->first();

            return [$status, $queue, $blocker];
        }

        return [VisitStatus::InProgress, null, null];
    }

    public function pendingReviewResults(Visit $visit): Builder
    {
        return LaboratoryResult::query()
            ->where('facility_id', $visit->facility_id)
            ->whereHas('order', fn ($query) => $query
                ->where('facility_id', $visit->facility_id)
                ->where('patient_id', $visit->patient_id)
                ->where('visit_id', $visit->id)
                ->where('source', '!=', LaboratoryOrder::SOURCE_RECEPTION_DIRECT))
            ->where('result_status', 'released')
            ->when($this->isRchClinicalVisit($visit), fn ($query) => $query->whereHas('orderItem', fn ($item) => $item
                ->whereNotIn('status', ['cancelled', 'not_performed', 'entered_in_error'])))
            ->whereNull('reviewed_at');
    }

    public function hasReleasedUnreviewedResult(Visit $visit): bool
    {
        return $this->requiresDoctorReview($visit) && $this->pendingReviewResults($visit)->exists();
    }

    public function doctorReviewParent(Visit $visit): ?ClinicalEncounter
    {
        return $visit->clinicalEncounters()
            ->where('facility_id', $visit->facility_id)
            ->where('patient_id', $visit->patient_id)
            ->where('status', 'completed')
            ->whereHas('department', fn ($query) => $query
                ->where('facility_id', $visit->facility_id)->where('code', 'OPD'))
            ->whereHas('laboratoryOrders.results', fn ($query) => $query
                ->whereIn('id', $this->pendingReviewResults($visit)->select('laboratory_results.id')))
            ->latest('completed_at')->latest('id')->first();
    }

    // Caller holds the visit lock, shared by release, opening and completion.
    public function ensureDoctorReviewQueue(Visit $visit, $actor): ?PatientQueue
    {
        if ($this->isRchClinicalVisit($visit)) {
            return $this->workflow->createQueue($visit, $visit->destinationDepartment, $actor,
                VisitStatus::AwaitingDoctorReview, 'Laboratory results require RCH review', true);
        }

        $parent = $this->doctorReviewParent($visit);
        $department = Department::query()
            ->where('facility_id', $visit->facility_id)->where('code', 'OPD')
            ->where('is_active', true)->where('can_receive_patients', true)
            ->where('queue_enabled', true)
            ->when($parent, fn ($query) => $query->orderByRaw('id = ? desc', [$parent->department_id]))
            ->orderBy('id')->first();
        if (! $department) {
            throw ValidationException::withMessages(['visit' => 'An active OPD queue destination is required for laboratory review.']);
        }

        return $this->workflow->createQueue($visit, $department, $actor,
            VisitStatus::AwaitingDoctorReview, 'Laboratory results require doctor review', true);
    }

    private function admissionVisitStatus(Visit $visit): VisitStatus
    {
        if (ClinicalEncounter::query()
            ->where('visit_id', $visit->id)
            ->where('facility_id', $visit->facility_id)
            ->where('outcome', 'observation')
            ->exists()) {
            return VisitStatus::UnderObservation;
        }

        return ObservationAdmission::query()
            ->where('visit_id', $visit->id)
            ->where('facility_id', $visit->facility_id)
            ->whereIn('status', ['admitted', 'under_observation', 'ready_for_discharge'])
            ->exists()
                ? VisitStatus::UnderObservation
                : VisitStatus::AwaitingBed;
    }
}
