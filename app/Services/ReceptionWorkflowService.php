<?php

namespace App\Services;

use App\Enums\Gender;
use App\Enums\PayerType;
use App\Enums\RchService;
use App\Enums\VisitStatus;
use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\Facility;
use App\Models\LaboratoryOrder;
use App\Models\Patient;
use App\Models\Visit;
use App\Models\VisitMovement;
use App\Models\WorkflowSetting;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReceptionWorkflowService
{
    public function __construct(
        private readonly PatientService $patients,
        private readonly PatientPayerService $payers,
        private readonly VisitService $visits,
        private readonly InvoiceService $invoices,
        private readonly QueueService $queues,
        private readonly WorkflowService $workflow,
        private readonly ReceptionChargeService $charges,
        private readonly LaboratoryOrderService $laboratoryOrders,
        private readonly PatientDuplicateDetectionService $duplicates,
        private readonly RchChildService $rchChildren,
        private readonly TriageRoutingService $triageRouting,
    ) {}

    public function registerNewPatientAndVisit(array $patientData, array $payerData, array $visitData, array $serviceIds = [], $actor = null, array $duplicateReview = []): array
    {
        if (($visitData['visit_type'] ?? 'new_patient') === 'returning_patient') {
            throw ValidationException::withMessages(['visit_type' => 'Returning visit lazima ichague mgonjwa aliyesajiliwa tayari.']);
        }
        $this->assertPayerAllowed($payerData);
        if ($existing = $this->existingRegistration($visitData)) {
            return $existing;
        }

        return DB::transaction(function () use ($patientData, $payerData, $visitData, $serviceIds, $actor, $duplicateReview): array {
            Facility::query()->whereKey(currentFacility()?->id)->lockForUpdate()->firstOrFail();
            if ($existing = $this->existingRegistration($visitData)) {
                return $existing;
            }
            $duplicateMatch = ($visitData['visit_type'] ?? 'new_patient') === 'emergency'
                ? $this->duplicates->detect([])
                : $this->validateDuplicateReview($patientData, $payerData, $actor, $duplicateReview);
            $patient = $this->patients->createPatient($patientData, $actor);
            $payerProfile = $this->payers->createProfile($patient, $payerData, $actor);
            $visitData['patient_payer_profile_id'] = $payerProfile->id;
            $visitData['payer_type'] = $payerProfile->payer_type->value;
            $destination = $this->charges->destination($patient->facility, (int) $visitData['destination_department_id']);
            $consultation = $this->charges->resolveConsultationService($patient->facility, $destination, $visitData['consultation_service_id'] ?? null, $visitData['visit_type'] ?? 'new_patient');
            if ($destination->code === 'RCH' && $consultation?->code === RchService::ChildMonitoring->value) {
                $this->rchChildren->profileForProgramme($patient);
            }
            $visitData['consultation_service_id'] = $consultation?->id;
            [$registration] = $this->charges->validateChargeConfiguration($patient->facility, true, $destination, $consultation, $payerProfile->payer_type, $payerProfile->insurance_provider_id, $payerProfile->corporate_account_id, $visitData['visit_type'] ?? 'new_patient');
            $visit = $this->visits->createVisit($patient, $visitData, $actor);
            $invoice = $this->invoices->createVisitInvoice($visit, [], $actor);
            $invoice = $this->charges->createInitialInvoiceItems($invoice, $registration, $consultation, true, $destination, $actor);
            $laboratoryOrder = null;
            if (strtoupper((string) $destination->code) === 'LAB') {
                if ($serviceIds === []) {
                    throw ValidationException::withMessages([
                        'selectedLaboratoryTestIds' => 'Chagua angalau kipimo kimoja cha maabara.',
                    ]);
                }
                $laboratoryOrder = $this->laboratoryOrders->createDirectOrder($visit, $invoice, $serviceIds, $actor);
                $invoice->refresh();
            }
            $visit = $this->applyPostChargeStatus($visit, $destination, (float) $invoice->items()->sum('patient_amount'), $this->paymentBeforeService($visitData, $patient->facility_id), $actor);
            $queue = null;
            if ($laboratoryOrder && (float) $invoice->balance_amount <= 0) {
                $this->laboratoryOrders->activateLaboratoryQueue($laboratoryOrder, $actor);
                $queue = $visit->queues()->where('department_id', $destination->id)->latest()->first();
            } elseif ($destination->code === 'RCH') {
                $queue = $this->workflow->createQueue($visit, $visit->currentDepartment, $actor, $visit->visit_status, 'RCH registration completed', true);
            } elseif (! $laboratoryOrder && $this->shouldCreateDestinationQueue($visit, $destination)) {
                $queue = $this->queues->createQueue($visit->load('destinationDepartment'), $actor);
            }

            ActivityLog::query()->create([
                'user_id' => $actor->id,
                'event' => 'visit_created',
                'subject_type' => Visit::class,
                'subject_id' => $visit->id,
                'old_values' => [],
                'new_values' => ['patient_id' => $patient->id, 'invoice_id' => $invoice->id, 'queue_id' => $queue?->id],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);
            if ($duplicateMatch['status'] !== 'none') {
                ActivityLog::query()->create([
                    'user_id' => $actor->id,
                    'event' => 'patient_created_despite_duplicate_match',
                    'subject_type' => $patient::class,
                    'subject_id' => $patient->id,
                    'old_values' => [],
                    'new_values' => [
                        'facility_id' => $patient->facility_id,
                        'matched_patient_ids' => $duplicateMatch['matched_patient_ids'],
                        'match_severity' => $duplicateMatch['status'],
                        'match_reasons' => $duplicateMatch['reasons'],
                        'override_reason' => $duplicateReview['reason'] ?? null,
                        'created_patient_id' => $patient->id,
                    ],
                    'ip_address' => request()?->ip(),
                    'user_agent' => request()?->userAgent(),
                ]);
            }

            return compact('patient', 'payerProfile', 'visit', 'invoice', 'queue', 'laboratoryOrder');
        });
    }

    /**
     * Billing-only fast path: no patient details at all. The patient is
     * known only by a day-stamped number, DDMM-NNN (e.g. 1712-047), where
     * NNN restarts at 001 each day.
     */
    /**
     * Billing-only quick registration. With a name the patient is recorded under
     * that name only; without one the daily number ("1712-047") becomes the name.
     */
    public function registerNumberOnly(array $visitData, $actor, ?string $patientName = null): array
    {
        $patientName = trim(preg_replace('/\s+/u', ' ', (string) $patientName));
        if ($patientName !== '' && (mb_strlen($patientName) < 2 || mb_strlen($patientName) > 120)) {
            throw ValidationException::withMessages(['quickName' => 'Jina la mgonjwa liwe na herufi 2 hadi 120.']);
        }
        if (! app(WorkflowModeService::class)->facilityIsBillingOnly(currentFacility())) {
            throw ValidationException::withMessages(['registration' => 'Usajili wa namba unapatikana kwenye mode ya kufuatilia malipo pekee tu.']);
        }
        if ($existing = $this->existingRegistration($visitData)) {
            return $existing;
        }

        return DB::transaction(function () use ($visitData, $actor, $patientName): array {
            // Same facility lock as normal registration, so two desks never share a number.
            $facility = Facility::query()->whereKey(currentFacility()?->id)->lockForUpdate()->firstOrFail();
            $number = (int) Visit::query()
                ->where('facility_id', $facility->id)
                ->whereDate('registered_at', today())
                ->max('daily_number') + 1;
            $label = today()->format('dm').'-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);

            // Without a name the number is the whole name, so queues, invoices and receipts show just "1712-047".
            [$firstName, $lastName] = $patientName !== '' ? array_pad(explode(' ', $patientName, 2), 2, '') : [$label, ''];
            $result = $this->registerNewPatientAndVisit([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'gender' => Gender::Unknown->value,
                'nationality' => 'Tanzanian',
                'patient_status' => 'active',
                'profile_incomplete' => true,
            ], [
                'payer_type' => PayerType::Cash->value,
                'is_primary' => true,
            ], [
                ...$visitData,
                'visit_type' => 'new_patient',
                'payer_type' => PayerType::Cash->value,
                'require_payment_before_service' => true,
            ], [], $actor, ['number_only' => true]);

            $result['visit']->forceFill(['daily_number' => $number])->save();
            $result['daily_number'] = $label;

            return $result;
        });
    }

    /**
     * Billing-only: reception charges procedures it is allowed to sell directly.
     * The visit goes to the cashier only and closes once paid; it never reaches OPD.
     *
     * $procedures is a list of service ids (one each) or [service id => quantity],
     * so several patients of one service (e.g. twelve children for kubembea) are
     * registered and paid for at once, and each still gets a receipt.
     * The name is optional: without one the visit is known by its daily number.
     *
     * @param  array<int|string, int|string>  $procedures
     */
    public function registerDirectProcedures($actor, ?string $patientName, array $procedures): array
    {
        $patientName = trim(preg_replace('/\s+/u', ' ', (string) $patientName));
        if ($patientName !== '' && (mb_strlen($patientName) < 2 || mb_strlen($patientName) > 120)) {
            throw ValidationException::withMessages(['quickName' => 'Jina la mgonjwa liwe na herufi 2 hadi 120.']);
        }
        $quantities = collect(array_is_list($procedures) ? array_fill_keys($procedures, 1) : $procedures)
            ->mapWithKeys(fn ($quantity, $serviceId) => [(int) $serviceId => (int) $quantity]);
        if ($quantities->contains(fn (int $quantity) => $quantity < 1 || $quantity > 500)) {
            throw ValidationException::withMessages(['quickProcedureQty' => 'Idadi ya kila procedure iwe kati ya 1 na 500.']);
        }
        $serviceIds = $quantities->keys()->all();
        $facility = currentFacility();
        if (! $facility || ! app(WorkflowModeService::class)->facilityIsBillingOnly($facility)) {
            throw ValidationException::withMessages(['registration' => 'Procedure za Reception zinapatikana kwenye mode ya kufuatilia malipo pekee tu.']);
        }
        $directProcedures = app(ReceptionDirectProcedureService::class);
        $services = $directProcedures->resolveSelection($facility, $serviceIds);
        $billing = Department::query()->where('facility_id', $facility->id)->where('code', 'BIL')
            ->where('is_active', true)->where('queue_enabled', true)->first();
        if (! $billing) {
            throw ValidationException::withMessages(['registration' => 'Foleni ya Cashier (Billing) haijawashwa.']);
        }

        return DB::transaction(function () use ($actor, $patientName, $services, $billing, $quantities): array {
            $facility = Facility::query()->whereKey(currentFacility()?->id)->lockForUpdate()->firstOrFail();
            $number = (int) Visit::query()->where('facility_id', $facility->id)->whereDate('registered_at', today())->max('daily_number') + 1;
            $label = today()->format('dm').'-'.str_pad((string) $number, 3, '0', STR_PAD_LEFT);
            if ($patientName === '') {
                $patientName = $label;
            }
            [$firstName, $lastName] = array_pad(explode(' ', $patientName, 2), 2, '');

            $patient = $this->patients->createPatient([
                'first_name' => $firstName,
                'last_name' => $lastName,
                'gender' => Gender::Unknown->value,
                'nationality' => 'Tanzanian',
                'patient_status' => 'active',
                'profile_incomplete' => true,
            ], $actor);
            $payerProfile = $this->payers->createProfile($patient, ['payer_type' => PayerType::Cash->value, 'is_primary' => true], $actor);
            $visit = $this->visits->createVisit($patient, [
                'patient_payer_profile_id' => $payerProfile->id,
                'payer_type' => PayerType::Cash->value,
                'visit_type' => 'new_patient',
                'destination_department_id' => $billing->id,
                'require_payment_before_service' => true,
                'priority' => 'normal',
            ], $actor);
            $visit->forceFill(['daily_number' => $number])->save();

            $invoice = $this->invoices->createVisitInvoice($visit, [], $actor);
            foreach ($services as $service) {
                $item = $this->invoices->addServiceItem($invoice, $service, $actor);
                $quantity = $quantities[$service->id] ?? 1;
                if ($quantity > 1) {
                    $total = round((float) $item->unit_price * $quantity, 2);
                    $item->update([
                        'quantity' => $quantity,
                        'gross_amount' => $total,
                        'total_amount' => $total,
                        'net_amount' => $total,
                        ...$this->invoices->resolvePayerAmounts(PayerType::Cash, $total),
                    ]);
                }
            }
            $invoice = app(InvoiceStatusService::class)->recalculate($invoice->refresh());
            $queue = $this->workflow->createQueue($visit, $billing, $actor, VisitStatus::AwaitingPayment, 'Procedure moja kwa moja Reception', true);

            ActivityLog::query()->create([
                'user_id' => $actor->id,
                'event' => 'visit_created',
                'subject_type' => Visit::class,
                'subject_id' => $visit->id,
                'old_values' => [],
                'new_values' => ['patient_id' => $patient->id, 'invoice_id' => $invoice->id, 'queue_id' => $queue?->id,
                    'reception_direct_procedures' => $quantities->all()],
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);

            return [
                'patient' => $patient,
                'payerProfile' => $payerProfile,
                'visit' => $visit->refresh(),
                'invoice' => $invoice,
                'queue' => $queue,
                'laboratoryOrder' => null,
                'daily_number' => $label,
            ];
        });
    }

    public function openReturningPatientVisit($patient, array $payerData, array $visitData, array $serviceIds, $actor, ?string $activeVisitOverrideReason = null): array
    {
        abort_unless($patient->facility_id === currentFacility()?->id && $actor->belongsToCurrentFacility(), 403);
        $visitData['visit_type'] = 'returning_patient';
        $this->assertPayerAllowed($payerData);

        return DB::transaction(function () use ($patient, $payerData, $visitData, $serviceIds, $actor, $activeVisitOverrideReason): array {
            $patient = Patient::query()->lockForUpdate()->findOrFail($patient->id);
            if ($existing = $this->existingRegistration($visitData)) {
                abort_unless($existing['patient']->id === $patient->id, 403);

                return $existing;
            }

            $destination = $this->charges->destination($patient->facility, (int) $visitData['destination_department_id']);
            $activeVisit = $patient->activeVisit()->first();
            $canOverride = $destination->code !== 'RCH' && $actor->can('reception.override-active-visit');
            if ($activeVisit) {
                if (! $canOverride) {
                    throw ValidationException::withMessages(['patient' => 'Mgonjwa tayari ana visit active '.$activeVisit->visit_number.'. Fungua visit hiyo au omba ruhusa ya kuunda nyingine.']);
                }
                if (mb_strlen(trim((string) $activeVisitOverrideReason)) < 10) {
                    throw ValidationException::withMessages(['activeVisitOverrideReason' => 'Eleza sababu ya kuunda visit nyingine kwa angalau herufi 10.']);
                }
            }

            $payerProfile = $patient->primaryPayerProfile ?? $this->payers->createProfile($patient, $payerData, $actor);
            $visitData['patient_payer_profile_id'] = $payerProfile->id;
            $visitData['payer_type'] = $payerProfile->payer_type->value;
            $consultation = $this->charges->resolveConsultationService($patient->facility, $destination, $visitData['consultation_service_id'] ?? null, $visitData['visit_type'] ?? 'returning_patient');
            if ($destination->code === 'RCH' && $consultation?->code === RchService::ChildMonitoring->value) {
                $this->rchChildren->profileForProgramme($patient);
            }
            $visitData['consultation_service_id'] = $consultation?->id;
            [$registration] = $this->charges->validateChargeConfiguration($patient->facility, false, $destination, $consultation, $payerProfile->payer_type, $payerProfile->insurance_provider_id, $payerProfile->corporate_account_id, $visitData['visit_type'] ?? 'returning_patient');
            $visit = $this->visits->createVisit($patient, $visitData, $actor, $canOverride);
            $invoice = $this->invoices->createVisitInvoice($visit, [], $actor);
            $invoice = $this->charges->createInitialInvoiceItems($invoice, $registration, $consultation, false, $destination, $actor);
            $laboratoryOrder = null;
            if (strtoupper((string) $destination->code) === 'LAB') {
                if ($serviceIds === []) {
                    throw ValidationException::withMessages([
                        'selectedLaboratoryTestIds' => 'Chagua angalau kipimo kimoja cha maabara.',
                    ]);
                }
                $laboratoryOrder = $this->laboratoryOrders->createDirectOrder($visit, $invoice, $serviceIds, $actor);
                $invoice->refresh();
            }
            $visit = $this->applyPostChargeStatus($visit, $destination, (float) $invoice->items()->sum('patient_amount'), $this->paymentBeforeService($visitData, $patient->facility_id), $actor);
            $queue = null;
            if ($laboratoryOrder && (float) $invoice->balance_amount <= 0) {
                $this->laboratoryOrders->activateLaboratoryQueue($laboratoryOrder, $actor);
                $queue = $visit->queues()->where('department_id', $destination->id)->latest()->first();
            } elseif ($destination->code === 'RCH') {
                $queue = $this->workflow->createQueue($visit, $visit->currentDepartment, $actor, $visit->visit_status, 'RCH registration completed', true);
            } elseif (! $laboratoryOrder && $this->shouldCreateDestinationQueue($visit, $destination)) {
                $queue = $this->queues->createQueue($visit->load('destinationDepartment'), $actor);
            }

            ActivityLog::query()->create([
                'user_id' => $actor->id,
                'event' => 'visit_created',
                'subject_type' => Visit::class,
                'subject_id' => $visit->id,
                'old_values' => [],
                'new_values' => ['patient_id' => $patient->id, 'invoice_id' => $invoice->id, 'queue_id' => $queue?->id, 'visit_type' => 'returning_patient'],
                'ip_address' => request()->ip(),
                'user_agent' => request()->userAgent(),
            ]);
            if ($activeVisit) {
                ActivityLog::query()->create([
                    'user_id' => $actor->id,
                    'event' => 'active_visit_override',
                    'subject_type' => Visit::class,
                    'subject_id' => $visit->id,
                    'old_values' => ['active_visit_id' => $activeVisit->id],
                    'new_values' => [
                        'facility_id' => $visit->facility_id,
                        'patient_id' => $patient->id,
                        'previous_active_visit_id' => $activeVisit->id,
                        'new_visit_id' => $visit->id,
                        'reason' => trim((string) $activeVisitOverrideReason),
                    ],
                    'ip_address' => request()?->ip(),
                    'user_agent' => request()?->userAgent(),
                ]);
            }

            return compact('patient', 'payerProfile', 'visit', 'invoice', 'queue', 'laboratoryOrder');
        });
    }

    private function validateDuplicateReview(array $patientData, array $payerData, $actor, array $review): array
    {
        // Number-only patients carry no identity, so name matching across days is meaningless.
        if (($review['number_only'] ?? false) === true) {
            return $this->duplicates->detect([]);
        }
        $matches = $this->duplicates->detect($patientData, $payerData);
        if ($matches['status'] === 'none') {
            return $matches;
        }

        $confirmed = (bool) ($review['confirmed'] ?? false);
        $reason = trim((string) ($review['reason'] ?? ''));
        if ($matches['status'] === 'exact') {
            $immutableIdentifierMatch = collect($matches['reasons'])->flatten()->contains(fn (string $code) => in_array($code, ['exact_nida', 'exact_passport'], true));
            if ($immutableIdentifierMatch) {
                throw ValidationException::withMessages(['duplicate' => 'NIDA au passport hii tayari imetumika. Chagua rekodi iliyopo; haiwezi kurudiwa.']);
            }
            if (! $actor?->can('patients.override-duplicate-warning')) {
                throw ValidationException::withMessages(['duplicate' => 'Mgonjwa huyu anaonekana tayari yupo kwenye mfumo. Chagua rekodi iliyopo.']);
            }
            if (! $confirmed || mb_strlen($reason) < 10) {
                throw ValidationException::withMessages(['duplicateOverrideReason' => 'Thibitisha kuwa huyu ni mgonjwa tofauti na eleza sababu kwa angalau herufi 10.']);
            }
        } elseif ($matches['status'] === 'probable' && (! $confirmed || mb_strlen($reason) < 5)) {
            throw ValidationException::withMessages(['duplicateOverrideReason' => 'Kuna mgonjwa anayefanana. Eleza kwa nini huyu ni mgonjwa tofauti.']);
        } elseif ($matches['status'] === 'weak' && ! $confirmed) {
            throw ValidationException::withMessages(['duplicate' => 'Hakiki rekodi zinazofanana, kisha thibitisha kuendelea kama mgonjwa mpya.']);
        }

        return $matches;
    }

    public function quickRegister(array $data, $actor): array
    {
        [$first, $last] = array_pad(explode(' ', trim($data['full_name']), 2), 2, 'Unknown');

        return $this->registerNewPatientAndVisit([
            'first_name' => $first,
            'last_name' => $last,
            'gender' => $data['gender'],
            'age_years' => $data['age_years'] ?? null,
            'date_of_birth_is_estimated' => true,
            'primary_phone' => $data['phone'] ?? null,
            'patient_status' => 'active',
            'profile_incomplete' => true,
        ], [
            'payer_type' => $data['payer_type'],
            'is_primary' => true,
        ], [
            'visit_type' => 'emergency',
            'payer_type' => $data['payer_type'],
            'destination_department_id' => $data['destination_department_id'],
            'consultation_service_id' => $data['consultation_service_id'] ?? null,
            'priority' => $data['priority'] ?? 'urgent',
            'source' => 'walk_in',
            'reason_for_visit' => $data['reason_for_visit'] ?? null,
            'require_payment_before_service' => false,
        ], [], $actor);
    }

    private function applyPostChargeStatus(Visit $visit, Department $destination, float $patientAmount, bool $paymentFirst, $actor): Visit
    {
        $billing = Department::query()->where('facility_id', $visit->facility_id)->where('code', 'BIL')->first();
        $rch = $destination->code === 'RCH';
        $triage = null;
        if (($paymentFirst || $rch) && $patientAmount > 0) {
            $status = VisitStatus::AwaitingPayment;
        } else {
            $triage = $this->triageRouting->triageDepartment($destination, $visit);
            $status = $triage ? VisitStatus::AwaitingTriage : VisitStatus::AwaitingDepartment;
        }
        if ($rch && $status === VisitStatus::AwaitingPayment && ! $billing?->queue_enabled) {
            throw ValidationException::withMessages(['destination_department_id' => 'Configure the Billing queue before registering RCH visits.']);
        }

        $toDepartment = match ($status) {
            VisitStatus::AwaitingPayment => $billing ?? $destination,
            VisitStatus::AwaitingTriage => $triage ?? $destination,
            default => $destination,
        };

        if ($visit->current_department_id !== $toDepartment->id || $visit->visit_status !== $status) {
            VisitMovement::query()->create([
                'facility_id' => $visit->facility_id,
                'visit_id' => $visit->id,
                'patient_id' => $visit->patient_id,
                'from_department_id' => $visit->current_department_id,
                'to_department_id' => $toDepartment->id,
                'movement_type' => $status === VisitStatus::AwaitingPayment ? 'reception_to_billing' : 'reception_to_destination',
                'status' => 'completed',
                'reason' => $status === VisitStatus::AwaitingPayment ? 'Payment required before service' : 'Reception registration completed',
                'moved_by' => $actor->id,
                'moved_at' => now(),
            ]);
        }

        $visit->update([
            'visit_status' => $status,
            'current_department_id' => $toDepartment->id,
            'updated_by' => $actor->id,
        ]);

        return $visit->refresh();
    }

    /**
     * Billing-only facilities serve cash patients only; reject other payers
     * before any pricing checks so reception sees the real reason.
     */
    private function assertPayerAllowed(array $payerData): void
    {
        if (($payerData['payer_type'] ?? PayerType::Cash->value) !== PayerType::Cash->value
            && app(WorkflowModeService::class)->facilityIsBillingOnly(currentFacility())) {
            throw ValidationException::withMessages(['payer_type' => 'Kituo kinatumia mode ya kufuatilia malipo pekee: wagonjwa wa cash tu wanaruhusiwa.']);
        }
    }

    private function paymentBeforeService(array $visitData, int $facilityId): bool
    {
        if (($visitData['visit_type'] ?? null) !== 'emergency') {
            // Billing-only facilities collect the consultation fee at reception, before the doctor.
            return app(WorkflowModeService::class)->facilityIsBillingOnly($facilityId)
                || (bool) ($visitData['require_payment_before_service'] ?? true);
        }

        $bypass = WorkflowSetting::query()->where('facility_id', $facilityId)->where('key', 'allow_emergency_override')->value('value');

        return ! filter_var($bypass ?? true, FILTER_VALIDATE_BOOL);
    }

    private function shouldCreateDestinationQueue(Visit $visit, Department $destination): bool
    {
        return $visit->visit_status === VisitStatus::AwaitingDepartment && $destination->queue_enabled;
    }

    private function existingRegistration(array $visitData): ?array
    {
        $key = $visitData['registration_idempotency_key'] ?? null;
        if (! $key) {
            return null;
        }
        $visit = Visit::query()
            ->where('facility_id', currentFacility()?->id)
            ->where('registration_idempotency_key', $key)
            ->with(['patient.primaryPayerProfile', 'invoice', 'queues'])
            ->first();
        if (! $visit) {
            return null;
        }

        return [
            'patient' => $visit->patient,
            'payerProfile' => $visit->payerProfile,
            'visit' => $visit,
            'invoice' => $visit->invoice,
            'queue' => $visit->queues->last(),
            'laboratoryOrder' => LaboratoryOrder::query()
                ->where('visit_id', $visit->id)
                ->where('source', LaboratoryOrder::SOURCE_RECEPTION_DIRECT)
                ->first(),
        ];
    }
}
