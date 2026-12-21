<?php

namespace Tests\Feature\Workflow;

use App\Enums\FacilityType;
use App\Enums\OwnershipType;
use App\Enums\WorkflowMode;
use App\Livewire\Settings\Workflow\Index as WorkflowSettings;
use App\Models\ActivityLog;
use App\Models\Department;
use App\Models\Facility;
use App\Models\FacilitySetting;
use App\Models\Patient;
use App\Models\Permission;
use App\Models\User;
use App\Models\Visit;
use App\Models\WorkflowSetting;
use App\Services\WorkflowModeService;
use Database\Seeders\DepartmentSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\WorkflowSettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class WorkflowModeTest extends TestCase
{
    use RefreshDatabase;

    public function test_facility_defaults_to_full_mode_and_visits_snapshot_it(): void
    {
        $admin = $this->bootstrappedFacility();
        $modes = app(WorkflowModeService::class);

        $this->assertSame(WorkflowMode::Full, $modes->forFacility(currentFacility()));
        $this->assertFalse($modes->receptionReceivesPayment(currentFacility()));
        $visit = $this->visit($admin);
        $this->assertSame(WorkflowMode::Full, $visit->workflow_mode);
        $this->assertFalse($modes->isBillingOnly($visit));
    }

    public function test_admin_switches_to_billing_only_with_reception_payments_and_change_is_audited(): void
    {
        $admin = $this->bootstrappedFacility();

        Livewire::actingAs($admin)->test(WorkflowSettings::class)
            ->assertSet('workflowMode', 'full')
            ->assertDontSee('Reception apokee malipo')
            ->set('workflowMode', 'billing_only')
            ->assertSee('Reception apokee malipo')
            ->set('receptionReceivesPayment', true)
            ->call('saveWorkflowMode')
            ->assertHasNoErrors();

        $modes = app(WorkflowModeService::class);
        $this->assertSame(WorkflowMode::BillingOnly, $modes->forFacility(currentFacility()));
        $this->assertTrue($modes->receptionReceivesPayment(currentFacility()));
        $this->assertTrue($modes->isBillingOnly($this->visit($admin)));

        $log = ActivityLog::query()->where('event', 'facility_workflow_mode_updated')->sole();
        $this->assertSame('full', $log->old_values['workflow_mode']);
        $this->assertSame('billing_only', $log->new_values['workflow_mode']);
        $this->assertTrue($log->new_values['reception_receives_payment']);

        Livewire::actingAs($admin)->test(WorkflowSettings::class)
            ->assertSet('workflowMode', 'billing_only')
            ->assertSet('receptionReceivesPayment', true);
    }

    public function test_mode_change_does_not_reroute_open_visits(): void
    {
        $admin = $this->bootstrappedFacility();
        $openVisit = $this->visit($admin);

        app(WorkflowModeService::class)->update(currentFacility(), WorkflowMode::BillingOnly, false, $admin);

        $this->assertSame(WorkflowMode::Full, $openVisit->refresh()->workflow_mode);
        $this->assertSame(WorkflowMode::BillingOnly, $this->visit($admin)->workflow_mode);
    }

    public function test_reception_payments_are_off_in_full_mode_even_if_requested(): void
    {
        $admin = $this->bootstrappedFacility();

        Livewire::actingAs($admin)->test(WorkflowSettings::class)
            ->set('receptionReceivesPayment', true)
            ->call('saveWorkflowMode')
            ->assertHasNoErrors()
            ->assertSet('receptionReceivesPayment', false);

        $this->assertSame('0', FacilitySetting::query()->where('key', WorkflowModeService::RECEPTION_PAYMENTS_KEY)->value('value'));

        // A stale "on" value from an earlier billing-only period must not leak into full mode.
        FacilitySetting::query()->where('key', WorkflowModeService::RECEPTION_PAYMENTS_KEY)->update(['value' => '1']);
        $this->assertFalse(app(WorkflowModeService::class)->receptionReceivesPayment(currentFacility()));
    }

    public function test_invalid_mode_is_rejected_and_unauthorized_users_cannot_change_it(): void
    {
        $admin = $this->bootstrappedFacility();

        Livewire::actingAs($admin)->test(WorkflowSettings::class)
            ->set('workflowMode', 'anything')
            ->call('saveWorkflowMode')
            ->assertHasErrors(['workflowMode']);
        $this->assertSame(WorkflowMode::Full, app(WorkflowModeService::class)->forFacility(currentFacility()));

        $clerk = User::factory()->create();
        Livewire::actingAs($clerk)->test(WorkflowSettings::class)->assertForbidden();
    }

    public function test_settings_page_shows_only_working_rules_and_leaves_legacy_rows_untouched(): void
    {
        $admin = $this->bootstrappedFacility();
        $legacy = WorkflowSetting::query()->forCurrentFacility()->where('key', 'use_triage_before_opd')->value('value');

        Livewire::actingAs($admin)->test(WorkflowSettings::class)
            ->assertSee('Emergency aruke malipo ya kwanza')
            ->assertSee('Daktari apitie majibu ya maabara')
            ->assertDontSee('Use Triage Before Opd')
            ->assertDontSee('Enable Queue Sms Notifications')
            ->assertSet('settings', ['allow_emergency_override' => true, 'allow_payment_refunds' => false, 'require_doctor_review_after_laboratory' => true])
            ->set('settings.allow_emergency_override', false)
            ->set('settings.require_doctor_review_after_laboratory', false)
            ->call('save');

        $values = WorkflowSetting::query()->forCurrentFacility()->pluck('value', 'key');
        $this->assertFalse(filter_var(is_array($values['allow_emergency_override']) ? reset($values['allow_emergency_override']) : $values['allow_emergency_override'], FILTER_VALIDATE_BOOL));
        $this->assertFalse(filter_var(is_array($values['require_doctor_review_after_laboratory']) ? reset($values['require_doctor_review_after_laboratory']) : $values['require_doctor_review_after_laboratory'], FILTER_VALIDATE_BOOL));
        $this->assertEquals($legacy, $values['use_triage_before_opd'] ?? null);

        Livewire::actingAs($admin)->test(WorkflowSettings::class)
            ->assertSet('settings', ['allow_emergency_override' => false, 'allow_payment_refunds' => false, 'require_doctor_review_after_laboratory' => false]);
    }

    public function test_workflow_mode_cannot_be_mass_assigned_through_visit_data(): void
    {
        $admin = $this->bootstrappedFacility();

        $visit = Visit::query()->create([
            ...$this->visitAttributes($admin),
            'workflow_mode' => 'billing_only',
        ]);

        $this->assertSame(WorkflowMode::Full, $visit->refresh()->workflow_mode);
    }

    private function bootstrappedFacility(): User
    {
        $admin = User::factory()->superAdmin()->create(['email' => fake()->unique()->safeEmail()]);
        Facility::query()->create(['name' => 'Vikindu Dispensary', 'code' => 'VDP', 'facility_type' => FacilityType::Dispensary, 'ownership_type' => OwnershipType::Private, 'phone_primary' => '+255700000000', 'region' => 'Dar es Salaam', 'district' => 'Temeke', 'ward' => 'Vikindu', 'physical_address' => 'Vikindu', 'setup_completed_at' => now(), 'created_by' => $admin->id, 'updated_by' => $admin->id]);
        $this->seed([PermissionSeeder::class, DepartmentSeeder::class, WorkflowSettingsSeeder::class]);
        foreach (Permission::query()->pluck('name') as $permission) {
            $admin->givePermissionTo($permission);
        }

        return $admin;
    }

    private function visit(User $admin): Visit
    {
        return Visit::factory()->create($this->visitAttributes($admin))->refresh();
    }

    private function visitAttributes(User $admin): array
    {
        $facility = currentFacility();
        $department = Department::query()->where('facility_id', $facility->id)->where('code', 'OPD')->firstOrFail();
        $patient = Patient::factory()->create(['facility_id' => $facility->id, 'created_by' => $admin->id]);

        return ['facility_id' => $facility->id, 'patient_id' => $patient->id, 'visit_number' => 'VIS-'.fake()->unique()->numerify('######'), 'visit_type' => 'new_patient', 'payer_type' => 'cash', 'destination_department_id' => $department->id, 'current_department_id' => $department->id, 'visit_status' => 'registered', 'registered_at' => now(), 'created_by' => $admin->id];
    }
}
