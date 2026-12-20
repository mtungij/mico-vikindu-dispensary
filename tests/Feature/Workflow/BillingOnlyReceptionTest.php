<?php

namespace Tests\Feature\Workflow;

use App\Enums\FacilityType;
use App\Enums\Gender;
use App\Enums\OwnershipType;
use App\Enums\PayerType;
use App\Enums\WorkflowMode;
use App\Livewire\Billing\Invoices\Show as InvoiceShow;
use App\Livewire\Patients\Index as PatientsIndex;
use App\Livewire\Settings\Workflow\Index as WorkflowSettingsIndex;
use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\Facility;
use App\Models\FacilitySetting;
use App\Models\InsuranceProvider;
use App\Models\Patient;
use App\Models\PaymentMethod;
use App\Models\Role;
use App\Models\Service;
use App\Models\StaffProfile;
use App\Models\User;
use App\Models\Visit;
use App\Services\PaymentConfirmationService;
use App\Services\ReceptionChargeService;
use App\Services\ReceptionDirectProcedureService;
use App\Services\ReceptionWorkflowService;
use App\Services\ServicePricingService;
use App\Services\WorkflowModeService;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\InsuranceProviderSeeder;
use Database\Seeders\JobTitleSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\ServiceCategorySeeder;
use Database\Seeders\ServicePriceSeeder;
use Database\Seeders\ServiceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class BillingOnlyReceptionTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Department $opd;

    private Service $consultation;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->superAdmin()->create(['email' => 'admin@dispensary.test']);
        Facility::query()->create([
            'name' => 'James Medical Dispensary', 'code' => 'JMD', 'facility_type' => FacilityType::Dispensary,
            'ownership_type' => OwnershipType::Private, 'phone_primary' => '+255700000000', 'region' => 'Dar es Salaam',
            'district' => 'Kinondoni', 'ward' => 'Kijitonyama', 'physical_address' => 'Kijitonyama',
            'setup_completed_at' => now(), 'setup_current_step' => 6, 'created_by' => $this->admin->id, 'updated_by' => $this->admin->id,
        ]);
        $this->seed([PermissionSeeder::class, RoleSeeder::class, DepartmentSeeder::class, JobTitleSeeder::class, InsuranceProviderSeeder::class, ServiceCategorySeeder::class, ServiceSeeder::class, ServicePriceSeeder::class, RolePermissionSeeder::class]);

        // OPD normally requires triage; billing-only must skip it regardless.
        $this->opd = Department::query()->where('code', 'OPD')->firstOrFail();
        $this->opd->update(['queue_enabled' => true, 'requires_triage' => true, 'requires_consultation' => true]);
        Department::query()->whereIn('code', ['TRI', 'BIL'])->update(['queue_enabled' => true, 'is_active' => true]);
        $this->consultation = Service::query()->where('department_id', $this->opd->id)->where('service_type', 'consultation')->firstOrFail();
        $pricing = app(ServicePricingService::class);
        $pricing->createPriceVersion(Service::query()->where('code', 'NEW-REG')->firstOrFail(), ['payer_type' => 'cash', 'amount' => 0, 'currency' => 'TZS'], $this->admin);
        $pricing->createPriceVersion($this->consultation, ['payer_type' => 'cash', 'amount' => 2000, 'currency' => 'TZS'], $this->admin);
    }

    public function test_billing_only_collects_consultation_at_reception_then_skips_triage_to_opd(): void
    {
        $this->billingOnly();

        $preview = app(ReceptionChargeService::class)->buildChargePreview(currentFacility(), true, $this->opd->id, $this->consultation->id, ['payer_type' => 'cash', 'require_payment_before_service' => false]);
        $this->assertSame('Cashier/Billing', $preview['next_step']);

        // Even when the form asks for "no payment first", billing-only forces it.
        $result = $this->register(['require_payment_before_service' => false]);
        $visit = $result['visit']->refresh();
        $this->assertSame(WorkflowMode::BillingOnly, $visit->workflow_mode);
        $this->assertSame('awaiting_payment', $visit->visit_status->value);
        $this->assertSame('BIL', $visit->currentDepartment->code);

        $this->pay($result['invoice'], 2000, $this->admin);

        $visit->refresh();
        $this->assertSame('OPD', $visit->currentDepartment->code);
        $this->assertSame('OPD', $visit->currentQueue->department->code);
        $this->assertFalse($visit->queues()->where('department_id', Department::query()->where('code', 'TRI')->value('id'))->exists());
    }

    public function test_full_mode_still_routes_through_triage(): void
    {
        $result = $this->register(['require_payment_before_service' => false]);
        $visit = $result['visit']->refresh();

        $this->assertSame(WorkflowMode::Full, $visit->workflow_mode);
        $this->assertSame('awaiting_triage', $visit->visit_status->value);
        $this->assertSame('TRI', $visit->currentDepartment->code);
    }

    public function test_billing_only_rejects_insured_patients_without_leaving_records(): void
    {
        $this->billingOnly();
        $provider = InsuranceProvider::query()->firstOrFail();

        try {
            app(ReceptionWorkflowService::class)->registerNewPatientAndVisit(
                $this->patientData(),
                ['payer_type' => 'insurance', 'insurance_provider_id' => $provider->id, 'membership_number' => 'INS-001', 'is_primary' => true],
                $this->visitData(),
                [],
                $this->admin,
            );
            $this->fail('Billing-only accepted an insured patient.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('payer_type', $exception->errors());
        }

        $this->assertSame(0, Patient::query()->count());
        $this->assertSame(0, Visit::query()->count());
    }

    public function test_registration_form_offers_only_cash_in_billing_only(): void
    {
        Livewire::actingAs($this->admin)->test(PatientsIndex::class)
            ->assertViewHas('registrationPayerTypes', PayerType::cases());

        $this->billingOnly();

        Livewire::actingAs($this->admin)->test(PatientsIndex::class)
            ->assertViewHas('registrationPayerTypes', [PayerType::Cash]);
    }

    public function test_reception_payment_switch_grants_and_revokes_only_its_own_permissions(): void
    {
        $role = Role::query()->where('name', 'receptionist')->firstOrFail();
        $this->assertTrue($role->hasPermissionTo('billing.view-invoice'));
        $this->assertFalse($role->hasPermissionTo('billing.receive-payment'));

        $this->billingOnly(receptionReceivesPayment: true);
        $receptionist = $this->receptionist();
        foreach (WorkflowModeService::RECEPTION_CASHIER_PERMISSIONS as $permission) {
            $this->assertTrue($receptionist->can($permission), "Reception should have {$permission}.");
        }

        // Reception can now take the money itself.
        $result = $this->register(actor: $receptionist);
        $this->pay($result['invoice'], 2000, $receptionist);
        $this->assertSame('OPD', $result['visit']->refresh()->currentDepartment->code);

        // Re-running the role seeder must not silently remove the switch's grants.
        $this->seed(RolePermissionSeeder::class);
        $this->assertTrue($this->fresh($receptionist)->can('billing.receive-payment'));

        // Switching back to full mode revokes what the switch granted, nothing more.
        app(WorkflowModeService::class)->update(currentFacility(), WorkflowMode::Full, false, $this->admin);
        $receptionist = $this->fresh($receptionist);
        $this->assertFalse($receptionist->can('billing.receive-payment'));
        $this->assertFalse($receptionist->can('cashier.sessions.open'));
        $this->assertTrue($receptionist->can('billing.view-invoice'));
        $this->assertTrue($receptionist->can('reception.register-patient'));
    }

    public function test_reception_cashier_registers_by_number_only_and_is_sent_to_the_invoice(): void
    {
        $this->billingOnly(receptionReceivesPayment: true);
        $receptionist = $this->receptionist();

        $component = Livewire::actingAs($receptionist)->test(PatientsIndex::class)
            ->assertViewHas('quickMode', true)
            ->call('create')
            ->assertSet('visit.destination_department_id', $this->opd->id)
            ->assertSet('visit.consultation_service_id', $this->consultation->id)
            ->assertSee('Sajili na toa tiketi')
            ->assertSee('Jina la mgonjwa')
            ->assertSee('Huduma (OPD)')
            ->assertDontSee('3. Mawasiliano')
            ->call('quickSave')
            ->assertHasErrors(['quickName'])
            ->set('quickName', '  Asha   Juma  Mwita ')
            ->call('quickSave')
            ->assertHasNoErrors()
            ->assertSet('quickName', '');

        $patient = Patient::query()->sole();
        $this->assertSame('Asha', $patient->first_name);
        $this->assertSame('Juma Mwita', $patient->last_name);
        $this->assertSame('Asha Juma Mwita', $patient->fullName());
        $this->assertSame(Gender::Unknown, $patient->gender);
        $this->assertSame('-', $patient->ageLabel());
        $this->assertTrue((bool) $patient->profile_incomplete);

        $visit = Visit::query()->sole();
        $this->assertSame(1, $visit->daily_number);
        $this->assertSame(WorkflowMode::BillingOnly, $visit->workflow_mode);
        $this->assertSame('awaiting_payment', $visit->visit_status->value);
        $this->assertSame('2000.00', $visit->invoice->patient_amount);

        // The ticket modal comes first; payment follows once reception continues.
        $component->assertNoRedirect()
            ->assertSet('showTicketModal', true)
            ->assertSet('ticketVisitId', $visit->id)
            ->assertSee($patient->fullName())
            ->assertSee('80mm')
            ->assertSee('58mm')
            ->assertSee(str_replace('/', '\\/', route('reception.visits.ticket', $visit)), false)
            ->call('continueAfterTicket')
            ->assertRedirect(route('billing.invoices.show', $visit->invoice));
    }

    public function test_ticket_modal_closes_without_redirect_when_reception_does_not_take_payment(): void
    {
        $this->billingOnly();
        $receptionist = $this->receptionist();

        Livewire::actingAs($receptionist)->test(PatientsIndex::class)
            ->call('create')
            ->set('quickName', 'Baraka')
            ->call('quickSave')
            ->assertSet('showTicketModal', true)
            ->assertSet('ticketNextUrl', null)
            ->assertSee('Funga')
            ->call('continueAfterTicket')
            ->assertNoRedirect()
            ->assertSet('showTicketModal', false);
    }

    public function test_ticket_prints_on_80mm_or_58mm_paper_and_is_audited(): void
    {
        $this->billingOnly();
        $this->actingAs($this->admin);
        $result = app(ReceptionWorkflowService::class)->registerNumberOnly($this->visitData(), $this->admin);
        $visit = $result['visit'];

        $this->get(route('reception.visits.ticket', ['visit' => $visit, 'paper' => '58']))
            ->assertOk()
            ->assertSee($result['daily_number'])
            ->assertSee('size: 58mm auto', false)
            ->assertSee('Lipa TSh 2,000')
            ->assertSee('NAMBA YAKO')
            ->assertSee('Utaitwa kwa jina au namba ya foleni');

        // Unknown sizes fall back to 80mm.
        $this->get(route('reception.visits.ticket', ['visit' => $visit, 'paper' => 'A4']))
            ->assertOk()
            ->assertSee('size: 80mm auto', false);

        $this->pay($result['invoice'], 2000, $this->admin);
        $this->actingAs($this->admin)->get(route('reception.visits.ticket', $visit))->assertOk()->assertSee('Imelipwa');

        $this->assertSame(3, ActivityLog::query()->where('event', 'visit_ticket_printed')->where('subject_id', $visit->id)->count());
    }

    public function test_ticket_has_no_payment_row_when_nothing_was_charged(): void
    {
        $this->billingOnly();
        foreach (['auto_add_consultation_fee', 'require_consultation_service'] as $key) {
            FacilitySetting::query()->updateOrCreate(['facility_id' => currentFacility()->id, 'key' => $key], ['value' => '0', 'type' => 'boolean', 'group' => 'reception_billing']);
        }
        $this->actingAs($this->admin);
        $result = app(ReceptionWorkflowService::class)->registerNumberOnly($this->visitData(), $this->admin);

        $this->assertSame('0.00', $result['invoice']->refresh()->patient_amount);
        $this->assertSame('awaiting_department', $result['visit']->refresh()->visit_status->value);
        $this->assertSame('OPD', $result['visit']->currentDepartment->code);

        Livewire::actingAs($this->admin)->test(PatientsIndex::class)
            ->call('create')
            ->assertSet('visit.consultation_service_id', $this->consultation->id)
            ->assertDontSee('Huduma (OPD)')
            ->assertSee('Kituo hakitozi consultation');
        $this->get(route('reception.visits.ticket', $result['visit']))
            ->assertOk()
            ->assertDontSee('Malipo')
            ->assertDontSee('Hakuna malipo')
            ->assertDontSee('Imelipwa');
    }

    public function test_ticket_print_is_forbidden_without_permission(): void
    {
        $this->billingOnly();
        $this->actingAs($this->admin);
        $visit = app(ReceptionWorkflowService::class)->registerNumberOnly($this->visitData(), $this->admin)['visit'];

        $outsider = User::factory()->create();
        StaffProfile::factory()->create(['user_id' => $outsider->id, 'facility_id' => currentFacility()->id]);
        $this->actingAs($outsider)->get(route('reception.visits.ticket', $visit))->assertForbidden();
    }

    public function test_daily_numbers_increase_skip_duplicate_checks_and_restart_each_day(): void
    {
        $this->billingOnly();
        $workflow = app(ReceptionWorkflowService::class);
        $this->actingAs($this->admin);

        $first = $workflow->registerNumberOnly($this->visitData(), $this->admin);
        $second = $workflow->registerNumberOnly($this->visitData(), $this->admin);
        $this->assertSame(today()->format('dm').'-001', $first['daily_number']);
        $this->assertSame(today()->format('dm').'-002', $second['daily_number']);
        $this->assertSame(today()->format('dm').'-002', $second['patient']->fullName());

        // A retried request with the same idempotency key must not burn a new number.
        $retryKey = $this->visitData();
        $workflow->registerNumberOnly($retryKey, $this->admin);
        $workflow->registerNumberOnly($retryKey, $this->admin);
        $this->assertSame(3, Visit::query()->count());

        $this->travel(1)->days();
        $tomorrow = $workflow->registerNumberOnly($this->visitData(), $this->admin);
        $this->assertSame(today()->format('dm').'-001', $tomorrow['daily_number']);
        // Yesterday's 001 and today's 001 are different patients, not duplicates.
        $this->assertSame(2, Patient::query()->where('first_name', 'like', '%-001')->count());
        $this->assertNotSame($first['daily_number'], $tomorrow['daily_number']);
    }

    public function test_number_only_registration_is_refused_in_full_mode(): void
    {
        $this->actingAs($this->admin);

        $this->expectException(ValidationException::class);
        app(ReceptionWorkflowService::class)->registerNumberOnly($this->visitData(), $this->admin);
    }

    public function test_unknown_gender_is_not_offered_on_human_forms(): void
    {
        Livewire::actingAs($this->admin)->test(PatientsIndex::class)
            ->assertViewHas('genders', Gender::selectable());
        $this->assertNotContains(Gender::Unknown, Gender::selectable());
    }

    public function test_named_quick_registration_shows_the_name_on_the_ticket(): void
    {
        $this->billingOnly();
        $this->actingAs($this->admin);
        $visit = app(ReceptionWorkflowService::class)->registerNumberOnly($this->visitData(), $this->admin, 'Neema Mollel')['visit'];

        $this->assertSame(1, $visit->daily_number);
        $this->get(route('reception.visits.ticket', $visit))
            ->assertOk()
            ->assertSee('MGONJWA')
            ->assertDontSee('NAMBA YAKO')
            ->assertSee('Neema Mollel');

        $this->expectException(ValidationException::class);
        app(ReceptionWorkflowService::class)->registerNumberOnly($this->visitData(), $this->admin, 'x');
    }

    public function test_full_mode_keeps_the_wizard_and_rejects_the_short_form(): void
    {
        Livewire::actingAs($this->admin)->test(PatientsIndex::class)
            ->assertViewHas('quickMode', false)
            ->call('create')
            ->assertSee('3. Mawasiliano')
            ->call('quickSave')
            ->assertStatus(404);
    }

    public function test_admin_enables_procedures_that_reception_charges_without_opd(): void
    {
        $this->billingOnly(receptionReceivesPayment: true);
        $dressing = $this->procedure('Dressing Minor', 5000);
        $circumcision = $this->procedure('Circumcision', 25000);
        $unpriced = $this->procedure('Suturing Bila Bei', null);
        $this->actingAs($this->admin);

        Livewire::test(WorkflowSettingsIndex::class)
            ->assertSee('Procedure za kulipia Reception moja kwa moja')
            ->assertSee('Haina bei')
            ->set('directProcedureIds', [(string) $dressing->id, (string) $unpriced->id])
            ->call('saveDirectProcedures');
        $this->assertSame([$dressing->id, $unpriced->id], app(ReceptionDirectProcedureService::class)->enabledIds(currentFacility()));

        $receptionist = $this->receptionist();
        $screen = Livewire::actingAs($receptionist)->test(PatientsIndex::class)
            ->call('create')
            ->assertSee('Procedure bila kwenda OPD')
            ->assertSee('Dressing Minor')
            ->assertDontSee('Circumcision')
            ->assertDontSee('Suturing Bila Bei')
            ->set('quickName', 'Asha Juma')
            ->set('quickProcedureIds', [(string) $dressing->id])
            ->assertSee('Mgonjwa analipia procedure hapa Reception')
            ->call('quickSave')
            ->assertHasNoErrors();

        $visit = Visit::query()->sole();
        $this->assertSame('BIL', $visit->destinationDepartment->code);
        $this->assertSame('awaiting_payment', $visit->visit_status->value);
        $this->assertSame(1, $visit->daily_number);
        $this->assertSame(['Dressing Minor'], $visit->invoice->items()->pluck('description')->all());
        $this->assertSame('5000.00', $visit->invoice->refresh()->balance_amount);
        $this->assertFalse($visit->queues()->where('department_id', $this->opd->id)->exists());
        $screen->assertSet('showTicketModal', false)->assertRedirect(route('billing.invoices.show', $visit->invoice));

        $this->pay($visit->invoice, 5000, $receptionist);

        $visit->refresh();
        $this->assertSame('completed', $visit->visit_status->value);
        $this->assertFalse($visit->queues()->where('department_id', $this->opd->id)->exists());

        // A procedure the administrator has not enabled cannot be charged at reception.
        $this->expectException(ValidationException::class);
        app(ReceptionWorkflowService::class)->registerDirectProcedures($receptionist, 'Baraka', [$circumcision->id]);
    }

    public function test_several_patients_are_registered_and_paid_at_once_and_each_gets_a_receipt(): void
    {
        $this->billingOnly(receptionReceivesPayment: true);
        $kubembea = $this->procedure('Kubembea', 2000);
        app(ReceptionDirectProcedureService::class)->save(currentFacility(), [$kubembea->id], $this->admin);
        $receptionist = $this->receptionist();

        Livewire::actingAs($receptionist)->test(PatientsIndex::class)
            ->call('create')
            ->set('quickProcedureIds', [(string) $kubembea->id])
            ->set('quickProcedureQty.'.$kubembea->id, '12')
            ->assertSee('Kubembea × 12')
            ->assertSee('TSh 24,000.00')
            ->call('quickSave')
            ->assertHasNoErrors()
            ->assertSet('showTicketModal', false)
            ->assertRedirect(route('billing.invoices.show', Visit::query()->sole()->invoice));

        $visit = Visit::query()->sole();
        $this->assertSame(today()->format('dm').'-001', $visit->patient->fullName());
        $item = $visit->invoice->items()->sole();
        $this->assertSame(12.0, (float) $item->quantity);
        $this->assertSame('24000.00', $visit->invoice->refresh()->balance_amount);

        $this->pay($visit->invoice, 24000, $receptionist);
        $this->assertSame('completed', $visit->refresh()->visit_status->value);
        $receipt = $visit->invoice->receipts()->sole();

        Livewire::actingAs($receptionist)->test(InvoiceShow::class, ['invoice' => $visit->invoice])
            ->set('receiptToPrintId', $receipt->id)
            ->assertSee('Risiti kwa kila mgonjwa')
            ->assertSee('each: true', false);

        $print = $this->actingAs($receptionist)->get(route('billing.receipts.print', ['receipt' => $receipt, 'each' => '1']))
            ->assertOk()
            ->assertSeeTextInOrder(['RISITI YA MALIPO', 'Kubembea', '2,000.00', 'IMELIPWA', 'RISITI YA MALIPO', 'Kubembea', '2,000.00'])
            ->assertDontSeeText('24,000.00')
            ->assertDontSeeText(today()->format('dm').'-001')
            ->assertDontSeeText('BIL-')
            ->assertDontSeeText($visit->visit_number);
        $this->assertSame(12, substr_count($print->getContent(), 'RISITI YA MALIPO'));

        // Without the option a single combined receipt prints.
        $combined = $this->get(route('billing.receipts.print', $receipt))->assertOk()->assertSeeText('Kubembea x12');
        $this->assertSame(1, substr_count($combined->getContent(), 'RISITI YA MALIPO'));
    }

    public function test_reception_procedures_are_hidden_in_full_mode(): void
    {
        $this->billingOnly();
        $dressing = $this->procedure('Dressing Minor', 5000);
        app(ReceptionDirectProcedureService::class)->save(currentFacility(), [$dressing->id], $this->admin);
        $this->assertCount(1, app(ReceptionDirectProcedureService::class)->available(currentFacility()));

        app(WorkflowModeService::class)->update(currentFacility(), WorkflowMode::Full, false, $this->admin);

        $this->assertCount(0, app(ReceptionDirectProcedureService::class)->available(currentFacility()));
    }

    private function procedure(string $name, ?int $price): Service
    {
        $service = Service::query()->create([
            'facility_id' => currentFacility()->id,
            'service_category_id' => Service::query()->value('service_category_id'),
            'name' => $name, 'code' => 'PRC-'.Str::upper(Str::random(5)), 'service_type' => 'procedure',
            'requires_payment' => true, 'is_active' => true, 'created_by' => $this->admin->id,
        ]);
        if ($price !== null) {
            app(ServicePricingService::class)->createPriceVersion($service, ['payer_type' => 'cash', 'amount' => $price, 'currency' => 'TZS'], $this->admin);
        }

        return $service;
    }

    private function billingOnly(bool $receptionReceivesPayment = false): void
    {
        app(WorkflowModeService::class)->update(currentFacility(), WorkflowMode::BillingOnly, $receptionReceivesPayment, $this->admin);
    }

    private function register(array $visitOverrides = [], ?User $actor = null): array
    {
        $actor ??= $this->admin;
        $this->actingAs($actor);

        return app(ReceptionWorkflowService::class)->registerNewPatientAndVisit(
            $this->patientData(),
            ['payer_type' => 'cash', 'is_primary' => true],
            [...$this->visitData(), ...$visitOverrides],
            [],
            $actor,
        );
    }

    private function patientData(): array
    {
        return ['first_name' => 'Ka', 'last_name' => 'Ke', 'gender' => 'female', 'age_years' => 30, 'patient_status' => 'active'];
    }

    private function visitData(): array
    {
        return [
            'visit_type' => 'new_patient', 'payer_type' => 'cash', 'destination_department_id' => $this->opd->id,
            'consultation_service_id' => $this->consultation->id, 'priority' => 'normal', 'source' => 'walk_in',
            'registration_idempotency_key' => (string) Str::uuid(), 'require_payment_before_service' => true,
        ];
    }

    private function pay($invoice, int $amount, User $actor): void
    {
        $this->actingAs($actor);
        $cash = PaymentMethod::query()->firstOrCreate(
            ['facility_id' => currentFacility()->id, 'code' => 'CASH-BO'],
            ['name' => 'Cash', 'type' => 'cash', 'is_cash' => true, 'is_active' => true],
        );
        app(PaymentConfirmationService::class)->confirmPayment($invoice->refresh(), $cash, $amount, $actor);
    }

    private function receptionist(): User
    {
        $user = User::factory()->create();
        StaffProfile::factory()->create(['user_id' => $user->id, 'facility_id' => currentFacility()->id]);
        $user->assignRole('receptionist');

        return $this->fresh($user);
    }

    private function fresh(User $user): User
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return User::query()->findOrFail($user->id);
    }
}
