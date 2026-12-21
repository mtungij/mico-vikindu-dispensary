<?php

namespace Tests\Feature\Workflow;

use App\Enums\FacilityType;
use App\Enums\OwnershipType;
use App\Enums\QueueStatus;
use App\Enums\VisitStatus;
use App\Enums\WorkflowMode;
use App\Livewire\Billing\CollectionReport;
use App\Livewire\Billing\Dashboard;
use App\Livewire\Billing\Invoices\Show;
use App\Livewire\Opd\Consultation;
use App\Livewire\Reception\Queue;
use App\Livewire\Settings\Workflow\Index;
use App\Models\ClinicalEncounter;
use App\Models\Department;
use App\Models\Facility;
use App\Models\Invoice;
use App\Models\MedicineUnit;
use App\Models\Patient;
use App\Models\PatientQueue;
use App\Models\PaymentAllocation;
use App\Models\PaymentMethod;
use App\Models\PaymentRefund;
use App\Models\Permission;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\ServicePrice;
use App\Models\User;
use App\Models\Visit;
use App\Services\BillingOnlySettlementService;
use App\Services\CashierSessionService;
use App\Services\ClinicalEncounterService;
use App\Services\MedicineCatalogService;
use App\Services\PaymentConfirmationService;
use App\Services\PaymentRefundService;
use App\Services\VisitCancellationService;
use App\Services\WorkflowModeService;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\MinimalIcd10Seeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class BillingOnlyConsultationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->superAdmin()->create();
        Facility::query()->create([
            'name' => 'James Medical Dispensary', 'code' => 'JMD', 'facility_type' => FacilityType::Dispensary,
            'ownership_type' => OwnershipType::Private, 'phone_primary' => '+255700000000', 'region' => 'Dar es Salaam',
            'district' => 'Kinondoni', 'ward' => 'Kijitonyama', 'physical_address' => 'Kijitonyama',
            'setup_completed_at' => now(), 'created_by' => $this->admin->id, 'updated_by' => $this->admin->id,
        ]);
        $this->seed([PermissionSeeder::class, DepartmentSeeder::class, MinimalIcd10Seeder::class, RoleSeeder::class, RolePermissionSeeder::class]);
        foreach (Permission::query()->pluck('name') as $permission) {
            $this->admin->givePermissionTo($permission);
        }
        Department::query()->whereIn('code', ['OPD', 'BIL', 'LAB', 'PHA'])->update(['queue_enabled' => true, 'is_active' => true]);
        $this->actingAs($this->admin);
    }

    public function test_doctor_orders_go_to_the_cashier_and_payment_settles_them_without_lab_or_pharmacy(): void
    {
        $this->billingOnly();
        [$visit, $encounter] = $this->consultationWithOrders();

        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);

        $visit->refresh();
        $this->assertSame(VisitStatus::AwaitingPayment, $visit->visit_status);
        $this->assertSame('BIL', $visit->currentDepartment->code);
        $this->assertSame('BIL', $visit->currentQueue->department->code);
        $this->assertNoQueueAt($visit, ['LAB', 'PHA']);
        $invoice = $visit->invoice()->sole();
        $this->assertSame('1825.00', $invoice->balance_amount);

        $this->pay($invoice, 1825);

        $visit->refresh();
        $this->assertSame(VisitStatus::Completed, $visit->visit_status);
        $this->assertNoQueueAt($visit, ['LAB', 'PHA']);
        $order = $visit->laboratoryOrders()->sole();
        $this->assertSame('completed', $order->status->value);
        $this->assertSame(['completed'], $order->items()->pluck('status')->unique()->values()->all());
        $this->assertSame('dispensed', $encounter->prescriptions()->sole()->status->value);
        $this->assertDatabaseCount('dispensings', 0);
        $this->assertDatabaseHas('activity_logs', ['event' => 'billing_only_work_settled', 'subject_id' => $visit->id]);
    }

    public function test_partly_paid_bill_settles_only_what_was_paid_and_keeps_the_visit_at_the_cashier(): void
    {
        $this->billingOnly();
        [$visit, $encounter] = $this->consultationWithOrders();
        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);
        $invoice = $visit->invoice()->sole();
        $labCharge = $visit->laboratoryOrders()->sole()->items()->sole()->invoiceItem;

        // The patient pays for the test only and declines the medicine.
        $this->pay($invoice, 1000, [$labCharge->id => '1000.00']);

        $visit->refresh();
        $this->assertSame('completed', $visit->laboratoryOrders()->sole()->status->value);
        $this->assertNotSame('dispensed', $encounter->prescriptions()->sole()->status->value);
        $this->assertSame(VisitStatus::AwaitingPayment, $visit->visit_status);
        $this->assertSame('825.00', $invoice->refresh()->balance_amount);
        $this->assertNoQueueAt($visit, ['LAB', 'PHA']);
    }

    public function test_consultation_with_nothing_to_pay_closes_the_visit_immediately(): void
    {
        $this->billingOnly();
        $visit = $this->opdVisit();
        $encounter = app(ClinicalEncounterService::class)->startEncounter($visit, $this->admin);
        $this->prepareForCompletion($encounter);

        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);

        $this->assertSame(VisitStatus::Completed, $visit->refresh()->visit_status);
        $this->assertNoQueueAt($visit, ['BIL', 'LAB', 'PHA']);
    }

    public function test_paid_procedure_is_settled_without_a_procedure_queue(): void
    {
        $this->billingOnly();
        $visit = $this->opdVisit();
        $clinical = app(ClinicalEncounterService::class);
        $encounter = $clinical->startEncounter($visit, $this->admin);
        $category = ServiceCategory::query()->firstOrCreate(
            ['facility_id' => currentFacility()->id, 'code' => 'PRO'],
            ['name' => 'Procedures', 'category_type' => 'procedure', 'is_active' => true, 'created_by' => $this->admin->id],
        );
        $service = Service::query()->create(['facility_id' => currentFacility()->id, 'service_category_id' => $category->id, 'name' => 'Wound dressing', 'code' => 'DRESS', 'service_type' => 'procedure', 'requires_payment' => true, 'is_active' => true, 'created_by' => $this->admin->id]);
        ServicePrice::query()->create(['facility_id' => currentFacility()->id, 'service_id' => $service->id, 'payer_type' => 'cash', 'amount' => 3000, 'currency' => 'TZS', 'is_active' => true, 'created_by' => $this->admin->id]);
        $clinical->addProcedureOrder($encounter->refresh(), ['service_id' => $service->id], $this->admin);
        $this->prepareForCompletion($encounter);

        $clinical->completeEncounter($encounter->refresh(), $this->admin);
        $this->assertSame(VisitStatus::AwaitingPayment, $visit->refresh()->visit_status);
        $this->assertSame('3000.00', $visit->invoice()->sole()->balance_amount);

        $this->pay($visit->invoice()->sole(), 3000);

        $this->assertSame('completed', $encounter->procedureOrders()->sole()->status->value);
        $this->assertSame(VisitStatus::Completed, $visit->refresh()->visit_status);
        $this->assertSame(['BIL', 'OPD'], PatientQueue::query()->where('visit_id', $visit->id)->with('department')->get()->pluck('department.code')->unique()->sort()->values()->all());
    }

    public function test_procedure_picker_searches_and_shows_prices(): void
    {
        $this->billingOnly();
        $visit = $this->opdVisit();
        $category = ServiceCategory::query()->firstOrCreate(
            ['facility_id' => currentFacility()->id, 'code' => 'PRO'],
            ['name' => 'Procedures', 'category_type' => 'procedure', 'is_active' => true, 'created_by' => $this->admin->id],
        );
        $dressing = Service::query()->create(['facility_id' => currentFacility()->id, 'service_category_id' => $category->id, 'name' => 'Dressing - Minor', 'code' => 'DRESS', 'service_type' => 'procedure', 'requires_payment' => true, 'is_active' => true, 'created_by' => $this->admin->id]);
        ServicePrice::query()->create(['facility_id' => currentFacility()->id, 'service_id' => $dressing->id, 'payer_type' => 'cash', 'amount' => 3000, 'currency' => 'TZS', 'is_active' => true, 'created_by' => $this->admin->id]);
        Service::query()->create(['facility_id' => currentFacility()->id, 'service_category_id' => $category->id, 'name' => 'Circumcision', 'code' => 'CIRC', 'service_type' => 'procedure', 'requires_payment' => true, 'is_active' => true, 'created_by' => $this->admin->id]);

        $component = Livewire::test(Consultation::class, ['visit' => $visit])
            ->set('activeTab', 'orders')
            ->assertSee('Dressing - Minor')
            ->assertSee('TZS 3,000')
            ->assertSee('Bei haijawekwa')
            ->set('procedureSearch', 'dress')
            ->assertSee('Dressing - Minor')
            ->assertDontSee('Circumcision')
            ->call('selectProcedure', $dressing->id)
            ->assertSet('procedureForm.service_id', $dressing->id)
            ->assertSet('procedureSearch', '')
            ->assertSee('Badilisha')
            ->call('addProcedure')
            ->assertHasNoErrors();

        $this->assertSame($dressing->id, $visit->refresh()->activeClinicalEncounter->procedureOrders()->sole()->service_id);
        $component->call('selectProcedure', $dressing->id)->call('clearProcedure')->assertSet('procedureForm.service_id', null);
    }

    public function test_billing_only_consultation_defaults_to_discharged_home(): void
    {
        $this->billingOnly();
        $visit = $this->opdVisit();

        Livewire::test(Consultation::class, ['visit' => $visit])
            ->assertSet('form.outcome', 'discharged_home');

        // The doctor only writes medicine; no outcome is chosen and completion still sends the patient to pay.
        $encounter = $visit->refresh()->activeClinicalEncounter;
        $clinical = app(ClinicalEncounterService::class);
        $clinical->addPrescription($encounter, ['items' => [[
            'medicine_id' => $this->medicineId(), 'dose' => '1 tablet', 'frequency' => 'OD',
            'duration_value' => 3, 'duration_unit' => 'days', 'route' => 'Oral', 'quantity' => 3,
        ]]], $this->admin);
        $clinical->completeEncounter($encounter->refresh(), $this->admin);

        $this->assertSame('discharged_home', $encounter->refresh()->outcome->value);
        $this->assertSame(VisitStatus::AwaitingPayment, $visit->refresh()->visit_status);
        $this->assertSame('BIL', $visit->currentDepartment->code);
    }

    public function test_receipt_lists_paid_services_and_tells_the_patient_where_to_go(): void
    {
        $this->billingOnly();
        [$visit, $encounter] = $this->consultationWithOrders();
        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);
        $invoice = $visit->invoice()->sole();
        $labCharge = $visit->laboratoryOrders()->sole()->items()->sole()->invoiceItem;
        $this->pay($invoice, 1000, [$labCharge->id => '1000.00']);
        $receipt = $invoice->receipts()->sole();

        $this->get(route('billing.receipts.print', ['receipt' => $receipt, 'paper' => '58']))
            ->assertOk()
            ->assertSee('size: 58mm auto', false)
            ->assertSeeText('RISITI YA MALIPO')
            ->assertSeeText('1812-001')
            ->assertSeeText('Malaria RDT')
            ->assertDontSeeText('Amoxicillin')
            ->assertSeeText('Peleka risiti hii Maabara upimwe.')
            ->assertDontSeeText('Famasi')
            ->assertSeeText('Remaining balance');

        Livewire::test(Show::class, ['invoice' => $invoice])
            ->assertDontSee('Print risiti')
            ->assertSee($receipt->receipt_number)
            ->set('receiptToPrintId', $receipt->id)
            ->assertSee('Print risiti')
            ->assertSee(str_replace('/', '\\/', route('billing.receipts.print', $receipt)), false)
            ->call('closeReceiptModal')
            ->assertSet('receiptToPrintId', null)
            ->set('receiptToPrintId', $receipt->id)
            ->assertSee('finishReceiptPrint')
            ->call('finishReceiptPrint')
            ->assertSet('receiptToPrintId', null)
            ->assertRedirect(route('billing.index'));
        $this->get(route('billing.receipts.print', $receipt))->assertSee("window.addEventListener('afterprint', () => setTimeout(() => window.close(), 500));", false);
    }

    public function test_receipt_groups_paid_services_and_prints_a_slip_for_each_department(): void
    {
        $this->billingOnly();
        [$visit, $encounter] = $this->consultationWithOrders();
        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);
        $invoice = $visit->invoice()->sole();
        $this->pay($invoice, (int) $invoice->refresh()->balance_amount);
        $receipt = $invoice->receipts()->sole();

        $this->get(route('billing.receipts.print', $receipt))
            ->assertOk()
            ->assertSeeTextInOrder(['RISITI YA MALIPO', 'Maabara', 'Malaria RDT', 'Jumla Maabara', 'Famasi (Dawa)', 'Amoxicillin', 'Jumla Famasi (Dawa)', 'Remaining balance'])
            ->assertSeeTextInOrder(['RISITI YA MAABARA', 'Malaria RDT', 'IMELIPWA', 'Kipande hiki kibaki Maabara.'])
            ->assertSeeTextInOrder(['RISITI YA FAMASI', 'Amoxicillin', 'IMELIPWA', 'Kipande hiki kibaki Famasi.'])
            ->assertDontSeeText('RISITI YA PROCEDURE')
            ->assertSee('page-break-before: always', false);

        // Cashier can switch the tear-off slips off and print only the patient copy.
        $this->get(route('billing.receipts.print', ['receipt' => $receipt, 'split' => '0']))
            ->assertOk()
            ->assertSeeText('Jumla Famasi (Dawa)')
            ->assertDontSeeText('RISITI YA MAABARA')
            ->assertDontSeeText('RISITI YA FAMASI');
    }

    public function test_billing_dashboard_filters_by_period_service_type_and_opens_card_lists(): void
    {
        $this->billingOnly();
        [$visit, $encounter] = $this->consultationWithOrders();
        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);
        $invoice = $visit->invoice()->sole();
        $labCharge = $visit->laboratoryOrders()->sole()->items()->sole()->invoiceItem;
        $this->pay($invoice, 1000, [$labCharge->id => '1000.00']);

        $dashboard = Livewire::test(Dashboard::class)
            ->assertOk()
            ->assertSee('Fedha iliyokusanywa')
            ->assertSee('TSh 1,000')
            ->assertSee('Vipimo vya maabara')
            ->assertSee('Malaria RDT');

        // Medicine filter: nothing collected, the declined medicine is owed.
        $dashboard->call('setCategory', 'medicine')
            ->assertSet('category', 'medicine')
            ->assertDontSee('Malaria RDT')
            ->call('setFocus', 'outstanding')
            ->assertSee('Huduma ambazo hazijalipwa')
            ->assertSee('Amoxicillin')
            ->assertSee('TSh 825');

        // Toggling the same category clears it; an old period hides today's work.
        $dashboard->call('setCategory', 'medicine')->assertSet('category', '')
            ->set('period', 'custom')->set('from', '2020-01-01')->set('to', '2020-01-31')
            ->call('setFocus', 'collected')
            ->assertSee('Hakuna malipo kwa kipindi hiki.')
            ->call('setFocus', 'sessions')
            ->assertSee('Cashier sessions zilizo wazi')
            ->call('resetFilters')->assertSet('period', 'today');

        Livewire::withQueryParams(['period' => 'nonsense', 'category' => 'x', 'method' => 'abc', 'focus' => 'evil'])
            ->test(Dashboard::class)
            ->assertSet('period', 'today')->assertSet('category', '')->assertSet('methodId', '')->assertSet('focus', 'collected');
    }

    public function test_dashboard_opens_a_filtered_collection_report_that_can_be_downloaded(): void
    {
        $this->billingOnly();
        [$visit, $encounter] = $this->consultationWithOrders();
        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);
        $invoice = $visit->invoice()->sole();
        $this->pay($invoice, (int) $invoice->refresh()->balance_amount);

        Livewire::test(Dashboard::class)
            ->assertSee('Fungua ripoti')
            ->assertSee(route('billing.dashboard.report', ['category' => 'laboratory_test']), false);

        // Today's laboratory report: only lab lines, with totals.
        Livewire::withQueryParams(['category' => 'laboratory_test'])
            ->test(CollectionReport::class)
            ->assertOk()
            ->assertSee('Ripoti ya Vipimo vya maabara · Leo')
            ->assertSee('Malaria RDT')
            ->assertDontSee('Amoxicillin')
            ->assertSee('TSh 1,000')
            ->assertSee('1812-001')
            ->set('category', 'medicine')
            ->assertSee('Ripoti ya Dawa')
            ->assertSee('Amoxicillin')
            ->assertDontSee('Malaria RDT')
            ->set('period', 'custom')->set('from', '2020-01-01')->set('to', '2020-01-31')
            ->assertSee('Hakuna malipo kwa vigezo hivi.');

        // Search, cashier, summary-only view and picking a date (switches to a custom range).
        Livewire::withQueryParams([])->test(CollectionReport::class)
            ->assertSet('from', today()->toDateString())
            ->set('search', 'amoxi')
            ->assertSee('Amoxicillin')->assertDontSee('Malaria RDT')
            ->set('search', '')
            ->set('cashier', (string) $this->admin->id)
            ->assertSee('Malaria RDT')
            ->set('cashier', '999999')
            ->assertSee('Hakuna malipo kwa vigezo hivi.')
            ->set('cashier', '')
            ->set('view', 'summary')
            ->assertSee('Muhtasari kwa huduma')
            ->assertDontSee('Malipo yote (')
            ->set('from', '2020-01-01')
            ->assertSet('period', 'custom')
            ->call('setPeriod', 'today')
            ->assertSet('period', 'today')
            ->assertSee('Pakua PDF')->assertSee('Pakua Excel')->assertSee('inline=1', false);

        Livewire::withQueryParams(['category' => 'nonsense', 'period' => 'evil', 'method' => 'x'])
            ->test(CollectionReport::class)
            ->assertSet('category', '')->assertSet('period', 'today')->assertSet('methodId', '');

        $csv = $this->get(route('billing.dashboard.report.export', ['format' => 'csv', 'category' => 'laboratory_test']));
        $csv->assertOk()->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('ripoti-vipimo-vya-maabara-', $csv->headers->get('Content-Disposition'));
        $content = $csv->getContent();
        $this->assertStringContainsString('"Malaria RDT"', $content);
        $this->assertStringNotContainsString('Amoxicillin', $content);
        $this->assertStringContainsString('"Jumla","","","","","","","","","1000.00"', $content);

        $pdf = $this->get(route('billing.dashboard.report.export', ['format' => 'pdf']));
        $pdf->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $this->get(route('billing.dashboard.report.export', ['format' => 'pdf', 'inline' => 1]))
            ->assertOk()->assertHeader('Content-Disposition', 'inline; filename="ripoti-makusanyo-'.today()->format('Ymd').'.pdf"');

        $this->get('/billing/dashboard/report/export/xlsx')->assertNotFound();
    }

    public function test_reception_queue_filters_by_status_and_department_and_moves_patients(): void
    {
        $visit = $this->opdVisit();
        $queue = $visit->currentQueue;
        $otherFacility = Facility::query()->create(['name' => 'Other', 'code' => 'OTH', 'facility_type' => 'dispensary', 'ownership_type' => 'private', 'phone_primary' => '+255700000001', 'region' => 'Dar', 'district' => 'Ilala', 'ward' => 'Kariakoo', 'physical_address' => 'x', 'created_by' => $this->admin->id, 'updated_by' => $this->admin->id]);
        $foreign = PatientQueue::query()->create([...$queue->only(['visit_id', 'patient_id', 'department_id', 'queue_date', 'priority', 'position', 'checked_in_at', 'created_by']), 'facility_id' => $otherFacility->id, 'queue_number' => 'X-1', 'queue_status' => QueueStatus::Waiting]);

        $screen = Livewire::test(Queue::class)
            ->assertOk()
            ->assertSee('Wanasubiri')
            ->assertSee($queue->queue_number)
            ->assertSee('1812-001')
            ->call('callPatient', $queue->id);
        $this->assertSame(QueueStatus::Called, $queue->refresh()->queue_status);

        $screen->call('setStatus', 'waiting')->assertDontSee($queue->queue_number)
            ->call('setStatus', 'waiting')->assertSet('status', '')->assertSee('Ita tena')
            ->call('skip', $queue->id);
        $this->assertSame(QueueStatus::Skipped, $queue->refresh()->queue_status);

        $screen->call('complete', $queue->id)->assertSee($queue->queue_number)->assertDontSee('Maliza')
            ->call('setStatus', 'waiting')->assertDontSee($queue->queue_number)
            ->call('setStatus', 'completed')->assertSee($queue->queue_number);
        $this->assertSame(QueueStatus::Completed, $queue->refresh()->queue_status);

        // Completed entries cannot be called again, and other facilities are untouchable.
        $screen->call('callPatient', $queue->id)->call('complete', $foreign->id);
        $this->assertSame(QueueStatus::Completed, $queue->refresh()->queue_status);
        $this->assertSame(QueueStatus::Waiting, $foreign->refresh()->queue_status);

        $lab = Department::query()->forCurrentFacility()->where('code', 'LAB')->sole();
        $screen->call('setStatus', '')->call('setDepartment', (string) $lab->id)
            ->assertSee('Hakuna mgonjwa kwenye foleni hii.');
    }

    public function test_opd_queue_cards_filter_by_stage_and_label_the_doctor_action(): void
    {
        $visit = $this->opdVisit();
        $visit->update(['visit_status' => VisitStatus::AwaitingDepartment]);

        $screen = Livewire::test(\App\Livewire\Opd\Queue::class)
            ->assertOk()
            ->assertSee('Wanasubiri daktari')
            ->assertSee('1812-001')
            ->assertSee('aria-label="Anza consultation"', false)
            ->assertSee(route('opd.consultation', $visit), false)
            ->call('setStage', 'consulting')
            ->assertDontSee('1812-001')
            ->assertSee('Hakuna mgonjwa OPD queue.')
            ->call('setStage', 'consulting')
            ->assertSet('stage', '')
            ->set('search', $visit->visit_number)
            ->assertSee('1812-001')
            ->set('search', 'hakuna-mtu')
            ->assertDontSee('1812-001');

        app(ClinicalEncounterService::class)->startEncounter($visit, $this->admin);
        $screen->set('search', '')->call('setStage', 'consulting')->assertSee('1812-001')->assertSee('aria-label="Endelea na consultation"', false);
    }

    public function test_opd_queue_shows_todays_waiting_patients_ahead_of_visits_left_open_from_earlier_days(): void
    {
        foreach (range(1, 26) as $ignored) {
            $this->opdVisit()->update(['visit_status' => VisitStatus::InConsultation, 'registered_at' => now()->subDays(3)]);
        }
        $today = $this->opdVisit();
        $today->update(['visit_status' => VisitStatus::Waiting]);
        $today->patient->update(['first_name' => '2012-077']);
        $called = $this->opdVisit();
        $called->update(['visit_status' => VisitStatus::Called]);
        $called->patient->update(['first_name' => '2012-078']);

        Livewire::withQueryParams([])->test(\App\Livewire\Opd\Queue::class)
            ->assertSeeTextInOrder(['2012-077', '1812-001'])
            ->assertSeeTextInOrder(['2012-078', '1812-001'])
            ->call('setStage', 'waiting')
            ->assertSee('2012-077')
            ->assertSee('2012-078')
            ->assertDontSee('1812-001');
    }

    public function test_doctor_sends_patient_to_pay_for_tests_first_and_gets_them_back_to_prescribe(): void
    {
        $this->billingOnly();
        $clinical = app(ClinicalEncounterService::class);
        $visit = $this->opdVisit();
        $encounter = $clinical->startEncounter($visit, $this->admin);
        $clinical->addLabOrder($encounter->refresh(), ['service_ids' => [$this->labService()->id]], $this->admin);

        $clinical->partialCompleteEncounter($encounter->refresh(), $this->admin);

        $visit->refresh();
        $this->assertSame(VisitStatus::AwaitingPayment, $visit->visit_status);
        $this->assertSame('BIL', $visit->currentDepartment->code);
        $this->assertNotNull($encounter->refresh()->partial_completed_at);
        $this->assertNoQueueAt($visit, ['LAB', 'PHA']);

        $this->pay($visit->invoice()->sole(), 1000);

        $visit->refresh();
        $this->assertSame('OPD', $visit->currentDepartment->code);
        $this->assertSame('OPD', $visit->currentQueue->department->code);
        $this->assertContains($visit->currentQueue->queue_status, [QueueStatus::Waiting, QueueStatus::Called, QueueStatus::Serving]);
        $this->assertSame($encounter->id, $visit->activeClinicalEncounter->id);
        $this->assertSame('completed', $visit->laboratoryOrders()->sole()->status->value);

        $clinical->addPrescription($encounter->refresh(), ['items' => [[
            'medicine_id' => $this->medicineId(), 'dose' => '1 tablet', 'frequency' => 'OD',
            'duration_value' => 3, 'duration_unit' => 'days', 'route' => 'Oral', 'quantity' => 3,
        ]]], $this->admin);
        $this->prepareForCompletion($encounter->refresh());
        $clinical->completeEncounter($encounter->refresh(), $this->admin);

        $visit->refresh();
        $this->assertSame(VisitStatus::AwaitingPayment, $visit->visit_status);
        $this->assertSame('825.00', $visit->invoice()->sole()->balance_amount);

        $this->pay($visit->invoice()->sole(), 825);

        $this->assertSame(VisitStatus::Completed, $visit->refresh()->visit_status);
        $this->assertSame('dispensed', $encounter->prescriptions()->sole()->status->value);
        $this->assertNoQueueAt($visit, ['LAB', 'PHA']);
    }

    public function test_send_to_lab_first_needs_a_laboratory_order_in_billing_only_mode(): void
    {
        $this->billingOnly();
        $encounter = app(ClinicalEncounterService::class)->startEncounter($this->opdVisit(), $this->admin);

        try {
            app(ClinicalEncounterService::class)->partialCompleteEncounter($encounter->refresh(), $this->admin);
            $this->fail('Expected a validation error.');
        } catch (ValidationException $exception) {
            $this->assertStringContainsString('Agiza kipimo cha maabara kwanza', collect($exception->errors())->flatten()->implode(' '));
        }
        $this->assertNull($encounter->refresh()->partial_completed_at);
    }

    public function test_consultation_screen_offers_send_to_lab_first_in_billing_only_mode(): void
    {
        $this->billingOnly();
        $clinical = app(ClinicalEncounterService::class);
        $visit = $this->opdVisit();
        $encounter = $clinical->startEncounter($visit, $this->admin);
        $clinical->addLabOrder($encounter->refresh(), ['service_ids' => [$this->labService()->id]], $this->admin);

        Livewire::test(Consultation::class, ['visit' => $visit->refresh()])
            ->assertSee('Tuma maabara kwanza')
            ->call('partialConsultation')
            ->assertRedirect(route('opd.index'));

        $this->assertSame('BIL', $visit->refresh()->currentDepartment->code);
    }

    public function test_reception_returns_a_closed_billing_only_visit_to_the_doctor_without_registering_again(): void
    {
        $this->billingOnly();
        $clinical = app(ClinicalEncounterService::class);
        $visit = $this->opdVisit();
        $first = $clinical->startEncounter($visit, $this->admin);
        $clinical->addLabOrder($first->refresh(), ['service_ids' => [$this->labService()->id]], $this->admin);
        $this->prepareForCompletion($first);
        $clinical->completeEncounter($first->refresh(), $this->admin);
        $this->pay($visit->invoice()->sole(), 1000);
        $this->assertSame(VisitStatus::Completed, $visit->refresh()->visit_status);

        Livewire::withQueryParams([])->test(Queue::class)
            ->assertSee('Rudisha kwa daktari')
            ->call('returnToDoctor', $visit->queues()->latest('id')->value('id'));

        $visit->refresh();
        $this->assertSame(VisitStatus::Waiting, $visit->visit_status);
        $this->assertNull($visit->completed_at);
        $this->assertSame('OPD', $visit->currentQueue->department->code);
        $this->assertSame(QueueStatus::Waiting, $visit->currentQueue->queue_status);
        $this->assertSame(1, Patient::query()->count());
        $this->assertDatabaseHas('activity_logs', ['event' => 'billing_only_visit_returned_to_doctor', 'subject_id' => $visit->id]);

        $second = $clinical->startEncounter($visit, $this->admin);
        $this->assertNotSame($first->id, $second->id);
        $clinical->addPrescription($second->refresh(), ['items' => [[
            'medicine_id' => $this->medicineId(), 'dose' => '1 tablet', 'frequency' => 'OD',
            'duration_value' => 3, 'duration_unit' => 'days', 'route' => 'Oral', 'quantity' => 3,
        ]]], $this->admin);
        $this->prepareForCompletion($second);
        $clinical->completeEncounter($second->refresh(), $this->admin);

        $visit->refresh();
        $this->assertSame(VisitStatus::AwaitingPayment, $visit->visit_status);
        $this->pay($visit->invoice()->sole(), 825);
        $this->assertSame(VisitStatus::Completed, $visit->refresh()->visit_status);
    }

    public function test_only_todays_closed_billing_only_visits_can_return_to_the_doctor(): void
    {
        $this->billingOnly();
        $visit = $this->opdVisit();
        $encounter = app(ClinicalEncounterService::class)->startEncounter($visit, $this->admin);
        $this->prepareForCompletion($encounter);
        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);
        $visit->refresh()->update(['completed_at' => now()->subDay()]);

        $this->assertFalse(app(BillingOnlySettlementService::class)->canReturnToDoctor($visit->refresh()));
        Livewire::withQueryParams([])->test(Queue::class)
            ->assertDontSee('Rudisha kwa daktari')
            ->call('returnToDoctor', $visit->queues()->latest('id')->value('id'));
        $this->assertSame(VisitStatus::Completed, $visit->refresh()->visit_status);
    }

    public function test_billing_only_medicine_order_needs_only_the_medicine_and_quantity(): void
    {
        $this->billingOnly();
        $visit = $this->opdVisit();
        $encounter = app(ClinicalEncounterService::class)->startEncounter($visit, $this->admin);
        $medicineId = $this->medicineId();

        Livewire::test(Consultation::class, ['visit' => $visit->refresh()])
            ->set('activeTab', 'orders')
            ->assertDontSee('Select frequency')
            ->assertDontSee('prescriptionItemForm.instructions', false)
            ->call('selectMedicine', $medicineId)
            ->set('prescriptionItemForm.quantity', '10')
            ->call('addPrescription')
            ->assertHasNoErrors();

        $item = $encounter->prescriptions()->sole()->items()->sole();
        $this->assertSame($medicineId, $item->medicine_id);
        $this->assertSame(10.0, (float) $item->quantity);
        $this->assertSame('Kama ilivyoelekezwa', $item->dose);

        $this->prepareForCompletion($encounter->refresh());
        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);
        $this->assertSame('2750.00', $visit->refresh()->invoice()->sole()->balance_amount);
    }

    public function test_billing_links_sit_under_patient_registration_in_billing_only_mode(): void
    {
        $this->get(route('reception.queue'))->assertOk()
            ->assertSeeInOrder(['Sajili Mgonjwa', 'Reception Dashboard', 'Fedha', 'Billing Dashboard', 'Billing Queue']);

        $this->billingOnly();

        $this->get(route('reception.queue'))->assertOk()
            ->assertSeeInOrder(['Sajili Mgonjwa', 'Billing Queue', 'Billing Dashboard', 'Reception Dashboard', 'Fedha', 'Invoices']);
    }

    public function test_receive_payment_starts_on_the_cash_method(): void
    {
        $this->billingOnly();
        [$visit, $encounter] = $this->consultationWithOrders();
        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);
        PaymentMethod::query()->create(['facility_id' => currentFacility()->id, 'code' => 'MPESA-BO', 'name' => 'M-Pesa', 'type' => 'mobile_money', 'is_cash' => false, 'is_active' => true, 'sort_order' => 0]);
        $cash = PaymentMethod::query()->create(['facility_id' => currentFacility()->id, 'code' => 'CASH-DEF', 'name' => 'Cash', 'type' => 'cash', 'is_cash' => true, 'is_active' => true, 'sort_order' => 1]);

        Livewire::test(Show::class, ['invoice' => $visit->invoice()->sole()])
            ->assertSet('payment_method_id', null)
            ->call('openPaymentModal')
            ->assertSet('payment_method_id', $cash->id);
    }

    public function test_doctor_opens_a_new_consultation_for_a_visit_returned_by_reception(): void
    {
        $this->billingOnly();
        $clinical = app(ClinicalEncounterService::class);
        $visit = $this->opdVisit();
        $first = $clinical->startEncounter($visit, $this->admin);
        $clinical->addLabOrder($first->refresh(), ['service_ids' => [$this->labService()->id]], $this->admin);
        $this->prepareForCompletion($first);
        $clinical->completeEncounter($first->refresh(), $this->admin);
        $this->pay($visit->invoice()->sole(), 1000);
        app(BillingOnlySettlementService::class)->returnToDoctor($visit->refresh(), $this->admin);

        $screen = Livewire::test(Consultation::class, ['visit' => $visit->refresh()])
            ->assertSet('workflowBlocked', null)
            ->assertSet('workflowHistory', null);

        $encounter = $screen->get('encounter');
        $this->assertNotSame($first->id, $encounter->id);
        $this->assertSame('in_progress', $encounter->status->value);
    }

    public function test_consultation_opens_for_a_waiting_or_called_patient_in_the_opd_queue(): void
    {
        $this->billingOnly();
        foreach ([VisitStatus::Waiting, VisitStatus::Called] as $status) {
            $visit = $this->opdVisit();
            $visit->update(['visit_status' => $status]);

            Livewire::test(Consultation::class, ['visit' => $visit->refresh()])
                ->assertStatus(200)
                ->assertSet('workflowBlocked', null);
            $this->assertSame(VisitStatus::InConsultation, $visit->refresh()->visit_status);
        }
    }

    public function test_consultation_opens_after_reception_skipped_or_finished_the_opd_queue_ticket(): void
    {
        $this->billingOnly();
        foreach (['skip', 'complete'] as $action) {
            $visit = $this->opdVisit();
            $visit->update(['visit_status' => VisitStatus::AwaitingDepartment]);
            Livewire::withQueryParams([])->test(Queue::class)->call($action, $visit->current_queue_id);
            $this->assertNotSame(QueueStatus::Waiting, $visit->currentQueue()->first()->queue_status);

            Livewire::test(Consultation::class, ['visit' => $visit->refresh()])
                ->assertStatus(200)
                ->assertSet('workflowBlocked', null);
            $this->assertSame(VisitStatus::InConsultation, $visit->refresh()->visit_status);
        }
    }

    public function test_reception_cancels_an_unpaid_visit_from_the_reception_queue_with_a_reason(): void
    {
        $visit = $this->opdVisit();
        $visit->update(['visit_status' => VisitStatus::AwaitingDepartment]);
        $invoice = Invoice::query()->create([
            'facility_id' => $visit->facility_id, 'patient_id' => $visit->patient_id, 'visit_id' => $visit->id,
            'invoice_number' => 'INV-CANCEL-1', 'payer_type' => 'cash', 'status' => 'open', 'invoice_status' => 'pending',
            'patient_amount' => 5000, 'total_amount' => 5000, 'balance_amount' => 5000, 'currency' => 'TZS', 'issued_at' => now(), 'created_by' => $this->admin->id,
        ]);
        $queueId = $visit->current_queue_id;

        Livewire::withQueryParams([])->test(Queue::class)
            ->assertSee('Ghairi ziara')
            ->call('confirmCancelVisit', $queueId)
            ->assertSee('Sababu')
            ->set('cancelReason', '')
            ->call('cancelVisit')
            ->assertHasErrors('cancelReason')
            ->set('cancelReason', 'Amesajiliwa mara mbili')
            ->call('cancelVisit')
            ->assertHasNoErrors()
            ->assertSet('cancelQueueId', null);

        $visit->refresh();
        $this->assertSame(VisitStatus::Cancelled, $visit->visit_status);
        $this->assertSame('Amesajiliwa mara mbili', $visit->cancellation_reason);
        $this->assertSame(QueueStatus::Cancelled, PatientQueue::query()->findOrFail($queueId)->queue_status);
        $this->assertSame('cancelled', $invoice->refresh()->status);
        $this->assertSame(0.0, (float) $invoice->balance_amount);
        $this->assertSame(1, Patient::query()->count());

        $receptionist = User::factory()->create();
        $receptionist->assignRole('receptionist');
        $this->assertTrue(app(VisitCancellationService::class)->canCancel($receptionist));
        $doctor = User::factory()->create();
        $doctor->assignRole('doctor');
        $this->assertFalse(app(VisitCancellationService::class)->canCancel($doctor));
    }

    public function test_visit_with_a_payment_cannot_be_cancelled(): void
    {
        $visit = $this->opdVisit();
        Invoice::query()->create([
            'facility_id' => $visit->facility_id, 'patient_id' => $visit->patient_id, 'visit_id' => $visit->id,
            'invoice_number' => 'INV-CANCEL-2', 'payer_type' => 'cash', 'status' => 'paid', 'invoice_status' => 'paid',
            'patient_amount' => 5000, 'total_amount' => 5000, 'paid_amount' => 5000, 'balance_amount' => 0, 'currency' => 'TZS', 'issued_at' => now(), 'created_by' => $this->admin->id,
        ]);

        Livewire::withQueryParams([])->test(Queue::class)
            ->call('confirmCancelVisit', $visit->current_queue_id)
            ->set('cancelReason', 'Ameondoka')
            ->call('cancelVisit')
            ->assertHasErrors('cancelReason')
            ->assertSee('Ziara hii ina malipo yaliyopokelewa, haiwezi kughairiwa.');
        $this->assertNotSame(VisitStatus::Cancelled, $visit->refresh()->visit_status);
    }

    public function test_refund_button_is_switched_on_and_off_in_workflow_settings(): void
    {
        $this->billingOnly();
        [$visit, $encounter] = $this->consultationWithOrders();
        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);
        $invoice = $visit->invoice()->sole();
        $this->pay($invoice, 1825);
        $medicine = $invoice->items()->where('item_type', 'medicine')->sole();

        Livewire::test(Index::class)
            ->assertSee('Ruhusu kurudisha pesa')
            ->assertSet('settings.allow_payment_refunds', false);
        Livewire::test(Show::class, ['invoice' => $invoice->refresh()])->assertDontSeeHtml('wire:click="openRefund(');
        $this->assertFalse(app(PaymentRefundService::class)->canRefund($this->admin));

        $this->enableRefunds();
        Livewire::test(Show::class, ['invoice' => $invoice->refresh()])->assertSeeHtml('wire:click="openRefund('.$medicine->id.')"');

        Livewire::test(Index::class)->set('settings.allow_payment_refunds', false)->call('save');
        Livewire::test(Show::class, ['invoice' => $invoice->refresh()])->assertDontSeeHtml('wire:click="openRefund(');
    }

    public function test_reception_refunds_unused_medicine_and_collections_drop_by_the_refund(): void
    {
        $this->billingOnly();
        $this->enableRefunds();
        [$visit, $encounter] = $this->consultationWithOrders();
        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);
        $session = app(CashierSessionService::class)->openSession($this->admin, 'morning', 0);
        $invoice = $visit->invoice()->sole();
        $this->pay($invoice, 1825);
        $medicine = $invoice->items()->where('item_type', 'medicine')->sole();
        $lab = $invoice->items()->where('item_type', 'laboratory_test')->sole();

        $screen = Livewire::test(Show::class, ['invoice' => $invoice->refresh()])
            ->assertSeeHtml('wire:click="openRefund('.$medicine->id.')"')
            ->assertSeeHtml('wire:click="openRefund('.$lab->id.')"')
            ->call('openRefund', $medicine->id)
            ->assertSet('refundQuantity', '3')
            ->set('refundQuantity', '2')
            ->call('refund')
            ->assertHasErrors('refundReason')
            ->set('refundReason', 'Kipimo negative')
            ->call('refund')
            ->assertHasNoErrors()
            ->assertSet('refundItemId', null)
            ->assertSee('Pesa iliyorudishwa');

        $refund = PaymentRefund::query()->sole();
        $this->assertSame('550.00', $refund->amount);
        $this->assertSame('processed', $refund->status);
        $this->assertSame($session->id, $refund->cashier_session_id);
        $medicine->refresh();
        $this->assertSame(1.0, (float) $medicine->quantity);
        $this->assertSame(275.0, (float) $medicine->patient_amount);
        $invoice->refresh();
        $this->assertSame(550.0, (float) $invoice->refunded_amount);
        $this->assertSame(1275.0, (float) $invoice->paid_amount);
        $this->assertSame(0.0, (float) $invoice->balance_amount);
        $this->assertSame(1275.0, (float) PaymentAllocation::query()->whereNull('reversed_at')->sum('allocated_amount'));
        $this->assertSame(1275.0, app(CashierSessionService::class)->calculateExpectedCash($session->refresh()));
        $this->get(route('billing.refunds.print', $refund))->assertOk()
            ->assertSee('RISITI YA KURUDISHA PESA')->assertSee($refund->refund_number)->assertSee('Kipimo negative')->assertSee('550.00');

        // Only one unit is left, and it can still be returned.
        $screen->call('openRefund', $medicine->id)->set('refundQuantity', '2')->set('refundReason', 'Haikuhitajika')
            ->call('refund')->assertHasErrors('refundQuantity')
            ->set('refundQuantity', '1')->call('refund')->assertHasNoErrors();
        $this->assertSame('cancelled', $medicine->refresh()->status);
        $this->assertSame(1000.0, (float) $invoice->refresh()->paid_amount);

        // A lab test the patient no longer needs is refunded in full.
        $this->assertSame(1000.0, app(PaymentRefundService::class)->refundableAmount($lab));
        $screen->call('openRefund', $lab->id)->set('refundReason', 'Hakwenda maabara')->call('refund')->assertHasNoErrors();
        $this->assertSame('cancelled', $lab->refresh()->status);
        $this->assertSame(0.0, (float) $invoice->refresh()->paid_amount);
        $this->assertSame(1825.0, (float) $invoice->refunded_amount);
        $this->assertSame(0.0, app(CashierSessionService::class)->calculateExpectedCash($session->refresh()));
    }

    public function test_payments_from_earlier_days_cannot_be_refunded(): void
    {
        $this->billingOnly();
        $this->enableRefunds();
        [$visit, $encounter] = $this->consultationWithOrders();
        app(ClinicalEncounterService::class)->completeEncounter($encounter->refresh(), $this->admin);
        $invoice = $visit->invoice()->sole();
        $this->pay($invoice, 1825);
        $invoice->payments()->update(['payment_date' => now()->subDay()]);
        $medicine = $invoice->items()->where('item_type', 'medicine')->sole();

        $this->assertSame(0.0, app(PaymentRefundService::class)->refundableAmount($medicine));
        Livewire::test(Show::class, ['invoice' => $invoice->refresh()])->assertDontSeeHtml('wire:click="openRefund(');
        $this->expectException(ValidationException::class);
        app(PaymentRefundService::class)->refund($medicine, 1, 'Kipimo negative', $this->admin);
    }

    public function test_orders_tab_shows_lab_prices_and_the_medicine_total_for_the_quantity(): void
    {
        $visit = $this->opdVisit();
        app(ClinicalEncounterService::class)->startEncounter($visit, $this->admin);
        $lab = $this->labService();
        $medicineId = $this->medicineId();

        Livewire::test(Consultation::class, ['visit' => $visit->refresh()])
            ->set('activeTab', 'orders')
            ->assertSee('TZS 1,000')
            ->set('labForm.service_ids', [(string) $lab->id])
            ->assertSee('Jumla ya vipimo (1): TZS 1,000')
            ->call('selectMedicine', $medicineId)
            ->set('prescriptionItemForm.quantity', '10')
            ->assertSee('Bei: TZS 275 × 10 = TZS 2,750');
    }

    private function billingOnly(): void
    {
        app(WorkflowModeService::class)->update(currentFacility(), WorkflowMode::BillingOnly, false, $this->admin);
    }

    /** @return array{Visit, ClinicalEncounter} */
    private function consultationWithOrders(): array
    {
        $visit = $this->opdVisit();
        $clinical = app(ClinicalEncounterService::class);
        $encounter = $clinical->startEncounter($visit, $this->admin);

        $clinical->addLabOrder($encounter->refresh(), ['service_ids' => [$this->labService()->id]], $this->admin);
        $clinical->addPrescription($encounter->refresh(), ['items' => [[
            'medicine_id' => $this->medicineId(), 'dose' => '1 tablet', 'frequency' => 'OD',
            'duration_value' => 3, 'duration_unit' => 'days', 'route' => 'Oral', 'quantity' => 3,
        ]]], $this->admin);
        $this->prepareForCompletion($encounter);

        return [$visit->refresh(), $encounter];
    }

    private function prepareForCompletion(ClinicalEncounter $encounter): void
    {
        $clinical = app(ClinicalEncounterService::class);
        $clinical->saveDraft($encounter, ['clinical_summary' => 'Stable', 'treatment_plan' => 'As ordered', 'outcome' => 'discharged_home'], $this->admin);
        $clinical->addDiagnosis($encounter->refresh(), ['diagnosis_type' => 'final', 'diagnosis_name' => 'Acute illness', 'certainty' => 'confirmed', 'is_primary' => true], $this->admin);
    }

    private function opdVisit(): Visit
    {
        $opd = Department::query()->forCurrentFacility()->where('code', 'OPD')->firstOrFail();
        $patient = Patient::query()->create(['facility_id' => currentFacility()->id, 'patient_number' => 'PAT-2026-'.fake()->unique()->numerify('######'), 'first_name' => '1812-001', 'last_name' => '', 'gender' => 'unknown', 'patient_status' => 'active', 'created_by' => $this->admin->id, 'registered_at' => now()]);
        $visit = Visit::query()->create([
            'facility_id' => currentFacility()->id, 'patient_id' => $patient->id,
            'visit_number' => 'VIS-2026-'.fake()->unique()->numerify('######'), 'visit_type' => 'new_patient',
            'payer_type' => 'cash', 'destination_department_id' => $opd->id, 'current_department_id' => $opd->id,
            'visit_status' => VisitStatus::InProgress, 'priority' => 'normal', 'registered_at' => now(), 'created_by' => $this->admin->id,
        ]);
        $queue = PatientQueue::query()->create([
            'facility_id' => currentFacility()->id, 'visit_id' => $visit->id, 'patient_id' => $patient->id,
            'department_id' => $opd->id, 'queue_number' => 'OPD-'.fake()->unique()->numerify('###'), 'queue_date' => today(),
            'queue_status' => QueueStatus::Waiting, 'priority' => 'normal', 'position' => 1, 'checked_in_at' => now(), 'created_by' => $this->admin->id,
        ]);
        $visit->update(['current_queue_id' => $queue->id]);

        return $visit->refresh();
    }

    private function labService(): Service
    {
        $category = ServiceCategory::query()->firstOrCreate(
            ['facility_id' => currentFacility()->id, 'code' => 'LABC'],
            ['name' => 'Laboratory', 'category_type' => 'laboratory', 'is_active' => true, 'created_by' => $this->admin->id],
        );
        $service = Service::query()->create(['facility_id' => currentFacility()->id, 'service_category_id' => $category->id, 'name' => 'Malaria RDT', 'code' => 'MRDT', 'service_type' => 'laboratory_test', 'requires_payment' => true, 'is_active' => true, 'created_by' => $this->admin->id]);
        ServicePrice::query()->create(['facility_id' => currentFacility()->id, 'service_id' => $service->id, 'payer_type' => 'cash', 'amount' => 1000, 'currency' => 'TZS', 'is_active' => true, 'created_by' => $this->admin->id]);

        return $service;
    }

    private function medicineId(): int
    {
        $unit = MedicineUnit::query()->firstOrCreate(['facility_id' => currentFacility()->id, 'name' => 'Tablet'], ['symbol' => 'tab', 'is_active' => true, 'created_by' => $this->admin->id]);
        ServiceCategory::query()->firstOrCreate(['facility_id' => currentFacility()->id, 'code' => 'PHA'], ['name' => 'Pharmacy', 'category_type' => 'pharmacy', 'is_active' => true, 'created_by' => $this->admin->id]);

        return app(MedicineCatalogService::class)->createMedicine([
            'name' => 'Amoxicillin 500mg', 'code' => 'AMOX500', 'purchase_unit_id' => $unit->id, 'dispensing_unit_id' => $unit->id,
            'pack_size' => 1, 'purchase_to_dispensing_factor' => 1, 'reorder_level' => 0, 'is_active' => true, 'cash_price' => 275,
        ], $this->admin)->id;
    }

    private function enableRefunds(): void
    {
        Livewire::test(Index::class)->set('settings.allow_payment_refunds', true)->call('save');
        $this->assertTrue(app(PaymentRefundService::class)->enabled());
    }

    private function pay(Invoice $invoice, int $amount, ?array $allocations = null): void
    {
        $cash = PaymentMethod::query()->firstOrCreate(
            ['facility_id' => currentFacility()->id, 'code' => 'CASH-BO'],
            ['name' => 'Cash', 'type' => 'cash', 'is_cash' => true, 'is_active' => true],
        );
        app(PaymentConfirmationService::class)->confirmPayment($invoice->refresh(), $cash, $amount, $this->admin, $allocations === null ? [] : ['allocations' => $allocations]);
    }

    private function assertNoQueueAt(Visit $visit, array $codes): void
    {
        $this->assertFalse(
            PatientQueue::query()->where('visit_id', $visit->id)->whereHas('department', fn ($query) => $query->whereIn('code', $codes))->exists(),
            'Unexpected queue at '.implode('/', $codes),
        );
    }
}
