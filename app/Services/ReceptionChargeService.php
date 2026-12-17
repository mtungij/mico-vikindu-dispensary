<?php

namespace App\Services;

use App\Enums\PayerType;
use App\Enums\RchService;
use App\Enums\ServiceType;
use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\Facility;
use App\Models\FacilitySetting;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\Service;
use App\Models\ServicePrice;
use App\Models\WorkflowSetting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ReceptionChargeService
{
    public function __construct(
        private readonly FacilitySetupService $settings,
        private readonly ServicePricingService $pricing,
        private readonly InvoiceService $invoices,
        private readonly TriageRoutingService $triageRouting,
    ) {}

    public function resolveRegistrationService(Facility $facility, bool $isNewPatient): ?Service
    {
        // Returning registration is always free. Keep the waiver item-specific by
        // omitting only the registration line; all selected services bill normally.
        if (! $isNewPatient) {
            return null;
        }

        if (! $this->bool($facility, 'auto_add_registration_fee', true)) {
            return null;
        }

        if (! $this->bool($facility, 'charge_new_patient_registration', true)) {
            return null;
        }

        $configuredId = $this->value($facility, 'new_patient_registration_service_id');
        $service = $configuredId ? Service::query()->where('facility_id', $facility->id)->find((int) $configuredId) : null;

        $service ??= Service::query()
            ->where('facility_id', $facility->id)
            ->where('service_type', ServiceType::Registration->value)
            ->whereIn('code', ['NEW-REG', 'NEWREG'])
            ->where('is_active', true)
            ->first();

        $this->validateRegistrationService($service, $isNewPatient);

        return $service;
    }

    public function rchServices(Department $department): Builder
    {
        return Service::query()->where('facility_id', $department->facility_id)->where('is_active', true)
            ->where(function (Builder $query) use ($department): void {
                foreach (RchService::cases() as $service) {
                    $query->orWhere(fn (Builder $candidate) => $candidate
                        ->where('code', $service->value)
                        ->where('service_type', $service->serviceType())
                        ->when($service !== RchService::Ultrasound, fn (Builder $candidate) => $candidate->where('department_id', $department->id)));
                }
            });
    }

    public function resolveConsultationService(Facility $facility, Department $destination, ?int $consultationServiceId, string $visitType = 'new_patient'): ?Service
    {
        if ($destination->code === 'RCH') {
            return $this->rchServices($destination)->find($consultationServiceId)
                ?? throw ValidationException::withMessages(['consultation_service_id' => 'Select an active RCH service for this facility.']);
        }

        if (! $this->consultationFeeApplies($facility, $destination)) {
            return null;
        }

        if ($visitType === 'emergency') {
            if (! $this->bool($facility, 'charge_emergency_consultation', false)) {
                return null;
            }
            $configuredId = $this->value($facility, 'emergency_consultation_service_id');
            $consultationServiceId = filled($configuredId) ? (int) $configuredId : null;
            if (! $consultationServiceId) {
                throw ValidationException::withMessages(['consultation_service_id' => 'Huduma maalum ya consultation kwa visit type hii haijasanidiwa.']);
            }
        }

        if (! $consultationServiceId) {
            throw ValidationException::withMessages(['consultation_service_id' => 'Chagua consultation service kwa destination hii.']);
        }

        $service = Service::query()
            ->where('facility_id', $facility->id)
            ->where('department_id', $destination->id)
            ->where('service_type', ServiceType::Consultation->value)
            ->where('is_active', true)
            ->find($consultationServiceId);

        if (! $service) {
            throw ValidationException::withMessages(['consultation_service_id' => 'Consultation service si active, si ya destination iliyochaguliwa, au si ya facility hii.']);
        }

        return $service;
    }

    public function resolveRegistrationPrice(Service $service, PayerType $payerType, ?int $insuranceProviderId = null, ?int $corporateAccountId = null): ?ServicePrice
    {
        return $this->requiredPrice($service, $payerType, $insuranceProviderId, $corporateAccountId);
    }

    public function resolveConsultationPrice(Service $service, PayerType $payerType, ?int $insuranceProviderId = null, ?int $corporateAccountId = null): ?ServicePrice
    {
        if ($this->isFreeRchConsultation($service)) {
            return new ServicePrice(['amount' => RchService::FamilyPlanning->defaultPrice(), 'currency' => 'TZS']);
        }

        return $this->requiredPrice($service, $payerType, $insuranceProviderId, $corporateAccountId);
    }

    public function buildChargePreview(Facility $facility, bool $isNewPatient, ?int $destinationDepartmentId, ?int $consultationServiceId, array $payerData, array $laboratoryServiceIds = [], string $visitType = 'new_patient'): array
    {
        $payerType = PayerType::from($payerData['payer_type'] ?? 'cash');
        $warnings = [];
        $blocking = [];
        $lines = [];
        $destination = null;

        if ($destinationDepartmentId) {
            try {
                $destination = $this->destination($facility, $destinationDepartmentId);
            } catch (ValidationException $exception) {
                $blocking = array_merge($blocking, $this->messages($exception));
            }
        }

        try {
            $registration = $destination && $this->shouldApplyRegistrationFee($visitType, $destination)
                ? $this->resolveRegistrationService($facility, $isNewPatient)
                : null;
            if ($registration) {
                $price = $this->resolveRegistrationPrice($registration, $payerType, $payerData['insurance_provider_id'] ?? null, $payerData['corporate_account_id'] ?? null);
                $lines[] = $this->line('registration', $registration, $price, $payerType, ['charge_source' => 'patient_registration']);
            }
        } catch (ValidationException $exception) {
            $blocking = array_merge($blocking, $this->messages($exception));
        }

        if ($destination) {
            try {
                $consultation = $this->resolveConsultationService($facility, $destination, $consultationServiceId, $visitType);
                if ($consultation) {
                    $price = $this->resolveConsultationPrice($consultation, $payerType, $payerData['insurance_provider_id'] ?? null, $payerData['corporate_account_id'] ?? null);
                    $line = $this->line('consultation', $consultation, $price, $payerType, ['destination_department_id' => $destination->id]);
                    if ($destination->code === 'RCH') {
                        $line['service_name'] = RchService::from($consultation->code)->label();
                    }
                    $lines[] = $line;
                } elseif (! $destination->requires_consultation) {
                    $warnings[] = 'Destination hii haihitaji consultation fee.';
                }
            } catch (ValidationException $exception) {
                $blocking = array_merge($blocking, $this->messages($exception));
            }

            if (strtoupper((string) $destination->code) === 'LAB') {
                $laboratoryServices = Service::query()
                    ->where('facility_id', $facility->id)
                    ->where('service_type', ServiceType::LaboratoryTest->value)
                    ->where('is_active', true)
                    ->whereIn('id', collect($laboratoryServiceIds)->map(fn ($id) => (int) $id)->unique())
                    ->get();
                foreach ($laboratoryServices as $service) {
                    try {
                        $price = $this->requiredPrice($service, $payerType, $payerData['insurance_provider_id'] ?? null, $payerData['corporate_account_id'] ?? null);
                        $lines[] = $this->line('laboratory', $service, $price, $payerType, ['charge_source' => 'reception_direct']);
                    } catch (ValidationException $exception) {
                        $blocking = array_merge($blocking, $this->messages($exception));
                    }
                }
                if ($laboratoryServices->isEmpty()) {
                    $blocking[] = 'Chagua angalau kipimo kimoja cha maabara.';
                }
            }
        }

        $totals = $this->totals($lines);

        return [
            'registration' => collect($lines)->firstWhere('item_type', ServiceType::Registration->value),
            'consultation' => collect($lines)->firstWhere('kind', 'consultation'),
            'lines' => $lines,
            'total' => $totals['total'],
            'patient_amount' => $totals['patient_amount'],
            'insurance_amount' => $totals['insurance_amount'],
            'corporate_amount' => $totals['corporate_amount'],
            'payer_amount' => $totals['payer_amount'],
            'warnings' => $warnings,
            'blocking_errors' => $blocking,
            'next_step' => $this->nextStepLabel($payerType, $totals['patient_amount'], $this->paymentBeforeService($facility, $visitType, (bool) ($payerData['require_payment_before_service'] ?? true)), $destination),
        ];
    }

    public function validateChargeConfiguration(Facility $facility, bool $isNewPatient, Department $destination, ?Service $consultationService, PayerType $payerType, ?int $insuranceProviderId = null, ?int $corporateAccountId = null, string $visitType = 'new_patient'): array
    {
        $registration = $this->shouldApplyRegistrationFee($visitType, $destination)
            ? $this->resolveRegistrationService($facility, $isNewPatient)
            : null;
        if ($registration) {
            $this->resolveRegistrationPrice($registration, $payerType, $insuranceProviderId, $corporateAccountId);
        }

        if ($destination->code === 'RCH' || $this->consultationFeeApplies($facility, $destination)) {
            if (! $consultationService && $visitType !== 'emergency') {
                throw ValidationException::withMessages(['consultation_service_id' => 'Chagua consultation service kwa destination hii.']);
            }
            if ($consultationService) {
                $this->resolveConsultationPrice($consultationService, $payerType, $insuranceProviderId, $corporateAccountId);
            }
        }

        return [$registration, $consultationService];
    }

    /**
     * A consultation service is demanded only when the destination needs a
     * consultation and the facility has consultation charging switched on.
     */
    public function consultationFeeApplies(Facility $facility, Department $destination): bool
    {
        return $destination->requires_consultation
            && $this->bool($facility, 'auto_add_consultation_fee', true)
            && $this->bool($facility, 'require_consultation_service', true);
    }

    private function shouldApplyRegistrationFee(string $visitType, Department $destination): bool
    {
        if ($visitType === 'emergency') {
            return false;
        }
        if (in_array(strtoupper((string) $destination->code), ['LAB', 'PHA', 'PHARM', 'PRC', 'PRO', 'RCH'], true)) {
            return false;
        }

        return in_array($visitType, ['new_patient', 'returning_patient'], true);
    }

    public function createInitialInvoiceItems(Invoice $invoice, ?Service $registrationService, ?Service $consultationService, bool $isNewPatient, ?Department $destination, $actor): Invoice
    {
        if ($registrationService) {
            $this->createLine($invoice, $registrationService, [
                'auto_added' => true,
                'charge_source' => 'patient_registration',
                'patient_registration_type' => $isNewPatient ? 'new' : 'returning',
            ], $actor, 'registration_charge_auto_added');
        }

        if (! $isNewPatient && $destination && $this->shouldApplyRegistrationFee('returning_patient', $destination)
            && ! ActivityLog::query()->where('event', 'returning_patient_registration_waived')->where('subject_type', Invoice::class)->where('subject_id', $invoice->id)->exists()) {
            ActivityLog::query()->create([
                'user_id' => $actor->id,
                'event' => 'returning_patient_registration_waived',
                'subject_type' => Invoice::class,
                'subject_id' => $invoice->id,
                'new_values' => [
                    'reason' => 'returning_patient_registration',
                    'visit_id' => $invoice->visit_id,
                ],
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);
        }

        if ($consultationService) {
            $this->createLine($invoice, $consultationService, [
                'auto_added' => true,
                'charge_source' => $destination?->code === 'RCH' ? 'reception_rch_service' : 'reception_consultation',
                'destination_department_id' => $destination?->id,
            ], $actor, 'consultation_charge_auto_added', price: $this->resolveConsultationPrice(
                $consultationService, $invoice->payer_type, $invoice->patientPayerProfile?->insurance_provider_id, $invoice->patientPayerProfile?->corporate_account_id,
            ));
        }

        return $this->invoices->calculateTotals($invoice);
    }

    public function calculatePayerSplit(PayerType $payerType, float $amount): array
    {
        return $this->invoices->resolvePayerAmounts($payerType, $amount);
    }

    public function requestPatientCardReplacement(Patient $patient, array $data, $actor): Invoice
    {
        $facility = $patient->facility;
        $payerProfile = $patient->primaryPayerProfile;
        $payerType = $payerProfile?->payer_type ?? PayerType::Cash;
        $service = $this->resolvePatientCardReplacementService($facility);

        return DB::transaction(function () use ($patient, $payerProfile, $payerType, $service, $data, $actor): Invoice {
            $invoice = $this->invoices->createPatientInvoice($patient, $payerType, $payerProfile, $actor, 'Patient card replacement');
            $this->createLine($invoice, $service, [
                'auto_added' => false,
                'charge_source' => 'patient_card_replacement',
                'reason' => $data['reason'],
                'details' => $data['details'] ?? null,
            ], $actor, 'patient_card_replacement_charge_added', (float) ($data['quantity'] ?? 1));

            ActivityLog::query()->create([
                'user_id' => $actor->id,
                'event' => 'patient_card_replacement_requested',
                'subject_type' => Patient::class,
                'subject_id' => $patient->id,
                'new_values' => ['invoice_id' => $invoice->id, 'reason' => $data['reason']],
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);

            return $this->invoices->calculateTotals($invoice);
        });
    }

    public function destination(Facility $facility, int $departmentId): Department
    {
        $department = Department::query()
            ->where('facility_id', $facility->id)
            ->where('is_active', true)
            ->where('can_receive_patients', true)
            ->find($departmentId);

        if (! $department) {
            throw ValidationException::withMessages(['destination_department_id' => 'Destination si active, si ya facility hii, au hairuhusiwi kupokea wagonjwa.']);
        }

        return $department;
    }

    private function createLine(Invoice $invoice, Service $service, array $metadata, $actor, string $auditEvent, float $quantity = 1, ?ServicePrice $price = null): void
    {
        if ($invoice->items()
            ->where('service_id', $service->id)
            ->where('item_type', $service->service_type->value)
            ->exists()) {
            return;
        }

        $price ??= $this->requiredPrice($service, $invoice->payer_type, $invoice->patientPayerProfile?->insurance_provider_id, $invoice->patientPayerProfile?->corporate_account_id);
        $total = (float) $price->amount * $quantity;
        $split = $this->calculatePayerSplit($invoice->payer_type, $total);

        $rchSnapshot = ($metadata['charge_source'] ?? null) === 'reception_rch_service' ? [
            'facility_id' => $invoice->facility_id,
            'patient_id' => $invoice->patient_id,
            'visit_id' => $invoice->visit_id,
            'code_snapshot' => $service->code,
            'department_id' => $service->department_id,
            'description_snapshot' => $service->name,
            'gross_amount' => $total,
            'net_amount' => $split['patient_amount'] + $split['insurance_amount'] + ($split['corporate_amount'] ?? 0),
            'corporate_amount' => $split['corporate_amount'] ?? 0,
            'service_date' => today(),
        ] : [];

        $invoice->items()->create([
            ...$rchSnapshot,
            'service_id' => $service->id,
            'item_type' => $service->service_type->value,
            'description' => $service->name,
            'quantity' => $quantity,
            'unit_price' => $price->amount,
            'total_amount' => $total,
            'payer_amount' => $split['payer_amount'],
            'insurance_amount' => $split['insurance_amount'],
            'patient_amount' => $split['patient_amount'],
            'status' => $invoice->payer_type === PayerType::Cash && ! $this->isFreeRchConsultation($service) ? 'pending' : 'covered',
            'metadata' => array_merge($metadata, ['service_code' => $service->code]),
            'created_by' => $actor->id,
        ]);

        ActivityLog::query()->create([
            'user_id' => $actor->id,
            'event' => $auditEvent,
            'subject_type' => Invoice::class,
            'subject_id' => $invoice->id,
            'new_values' => ['service_id' => $service->id, 'item_type' => $service->service_type->value, 'amount' => $total],
            'ip_address' => request()?->ip(),
            'user_agent' => request()?->userAgent(),
        ]);
    }

    private function isFreeRchConsultation(Service $service): bool
    {
        return $service->code === RchService::FamilyPlanning->value && $service->service_type === ServiceType::RchService;
    }

    private function requiredPrice(Service $service, PayerType $payerType, ?int $insuranceProviderId = null, ?int $corporateAccountId = null): ServicePrice
    {
        $price = $this->pricing->getCurrentPrice($service, $payerType, $insuranceProviderId, $corporateAccountId);
        if (($service->requires_payment || (RchService::tryFrom($service->code)?->defaultPrice() ?? 0) > 0) && ! $price) {
            ActivityLog::query()->create([
                'user_id' => auth()->id(),
                'event' => 'missing_service_price_blocked_registration',
                'subject_type' => Service::class,
                'subject_id' => $service->id,
                'new_values' => ['payer_type' => $payerType->value],
                'ip_address' => request()?->ip(),
                'user_agent' => request()?->userAgent(),
            ]);

            throw ValidationException::withMessages(['service_price' => "Huduma ya {$service->name} bado haijawekewa bei ya {$payerType->label()}."]);
        }

        return $price ?? new ServicePrice(['amount' => 0, 'currency' => 'TZS']);
    }

    private function line(string $kind, Service $service, ServicePrice $price, PayerType $payerType, array $metadata): array
    {
        $amount = (float) $price->amount;
        $split = $this->calculatePayerSplit($payerType, $amount);

        return [
            'kind' => $kind,
            'item_type' => $service->service_type->value,
            'service_id' => $service->id,
            'service_name' => $service->name,
            'amount' => $amount,
            'patient_amount' => $split['patient_amount'],
            'insurance_amount' => $split['insurance_amount'],
            'corporate_amount' => $payerType === PayerType::Corporate ? $split['payer_amount'] : 0,
            'payer_amount' => $split['payer_amount'],
            'metadata' => $metadata,
        ];
    }

    private function totals(array $lines): array
    {
        return [
            'total' => array_sum(array_column($lines, 'amount')),
            'patient_amount' => array_sum(array_column($lines, 'patient_amount')),
            'insurance_amount' => array_sum(array_column($lines, 'insurance_amount')),
            'corporate_amount' => array_sum(array_column($lines, 'corporate_amount')),
            'payer_amount' => array_sum(array_column($lines, 'payer_amount')),
        ];
    }

    private function resolvePatientCardReplacementService(Facility $facility): Service
    {
        $configuredId = $this->value($facility, 'patient_card_replacement_service_id');
        $service = $configuredId ? Service::query()->where('facility_id', $facility->id)->find((int) $configuredId) : null;
        $service ??= Service::query()->where('facility_id', $facility->id)->whereIn('code', ['CARD-REPLACE', 'CARDREP'])->where('is_active', true)->first();

        if (! $service || ! in_array($service->service_type, [ServiceType::AdministrativeService, ServiceType::Registration], true) || ! $service->is_active) {
            throw ValidationException::withMessages(['patient_card_replacement_service_id' => 'Huduma ya Patient Card Replacement haijasanidiwa vizuri.']);
        }

        return $service;
    }

    private function validateRegistrationService(?Service $service, bool $isNewPatient): void
    {
        if (! $service || $service->service_type !== ServiceType::Registration || ! $service->is_active) {
            $label = $isNewPatient ? 'New Patient Registration' : 'Returning Patient Registration';
            throw ValidationException::withMessages(['registration_service_id' => "Huduma ya {$label} haijasanidiwa vizuri."]);
        }
    }

    private function bool(Facility $facility, string $key, bool $default): bool
    {
        return (bool) $this->settings->getSetting($facility->loadMissing('settings'), $key, $default);
    }

    private function value(Facility $facility, string $key): mixed
    {
        $setting = FacilitySetting::query()->where('facility_id', $facility->id)->where('key', $key)->first();

        return filled($setting?->value) ? $setting->value : null;
    }

    private function messages(ValidationException $exception): array
    {
        return collect($exception->errors())->flatten()->values()->all();
    }

    private function nextStepLabel(PayerType $payerType, float $patientAmount, bool $paymentFirst, ?Department $destination): string
    {
        if (($paymentFirst || $destination?->code === 'RCH') && $patientAmount > 0) {
            return 'Cashier/Billing';
        }

        if ($destination) {
            try {
                if ($this->triageRouting->triageDepartment($destination)) {
                    return 'Triage';
                }
            } catch (ValidationException) {
                return 'Triage';
            }
        }

        return strtoupper((string) $destination?->code) === 'LAB' ? 'Laboratory' : 'Destination Queue';
    }

    private function paymentBeforeService(Facility $facility, string $visitType, bool $requested): bool
    {
        if ($visitType !== 'emergency') {
            return $requested || app(WorkflowModeService::class)->facilityIsBillingOnly($facility);
        }
        $bypass = WorkflowSetting::query()->where('facility_id', $facility->id)->where('key', 'allow_emergency_override')->value('value');

        return ! filter_var($bypass ?? true, FILTER_VALIDATE_BOOL);
    }
}
