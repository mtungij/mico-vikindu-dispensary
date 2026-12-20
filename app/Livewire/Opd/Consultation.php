<?php

namespace App\Livewire\Opd;

use App\Enums\ClinicalOutcome;
use App\Enums\VisitStatus;
use App\Livewire\Forms\AppointmentForm;
use App\Livewire\Forms\ClinicalComplaintForm;
use App\Livewire\Forms\ClinicalEncounterForm;
use App\Livewire\Forms\DiagnosisForm;
use App\Livewire\Forms\LaboratoryOrderForm;
use App\Livewire\Forms\PhysicalExaminationForm;
use App\Livewire\Forms\PrescriptionItemForm;
use App\Livewire\Forms\ProcedureOrderForm;
use App\Livewire\Forms\ReferralForm;
use App\Models\ClinicalEncounter;
use App\Models\ClinicalProcedureOrder;
use App\Models\Department;
use App\Models\Diagnosis;
use App\Models\LaboratoryTest;
use App\Models\Medicine;
use App\Models\PrescriptionItem;
use App\Models\Service;
use App\Models\Visit;
use App\Services\ClinicalEncounterService;
use App\Services\DiagnosisService;
use App\Services\MedicineBillingReadinessService;
use App\Services\OpdConsultationAvailabilityService;
use App\Services\PrescriptionService;
use App\Services\ProcedureOrderService;
use App\Services\ServicePricingService;
use App\Services\VisitClosureService;
use App\Services\WorkflowModeService;
use App\Support\MedicationDirections;
use App\Support\Notifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class Consultation extends Component
{
    public Visit $visit;

    #[Locked]
    public ?ClinicalEncounter $encounter = null;

    #[Locked]
    public ?array $workflowBlocked = null;

    #[Locked]
    public ?array $workflowHistory = null;

    public ClinicalEncounterForm $form;

    public ClinicalComplaintForm $complaintForm;

    public PhysicalExaminationForm $examForm;

    public DiagnosisForm $diagnosisForm;

    public LaboratoryOrderForm $labForm;

    public PrescriptionItemForm $prescriptionItemForm;

    public ProcedureOrderForm $procedureForm;

    public AppointmentForm $appointmentForm;

    public ReferralForm $referralForm;

    public string $activeTab = 'summary';

    public string $saveState = '';

    public bool $icd10Selected = false;

    public ?int $editingDiagnosisId = null;

    public ?int $amendingDiagnosisId = null;

    public string $diagnosisAmendmentReason = '';

    public bool $showDiagnosisAmendmentModal = false;

    public ?int $editingPrescriptionItemId = null;

    public ?int $editingProcedureOrderId = null;

    public ?int $cancellingProcedureOrderId = null;

    public string $procedureCancellationReason = '';

    public bool $showProcedureCancellationModal = false;

    public ?int $amendingProcedureOrderId = null;

    public ?string $performedProcedureAmendmentNotes = null;

    public string $performedProcedureAmendmentReason = '';

    public bool $showPerformedProcedureAmendmentModal = false;

    public string $medicineSearch = '';

    public string $procedureSearch = '';

    public function mount(Visit $visit, ClinicalEncounterService $service): void
    {
        Gate::authorize('opd.consult');
        abort_unless($visit->facility_id === currentFacility()?->id, 403);
        abort_unless(auth()->user()?->belongsToCurrentFacility(), 403);
        $this->visit = $visit;
        $latestEncounter = $visit->clinicalEncounters()->with('department')->latest('id')->first();
        $policyEncounter = $visit->activeClinicalEncounter ?: $latestEncounter;
        if ($policyEncounter) {
            Gate::authorize('view', $policyEncounter);
        }
        try {
            $closure = app(VisitClosureService::class);
            $visit = $closure->resumeOpdAfterLaboratory($visit, auth()->user());
            $availability = app(OpdConsultationAvailabilityService::class)->resolve($visit, $latestEncounter);
            if (! $availability['allowed']) {
                if ($availability['reason_code'] === 'conflict') {
                    abort(response()->view('errors.workflow', ['message' => $availability['message']], 409));
                }
                if ($availability['show_history']) {
                    $this->workflowHistory = $availability;
                } else {
                    $this->workflowBlocked = $availability;

                    return;
                }
            }
            if ($availability['allowed'] && $closure->hasReleasedUnreviewedResult($visit)) {
                $visit = $closure->evaluate($visit, auth()->user());
            }

            $this->visit = $visit->load([
                'patient.primaryPayerProfile.insuranceProvider',
                'patient.primaryPayerProfile.corporateAccount',
                'patient.diagnoses',
                'latestCompletedTriageAssessment.assessor',
                'latestCompletedTriageAssessment.completedBy',
                'latestCompletedTriageAssessment.clinicalAlerts',
                'invoice.insuranceProvider',
                'invoice.corporateAccount',
                'currentDepartment',
                'currentAssignedUser',
                'currentQueue',
            ]);
            // A billing-only visit sent back to the doctor starts a new consultation.
            $reopened = $availability['allowed'] && app(WorkflowModeService::class)->isBillingOnly($visit)
                && ! in_array($visit->visit_status, [VisitStatus::Completed, VisitStatus::Cancelled, VisitStatus::Referred, VisitStatus::Discharged], true);
            $this->encounter = $this->visit->activeClinicalEncounter
                ?: (! $reopened && $visit->visit_status !== VisitStatus::AwaitingDoctorReview && $latestEncounter?->isTerminal()
                    ? $latestEncounter
                    : $service->startEncounter($this->visit, auth()->user()));
        } catch (ValidationException $exception) {
            abort(409, collect($exception->errors())->flatten()->implode(' '));
        }
        Gate::authorize('view', $this->encounter);
        $this->form->fillFromModel($this->encounter);
        // Billing-only facilities track money only, so the usual outcome is preselected.
        if (! $this->encounter->isReadOnly() && in_array($this->form->outcome, [null, '', ClinicalOutcome::Ongoing->value], true)
            && app(WorkflowModeService::class)->isBillingOnly($this->visit)) {
            $this->form->outcome = ClinicalOutcome::DischargedHome->value;
        }
        $this->appointmentForm->patient_id = $this->visit->patient_id;
        $this->appointmentForm->department_id = $this->encounter->department_id;
    }

    public function hydrate(): void
    {
        Gate::authorize('opd.consult');
        abort_unless($this->visit->facility_id === currentFacility()?->id && auth()->user()?->belongsToCurrentFacility(), 403);
        if ($this->encounter) {
            Gate::authorize('view', $this->encounter);
        }
        // The workflow card has navigation links only; reject forged clinical actions.
        abort_if($this->workflowBlocked !== null || $this->encounter === null, 409);
    }

    public function autosave(ClinicalEncounterService $service): void
    {
        $this->encounter = $this->encounter->refresh();
        if ($this->encounter->isReadOnly()) {
            throw ValidationException::withMessages(['encounter' => 'Consultation hii tayari imekamilika na haiwezi kuhaririwa.']);
        }
        $this->saveState = 'Inahifadhi...';
        $this->validateOnly('form.chief_complaint');
        $this->encounter = $service->saveDraft($this->encounter, $this->form->normalize(), auth()->user());
        $this->saveState = 'Imehifadhiwa';
    }

    public function saveDraft(ClinicalEncounterService $service): void
    {
        $this->resetErrorBag();

        try {
            $this->encounter = $this->encounter->refresh();
            if ($this->encounter->isReadOnly()) {
                throw ValidationException::withMessages(['encounter' => 'Consultation hii tayari imekamilika na haiwezi kuhaririwa.']);
            }
            $this->form->validate();
            $this->encounter = $service->saveDraft($this->encounter, $this->form->normalize(), auth()->user());
            Notifier::success('Draft saved successfully.');
        } catch (ValidationException $exception) {
            $this->showValidationFailure($exception);
        } catch (AuthorizationException) {
            $this->showAuthorizationFailure('You are not authorized to save this consultation draft.');
        }
    }

    public function addComplaint(ClinicalEncounterService $service): void
    {
        $this->complaintForm->validate();
        $service->addComplaint($this->encounter, $this->complaintForm->normalize(), auth()->user());
        $this->complaintForm->resetForm();
        Notifier::success('Complaint imeongezwa.');
    }

    public function saveExamination(ClinicalEncounterService $service): void
    {
        $this->examForm->validate();
        $service->updateExamination($this->encounter, $this->examForm->normalize(), auth()->user());
        $this->examForm->resetForm();
        Notifier::success('Examination imehifadhiwa.');
    }

    public function addDiagnosis(ClinicalEncounterService $service): void
    {
        Gate::authorize('diagnoses.create');
        $this->diagnosisForm->validate();
        $service->addDiagnosis($this->encounter, $this->diagnosisForm->normalize(), auth()->user());
        $this->diagnosisForm->resetForm();
        $this->icd10Selected = false;
        Notifier::success('Diagnosis imeongezwa.');
    }

    public function editDiagnosis(int $diagnosisId, DiagnosisService $service): void
    {
        $diagnosis = $this->encounterDiagnosis($diagnosisId);
        $service->assertEditable($diagnosis, auth()->user());
        $this->diagnosisForm->fillFromModel($diagnosis);
        $this->editingDiagnosisId = $diagnosis->id;
        $this->icd10Selected = filled($diagnosis->icd10_code);
        $this->activeTab = 'diagnoses';
    }

    public function updateDiagnosis(DiagnosisService $service): void
    {
        $this->diagnosisForm->validate();
        $service->updateDiagnosis($this->encounterDiagnosis((int) $this->editingDiagnosisId), $this->diagnosisForm->normalize(), auth()->user());
        $this->cancelDiagnosisEdit();
        Notifier::success('Diagnosis updated successfully.');
    }

    public function removeDiagnosis(int $diagnosisId, DiagnosisService $service): void
    {
        $service->removeDiagnosis($this->encounterDiagnosis($diagnosisId), auth()->user());
        if ($this->editingDiagnosisId === $diagnosisId) {
            $this->cancelDiagnosisEdit();
        }
        Notifier::success('Diagnosis removed from this consultation.');
    }

    public function cancelDiagnosisEdit(): void
    {
        $this->editingDiagnosisId = null;
        $this->diagnosisForm->resetForm();
        $this->icd10Selected = false;
    }

    public function beginDiagnosisAmendment(int $diagnosisId): void
    {
        abort_unless(auth()->user()->can('clinical-encounters.amend'), 403);
        $diagnosis = $this->encounterDiagnosis($diagnosisId);
        Gate::authorize('update', $diagnosis);
        $this->diagnosisForm->fillFromModel($diagnosis);
        $this->amendingDiagnosisId = $diagnosis->id;
        $this->diagnosisAmendmentReason = '';
        $this->showDiagnosisAmendmentModal = true;
        $this->icd10Selected = filled($diagnosis->icd10_code);
    }

    public function amendDiagnosis(DiagnosisService $service): void
    {
        $this->diagnosisForm->validate();
        $service->amendDiagnosis($this->encounterDiagnosis((int) $this->amendingDiagnosisId), $this->diagnosisForm->normalize(), $this->diagnosisAmendmentReason, auth()->user());
        $this->showDiagnosisAmendmentModal = false;
        $this->amendingDiagnosisId = null;
        $this->diagnosisAmendmentReason = '';
        $this->diagnosisForm->resetForm();
        $this->icd10Selected = false;
        Notifier::success('Completed diagnosis amended with an audit record.');
    }

    #[On('icd10-selected')]
    public function selectIcd10(string $code, string $title): void
    {
        $this->diagnosisForm->icd10_code = $code;
        $this->diagnosisForm->diagnosis_name = $title;
        $this->icd10Selected = true;
    }

    public function updatedDiagnosisFormIcd10Code(): void
    {
        $this->icd10Selected = false;
    }

    public function updatedDiagnosisFormDiagnosisName(): void
    {
        $this->icd10Selected = false;
    }

    public function updatedFormOutcome(?string $outcome): void
    {
        if ($outcome === ClinicalOutcome::FollowUp->value) {
            $this->form->follow_up_required = true;
        }
    }

    public function addLabOrder(ClinicalEncounterService $service): void
    {
        $this->labForm->validate();

        try {
            $service->addLabOrder($this->encounter, $this->labForm->normalize(), auth()->user());
        } catch (AuthorizationException) {
            $message = 'You are not authorized to create laboratory orders.';
            $this->addError('labForm.service_ids', $message);

            return;
        }

        $this->labForm->resetForm();
        Notifier::success('Lab order imeundwa.');
    }

    public function addPrescription(ClinicalEncounterService $service): void
    {
        Gate::authorize('prescriptions.create');
        $this->synchronizeMedicationForm();
        $this->prescriptionItemForm->validate();
        try {
            $service->addPrescription($this->encounter, ['items' => [$this->prescriptionItemForm->normalize()]], auth()->user());
        } catch (ValidationException $exception) {
            $this->showMedicineValidationFailure($exception);

            return;
        }
        $this->prescriptionItemForm->resetForm();
        Notifier::success('Prescription imeundwa.');
    }

    public function editPrescriptionItem(int $prescriptionItemId, PrescriptionService $service): void
    {
        $item = PrescriptionItem::query()->whereHas('prescription', fn ($query) => $query->where('clinical_encounter_id', $this->encounter->id)->where('facility_id', currentFacility()?->id))->findOrFail($prescriptionItemId);
        $service->assertItemEditable($item, auth()->user());
        $this->prescriptionItemForm->fillFromModel($item);
        $this->editingPrescriptionItemId = $item->id;
        $this->activeTab = 'orders';
    }

    public function updatePrescriptionItem(PrescriptionService $service): void
    {
        $this->synchronizeMedicationForm();
        $this->prescriptionItemForm->validate();
        $item = PrescriptionItem::query()->whereHas('prescription', fn ($query) => $query->where('clinical_encounter_id', $this->encounter->id)->where('facility_id', currentFacility()?->id))->findOrFail($this->editingPrescriptionItemId);
        try {
            $service->updateItem($item, $this->prescriptionItemForm->normalize(), auth()->user());
        } catch (ValidationException $exception) {
            $this->showMedicineValidationFailure($exception);

            return;
        }
        $this->cancelPrescriptionEdit();
        Notifier::success('Dawa imesasishwa.');
    }

    public function removePrescriptionItem(int $prescriptionItemId, PrescriptionService $service): void
    {
        $item = PrescriptionItem::query()->whereHas('prescription', fn ($query) => $query->where('clinical_encounter_id', $this->encounter->id)->where('facility_id', currentFacility()?->id))->findOrFail($prescriptionItemId);
        $service->removeItem($item, auth()->user());
        if ($this->editingPrescriptionItemId === $prescriptionItemId) {
            $this->cancelPrescriptionEdit();
        }
        Notifier::success('Dawa imeondolewa.');
    }

    public function cancelPrescriptionEdit(): void
    {
        $this->editingPrescriptionItemId = null;
        $this->prescriptionItemForm->resetForm();
    }

    public function updatedPrescriptionItemFormMedicineId(?int $medicineId): void
    {
        $medicine = $medicineId
            ? Medicine::query()->forCurrentFacility()->with(['dosageForm', 'dispensingUnit', 'route'])->find($medicineId)
            : null;
        $this->prescriptionItemForm->dosage_form = $medicine?->dosageForm?->name;
        $route = MedicationDirections::normalizeRoute($medicine?->route?->name);
        if ($this->editingPrescriptionItemId === null) {
            $this->prescriptionItemForm->dose = '';
            $this->prescriptionItemForm->dose_choice = '';
            $this->prescriptionItemForm->custom_dose = '';
            $this->prescriptionItemForm->route_choice = $route ?? '';
            $this->prescriptionItemForm->route = $route;
            $this->prescriptionItemForm->custom_route = '';
            $this->resetCalculatedQuantity();
        } elseif (blank($this->prescriptionItemForm->route) && $route) {
            $this->prescriptionItemForm->route_choice = $route;
            $this->prescriptionItemForm->route = $route;
        }
    }

    public function selectMedicine(int $medicineId): void
    {
        $medicine = Medicine::query()->forCurrentFacility()->active()->findOrFail($medicineId);
        $readiness = app(MedicineBillingReadinessService::class)->inspect($medicine, $this->visit);
        if (! $readiness['ready']) {
            $this->addError('prescriptionItemForm.medicine_id', $medicine->name.': '.$readiness['label']);

            return;
        }
        $this->prescriptionItemForm->medicine_id = $medicine->id;
        $this->updatedPrescriptionItemFormMedicineId($medicine->id);
        $this->medicineSearch = '';
        $this->resetErrorBag('prescriptionItemForm.medicine_id');
    }

    public function selectProcedure(int $serviceId): void
    {
        $service = Service::query()->forCurrentFacility()->where('service_type', 'procedure')->where('is_active', true)->findOrFail($serviceId);
        $this->procedureForm->service_id = $service->id;
        $this->procedureSearch = '';
        $this->resetErrorBag(['procedureForm.service_id', 'procedureForm.procedure_name_snapshot']);
    }

    public function clearProcedure(): void
    {
        $this->procedureForm->service_id = null;
    }

    public function clearMedicine(): void
    {
        $this->prescriptionItemForm->medicine_id = null;
        $this->updatedPrescriptionItemFormMedicineId(null);
    }

    public function updatedPrescriptionItemFormDoseChoice(string $choice): void
    {
        $this->prescriptionItemForm->dose = $choice === 'custom' ? trim($this->prescriptionItemForm->custom_dose) : $choice;
        $this->recalculateMedicationQuantity();
    }

    public function updatedPrescriptionItemFormCustomDose(string $dose): void
    {
        if ($this->prescriptionItemForm->dose_choice === 'custom') {
            $this->prescriptionItemForm->dose = trim($dose);
            $this->recalculateMedicationQuantity();
        }
    }

    public function updatedPrescriptionItemFormFrequencyChoice(string $choice): void
    {
        $this->prescriptionItemForm->frequency = $choice === 'custom' ? trim($this->prescriptionItemForm->custom_frequency) : $choice;
        $this->recalculateMedicationQuantity();
    }

    public function updatedPrescriptionItemFormCustomFrequency(string $frequency): void
    {
        if ($this->prescriptionItemForm->frequency_choice === 'custom') {
            $this->prescriptionItemForm->frequency = trim($frequency);
            $this->recalculateMedicationQuantity();
        }
    }

    public function updatedPrescriptionItemFormRouteChoice(string $choice): void
    {
        $this->prescriptionItemForm->route = $choice === 'custom' ? trim($this->prescriptionItemForm->custom_route) : $choice;
    }

    public function updatedPrescriptionItemFormCustomRoute(string $route): void
    {
        if ($this->prescriptionItemForm->route_choice === 'custom') {
            $this->prescriptionItemForm->route = trim($route);
        }
    }

    public function updatedPrescriptionItemFormDose(): void
    {
        $this->recalculateMedicationQuantity();
    }

    public function updatedPrescriptionItemFormFrequency(): void
    {
        $this->recalculateMedicationQuantity();
    }

    public function updatedPrescriptionItemFormDurationValue(): void
    {
        $this->recalculateMedicationQuantity();
    }

    public function updatedPrescriptionItemFormDurationUnit(): void
    {
        $this->recalculateMedicationQuantity();
    }

    public function updatedPrescriptionItemFormQuantity($quantity): void
    {
        $calculated = MedicationDirections::calculateQuantity(
            $this->prescriptionItemForm->dose,
            $this->prescriptionItemForm->frequency,
            $this->prescriptionItemForm->duration_value,
            $this->prescriptionItemForm->duration_unit,
        );
        $this->prescriptionItemForm->quantity_manually_adjusted = filled($quantity)
            && ($calculated === null || abs((float) $quantity - $calculated) > 0.005);
    }

    private function synchronizeMedicationForm(): void
    {
        if (app(WorkflowModeService::class)->isBillingOnly($this->visit)) {
            $this->prescriptionItemForm->useBillingOnlyDefaults();

            return;
        }
        if (! $this->prescriptionItemForm->quantity_manually_adjusted) {
            $this->recalculateMedicationQuantity();
        }
    }

    private function recalculateMedicationQuantity(): void
    {
        $quantity = MedicationDirections::calculateQuantity(
            $this->prescriptionItemForm->dose,
            $this->prescriptionItemForm->frequency,
            $this->prescriptionItemForm->duration_value,
            $this->prescriptionItemForm->duration_unit,
        );
        $this->prescriptionItemForm->quantity_manually_adjusted = false;
        if ($quantity === null) {
            $this->prescriptionItemForm->quantity = null;
            $this->prescriptionItemForm->calculation_summary = null;

            return;
        }
        $this->prescriptionItemForm->quantity = rtrim(rtrim(number_format($quantity, 2, '.', ''), '0'), '.');
        $this->prescriptionItemForm->calculation_summary = sprintf(
            '%s × %s × %s %s = %s',
            $this->prescriptionItemForm->dose,
            MedicationDirections::displayFrequency($this->prescriptionItemForm->frequency),
            $this->prescriptionItemForm->duration_value,
            str($this->prescriptionItemForm->duration_unit)->replace('_', ' ')->toString(),
            $this->prescriptionItemForm->quantity,
        );
    }

    private function resetCalculatedQuantity(): void
    {
        $this->prescriptionItemForm->quantity = null;
        $this->prescriptionItemForm->quantity_manually_adjusted = false;
        $this->prescriptionItemForm->calculation_summary = null;
    }

    public function addProcedure(ClinicalEncounterService $service): void
    {
        Gate::authorize('procedure-orders.create');
        $this->procedureForm->validate();
        $service->addProcedureOrder($this->encounter, $this->procedureForm->normalize(), auth()->user());
        $this->procedureForm->resetForm();
        Notifier::success('Procedure order imeundwa.');
    }

    public function editProcedureOrder(int $procedureOrderId, ProcedureOrderService $service): void
    {
        $order = $this->encounterProcedureOrder($procedureOrderId);
        $service->assertOrderEditable($order, auth()->user());
        $this->procedureForm->fillFromModel($order);
        $this->editingProcedureOrderId = $order->id;
        $this->activeTab = 'orders';
    }

    public function updateProcedureOrder(ProcedureOrderService $service): void
    {
        $this->procedureForm->validate();
        $order = $this->encounterProcedureOrder((int) $this->editingProcedureOrderId);
        $service->updateOrder($order, $this->procedureForm->normalize(), auth()->user());
        $this->cancelProcedureEdit();
        Notifier::success('Procedure imesasishwa.');
    }

    public function removeProcedureOrder(int $procedureOrderId, ProcedureOrderService $service): void
    {
        $service->removeOrder($this->encounterProcedureOrder($procedureOrderId), auth()->user());
        if ($this->editingProcedureOrderId === $procedureOrderId) {
            $this->cancelProcedureEdit();
        }
        Notifier::success('Procedure imeondolewa.');
    }

    public function requestProcedureCancellation(int $procedureOrderId): void
    {
        $order = $this->encounterProcedureOrder($procedureOrderId);
        Gate::authorize('cancel', $order);
        $this->cancellingProcedureOrderId = $order->id;
        $this->procedureCancellationReason = '';
        $this->showProcedureCancellationModal = true;
    }

    public function cancelProcedureOrder(ProcedureOrderService $service): void
    {
        $service->cancelOrder($this->encounterProcedureOrder((int) $this->cancellingProcedureOrderId), $this->procedureCancellationReason, auth()->user());
        $this->showProcedureCancellationModal = false;
        $this->cancellingProcedureOrderId = null;
        $this->procedureCancellationReason = '';
        Notifier::success('Procedure cancelled and its invoice was reconciled.');
    }

    public function beginPerformedProcedureAmendment(int $procedureOrderId): void
    {
        abort_unless(auth()->user()->can('clinical-encounters.amend'), 403);
        $order = $this->encounterProcedureOrder($procedureOrderId);
        abort_unless($order->isPerformed(), 422);
        $this->amendingProcedureOrderId = $order->id;
        $this->performedProcedureAmendmentNotes = $order->notes;
        $this->performedProcedureAmendmentReason = '';
        $this->showPerformedProcedureAmendmentModal = true;
    }

    public function amendPerformedProcedure(ProcedureOrderService $service): void
    {
        $service->amendPerformedOrder($this->encounterProcedureOrder((int) $this->amendingProcedureOrderId), $this->performedProcedureAmendmentNotes, $this->performedProcedureAmendmentReason, auth()->user());
        $this->showPerformedProcedureAmendmentModal = false;
        $this->amendingProcedureOrderId = null;
        $this->performedProcedureAmendmentNotes = null;
        $this->performedProcedureAmendmentReason = '';
        Notifier::success('Performed procedure amendment recorded.');
    }

    public function cancelProcedureEdit(): void
    {
        $this->editingProcedureOrderId = null;
        $this->procedureForm->resetForm();
    }

    private function encounterProcedureOrder(int $procedureOrderId): ClinicalProcedureOrder
    {
        return ClinicalProcedureOrder::query()
            ->where('clinical_encounter_id', $this->encounter->id)
            ->where('facility_id', currentFacility()?->id)
            ->findOrFail($procedureOrderId);
    }

    private function encounterDiagnosis(int $diagnosisId): Diagnosis
    {
        return Diagnosis::query()
            ->where('clinical_encounter_id', $this->encounter->id)
            ->where('facility_id', currentFacility()?->id)
            ->findOrFail($diagnosisId);
    }

    public function createFollowUp(ClinicalEncounterService $service): void
    {
        Gate::authorize('appointments.create');
        $this->appointmentForm->validate();
        $service->createFollowUp($this->encounter, $this->appointmentForm->normalize(), auth()->user());
        $this->form->follow_up_required = true;
        $this->form->follow_up_date = Carbon::parse($this->appointmentForm->scheduled_start)->toDateString();
        Notifier::success('Follow-up appointment imeundwa.');
    }

    public function createReferral(ClinicalEncounterService $service): void
    {
        Gate::authorize('referrals.create');
        $this->referralForm->validate();
        $service->createReferral($this->encounter, $this->referralForm->normalize(), auth()->user());
        $this->form->outcome = ClinicalOutcome::Referred->value;
        $this->encounter->refresh();
        Notifier::success('Referral imeandaliwa.');
    }

    public function signOff(ClinicalEncounterService $service): void
    {
        $this->resetErrorBag();

        try {
            Gate::authorize('signOff', $this->encounter);
            $this->form->validate();
            $this->encounter = $service->signOff($this->encounter, auth()->user(), $this->form->normalize());
            $this->form->fillFromModel($this->encounter);
            Notifier::success('Consultation signed off successfully.');
        } catch (ValidationException $exception) {
            $this->showValidationFailure($exception);
        } catch (AuthorizationException) {
            $this->showAuthorizationFailure('Only an authorized doctor or clinician can sign off this consultation.');
        }
    }

    public function partialConsultation(ClinicalEncounterService $service): mixed
    {
        $this->resetErrorBag();
        try {
            Gate::authorize('complete', $this->encounter);
            $this->form->validate();
            $this->encounter = $service->partialCompleteEncounter($this->encounter, auth()->user(), $this->form->normalize());
            $this->visit = $this->visit->refresh();
            if (app(WorkflowModeService::class)->isBillingOnly($this->visit)) {
                Notifier::success('Mgonjwa ametumwa kwa cashier kulipia vipimo. Akilipa atarudi kwenye foleni yako.');

                return redirect()->route('opd.index');
            }
            Notifier::success('Initial treatment and orders sent. Consultation remains open.');
        } catch (ValidationException $exception) {
            $this->showValidationFailure($exception);
        } catch (AuthorizationException) {
            $this->showAuthorizationFailure('You are not authorized to pause this consultation.');
        }

        return null;
    }

    public function completeConsultation(ClinicalEncounterService $service): mixed
    {
        $this->resetErrorBag();
        $this->encounter = $this->encounter->refresh();
        if ($this->encounter->isReadOnly()) {
            $this->form->fillFromModel($this->encounter);

            return null;
        }

        try {
            Gate::authorize('complete', $this->encounter);
            $this->form->validate();
            $this->encounter = $service->completeEncounter(
                $this->encounter,
                auth()->user(),
                [
                    ...$this->form->normalize(),
                    'follow_up_scheduled_start' => $this->appointmentForm->scheduled_start,
                    'follow_up_reason' => $this->appointmentForm->reason,
                    'follow_up_department_id' => $this->appointmentForm->department_id,
                ],
            );
            $this->encounter = $this->encounter->refresh();
            $this->encounter->load(['completer', 'signer']);
            $this->form->fillFromModel($this->encounter);
            $this->resetErrorBag();
        } catch (ValidationException $exception) {
            $this->encounter = $this->encounter->refresh();
            $this->showValidationFailure($exception);

            return null;
        } catch (AuthorizationException) {
            $this->showAuthorizationFailure('You are not authorized to complete this consultation.');

            return null;
        }

        $destinations = $service->completionDestinations($this->encounter);
        $hasAwaitingMedicinePayment = $this->encounter->prescriptions()->where('status', 'awaiting_payment')->exists();
        $message = match ($this->encounter->outcome) {
            ClinicalOutcome::AdmittedBedRest => 'Consultation completed. Patient forwarded for admission.',
            ClinicalOutcome::Observation => 'Consultation completed. Patient forwarded to Observation.',
            ClinicalOutcome::Referred => 'Consultation completed. Referral recorded successfully.',
            ClinicalOutcome::FollowUp => 'Consultation completed. Follow-up scheduled successfully.',
            default => $hasAwaitingMedicinePayment
                ? 'Consultation completed. Medicine charges were sent to Billing.'
                : ($destinations === []
                ? 'Consultation completed. Visit completed.'
                : 'Consultation completed. Patient forwarded to '.collect($destinations)->join(', ', ' and').'.'),
        };
        Notifier::success($message);

        return redirect()->route('opd.index');
    }

    public function isReadOnly(): bool
    {
        $this->encounter->setRelation('visit', $this->visit);

        return $this->encounter->isReadOnly();
    }

    public function printSummary(): mixed
    {
        $this->resetErrorBag();

        try {
            Gate::authorize('print', $this->encounter);
        } catch (AuthorizationException) {
            $this->showAuthorizationFailure('You are not authorized to print this consultation summary.');

            return null;
        }

        Notifier::success('Printable consultation summary prepared.');

        return redirect()->route('clinical-encounters.print', $this->encounter);
    }

    private function showValidationFailure(ValidationException $exception): void
    {
        foreach ($exception->errors() as $field => $messages) {
            foreach ($messages as $message) {
                $this->addError($field, $message);
            }
        }

        Notifier::error('Please correct the highlighted consultation errors and try again.');
    }

    private function showMedicineValidationFailure(ValidationException $exception): void
    {
        foreach ($exception->errors() as $field => $messages) {
            $field = $field === 'medicine_id' ? 'prescriptionItemForm.medicine_id' : $field;
            foreach ($messages as $message) {
                $this->addError($field, $message);
            }
        }

        Notifier::error('Medicine order was not saved. Correct the highlighted issue and try again.');
    }

    private function showAuthorizationFailure(string $message): void
    {
        $this->addError('authorization', $message);
        Notifier::error($message);
    }

    /** Show the price this visit's payer would be charged for a service. */
    private function attachPriceLabel(Service $service): void
    {
        if (! $service->requires_payment) {
            $service->setAttribute('price_label', 'Bila malipo');
            $service->setAttribute('price_ready', true);

            return;
        }

        $invoice = $this->visit->invoice;
        $profile = $invoice?->patientPayerProfile ?? $this->visit->payerProfile;
        $price = app(ServicePricingService::class)->getCurrentPrice(
            $service,
            $invoice?->payer_type ?? $this->visit->payer_type,
            $invoice?->insurance_provider_id ?? $profile?->insurance_provider_id,
            $invoice?->corporate_account_id ?? $profile?->corporate_account_id,
        );

        $service->setAttribute('price_label', $price ? $price->currency.' '.number_format((float) $price->amount) : 'Bei haijawekwa');
        $service->setAttribute('price_amount', $price ? (float) $price->amount : null);
        $service->setAttribute('price_ready', $price !== null);
    }

    public function render(): View
    {
        if ($this->workflowBlocked !== null) {
            return view('livewire.opd.workflow-blocked', [
                'state' => $this->workflowBlocked,
                'actions' => app(OpdConsultationAvailabilityService::class)->navigation($this->visit, $this->workflowBlocked['reason_code'], auth()->user()),
            ])->layout('components.layouts.app', ['title' => $this->workflowBlocked['title'], 'description' => $this->visit->visit_number]);
        }

        $this->visit->loadMissing([
            'patient.primaryPayerProfile.insuranceProvider',
            'patient.primaryPayerProfile.corporateAccount',
            'patient.diagnoses',
            'latestCompletedTriageAssessment.assessor',
            'latestCompletedTriageAssessment.completedBy',
            'latestCompletedTriageAssessment.clinicalAlerts',
            'invoice.insuranceProvider',
            'invoice.corporateAccount',
            'currentDepartment',
            'currentAssignedUser',
            'currentQueue',
        ]);
        $canViewLaboratoryResults = auth()->user()->can('laboratory-results.view');
        $relations = [
            'provider',
            'completer',
            'signer',
            'complaints',
            'examinations',
            'diagnoses',
            'laboratoryOrders' => fn ($query) => $query->where('facility_id', currentFacility()?->id),
            'laboratoryOrders.items',
            'prescriptions.items.medicine.dispensingUnit',
            'procedureOrders.invoiceItem',
            'appointments',
            'referrals',
            'amendments',
        ];
        if ($canViewLaboratoryResults) {
            $relations['laboratoryOrders.items.results'] = fn ($query) => $query
                ->where('facility_id', currentFacility()?->id)
                ->with(['values', 'verifier', 'releaser'])
                ->orderByDesc('result_version');
        }
        $this->encounter->load($relations);

        if (! $canViewLaboratoryResults) {
            $this->encounter->laboratoryOrders->each(
                fn ($order) => $order->items->each(fn ($item) => $item->setRelation('results', new EloquentCollection)),
            );
        }

        $medicines = Medicine::query()->forCurrentFacility()
            ->active()
            ->with(['generic', 'dosageForm', 'dispensingUnit', 'route', 'service'])
            ->when(strlen($this->medicineSearch) >= 2, fn ($query) => $query->where(fn ($q) => $q->where('name', 'like', '%'.$this->medicineSearch.'%')->orWhere('brand_name', 'like', '%'.$this->medicineSearch.'%')->orWhereHas('generic', fn ($g) => $g->where('name', 'like', '%'.$this->medicineSearch.'%'))))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->limit(50)
            ->get();
        $readiness = app(MedicineBillingReadinessService::class);
        $medicines->each(fn (Medicine $medicine) => $medicine->setAttribute('billing_readiness', $readiness->inspect($medicine, $this->visit)));
        $selectedMedicine = $this->prescriptionItemForm->medicine_id
            ? Medicine::query()->forCurrentFacility()->with(['dosageForm', 'dispensingUnit'])->find($this->prescriptionItemForm->medicine_id)
            : null;
        $selectedMedicine?->setAttribute('billing_readiness', $readiness->inspect($selectedMedicine, $this->visit));

        $procedureServices = Service::query()->forCurrentFacility()
            ->where('service_type', 'procedure')
            ->where('is_active', true)
            ->when(trim($this->procedureSearch) !== '', fn ($query) => $query->where(fn ($q) => $q->where('name', 'like', '%'.trim($this->procedureSearch).'%')->orWhere('code', 'like', '%'.trim($this->procedureSearch).'%')))
            ->orderBy('name')
            ->limit(50)
            ->get();
        $selectedProcedure = $this->procedureForm->service_id
            ? Service::query()->forCurrentFacility()->find($this->procedureForm->service_id)
            : null;
        collect([...$procedureServices, $selectedProcedure])->filter()->each(fn (Service $service) => $this->attachPriceLabel($service));

        $labTests = LaboratoryTest::query()->forCurrentFacility()->with(['service', 'category', 'specimenType'])->where('is_active', true)->whereHas('service', fn ($query) => $query->where('is_active', true))->orderBy('name')->get();
        $labServices = Service::query()->forCurrentFacility()->where('service_type', 'laboratory_test')->where('is_active', true)->get();
        collect([...$labServices, ...$labTests->pluck('service')->filter()])->each(fn (Service $service) => $this->attachPriceLabel($service));

        return view('livewire.opd.consultation', [
            'labTests' => $labTests,
            'labServices' => $labServices,
            'procedureServices' => $procedureServices,
            'selectedProcedure' => $selectedProcedure,
            'medicines' => $medicines,
            'selectedMedicine' => $selectedMedicine,
            'billingOnly' => app(WorkflowModeService::class)->isBillingOnly($this->visit),
            'facilityHasMedicines' => $medicines->isNotEmpty() || Medicine::query()->forCurrentFacility()->exists(),
            'doseOptions' => MedicationDirections::doseOptions($selectedMedicine),
            'admissionConfigured' => Department::query()->forCurrentFacility()->where('code', 'BED')->where('is_active', true)->where('can_receive_patients', true)->where('queue_enabled', true)->exists(),
            'canViewLaboratoryResults' => $canViewLaboratoryResults,
        ])->layout('components.layouts.app', ['title' => 'OPD Consultation', 'description' => $this->visit->patient->fullName().' - '.$this->visit->visit_number]);
    }
}
