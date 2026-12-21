<?php

namespace App\Livewire\Settings\Workflow;

use App\Enums\WorkflowMode;
use App\Models\Department;
use App\Models\DepartmentQueue;
use App\Models\WorkflowSetting;
use App\Services\ReceptionDirectProcedureService;
use App\Services\WorkflowModeService;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use Livewire\Component;
use Masmerise\Toaster\Toaster as Notifier;

class Index extends Component
{
    /**
     * Workflow rules the code actually reads, with their defaults. Other
     * workflow_settings rows are legacy and have no effect, so they are
     * neither shown nor rewritten here.
     */
    public const ACTIVE_SETTINGS = [
        'allow_emergency_override' => [
            'label' => 'Emergency aruke malipo ya kwanza',
            'description' => 'Mgonjwa wa emergency anaenda moja kwa moja kwenye huduma bila kulipa kwanza. Ukizima, hata emergency analipa kwanza.',
            'default' => true,
        ],
        'allow_payment_refunds' => [
            'label' => 'Ruhusu kurudisha pesa',
            'description' => 'Kitufe cha "Rudisha pesa" kinaonekana kwenye bili kwa dawa, procedure au kipimo cha maabara kilicholipiwa leo, kwa mwenye ruhusa ya kupokea malipo. Ukizima, kitufe kinafichwa.',
            'default' => false,
        ],
        'require_doctor_review_after_laboratory' => [
            'label' => 'Daktari apitie majibu ya maabara',
            'description' => 'Majibu ya maabara yakitoka, daktari lazima ayapitie kabla visit haijafungwa.',
            'default' => false,
        ],
    ];

    public array $settings = [];

    public array $queues = [];

    public string $workflowMode = 'full';

    public bool $receptionReceivesPayment = false;

    /** Procedures reception may charge directly in billing-only mode. */
    public array $directProcedureIds = [];

    public function mount(WorkflowModeService $modes): void
    {
        Gate::authorize('workflow.manage-settings');
        $this->workflowMode = $modes->forFacility(currentFacility())->value;
        $this->receptionReceivesPayment = $modes->receptionReceivesPayment(currentFacility());
        $this->directProcedureIds = array_map('strval', app(ReceptionDirectProcedureService::class)->enabledIds(currentFacility()));
        $stored = WorkflowSetting::query()->forCurrentFacility()
            ->whereIn('key', array_keys(self::ACTIVE_SETTINGS))
            ->pluck('value', 'key');
        $this->settings = collect(self::ACTIVE_SETTINGS)
            ->map(fn (array $meta, string $key) => $stored->has($key)
                ? filter_var(is_array($stored[$key]) ? reset($stored[$key]) : $stored[$key], FILTER_VALIDATE_BOOL)
                : $meta['default'])
            ->all();
        $this->queues = DepartmentQueue::query()->forCurrentFacility()->get()->mapWithKeys(fn ($queue) => [$queue->id => [
            'queue_prefix' => $queue->queue_prefix,
            'is_active' => $queue->is_active,
            'print_tickets' => $queue->print_tickets,
            'display_screen_enabled' => $queue->display_screen_enabled,
        ]])->all();
    }

    public function save(): void
    {
        Gate::authorize('workflow.manage-settings');
        foreach (array_intersect_key($this->settings, self::ACTIVE_SETTINGS) as $key => $value) {
            WorkflowSetting::query()->updateOrCreate(['facility_id' => currentFacility()?->id, 'key' => $key], ['value' => (bool) $value, 'type' => 'boolean', 'group' => 'workflow', 'updated_by' => auth()->id()]);
        }
        foreach ($this->queues as $id => $data) {
            DepartmentQueue::query()->forCurrentFacility()->whereKey($id)->update([
                'queue_prefix' => str($data['queue_prefix'])->upper()->substr(0, 4),
                'is_active' => (bool) ($data['is_active'] ?? false),
                'print_tickets' => (bool) ($data['print_tickets'] ?? false),
                'display_screen_enabled' => (bool) ($data['display_screen_enabled'] ?? false),
                'updated_by' => auth()->id(),
            ]);
        }
        Notifier::success('Workflow settings updated.');
    }

    public function saveWorkflowMode(WorkflowModeService $modes): void
    {
        Gate::authorize('workflow.manage-settings');
        $facility = currentFacility();
        abort_unless($facility, 404);
        $validated = $this->validate([
            'workflowMode' => ['required', 'in:'.collect(WorkflowMode::cases())->pluck('value')->implode(',')],
            'receptionReceivesPayment' => ['boolean'],
        ]);
        $mode = WorkflowMode::from($validated['workflowMode']);
        // Reception payments are a billing-only feature; never persist it as on in full mode.
        $this->receptionReceivesPayment = $mode === WorkflowMode::BillingOnly && $validated['receptionReceivesPayment'];

        $modes->update($facility, $mode, $this->receptionReceivesPayment, auth()->user());
        Notifier::success('Workflow mode imehifadhiwa. Inatumika kwa visits mpya.');
    }

    public function saveDirectProcedures(ReceptionDirectProcedureService $procedures): void
    {
        Gate::authorize('workflow.manage-settings');
        $facility = currentFacility();
        abort_unless($facility, 404);
        $ids = $procedures->save($facility, $this->directProcedureIds, auth()->user());
        $this->directProcedureIds = array_map('strval', $ids);
        Notifier::success(count($ids).' procedure zitaonekana Reception wakati wa kusajili.');
    }

    public function render(): View
    {
        Department::query()->forCurrentFacility()->where('queue_enabled', true)->whereDoesntHave('departmentQueue')->get()->each(function (Department $department): void {
            $queue = DepartmentQueue::query()->create(['facility_id' => currentFacility()?->id, 'department_id' => $department->id, 'queue_prefix' => str($department->code)->upper()->substr(0, 3), 'is_active' => true, 'created_by' => auth()->id()]);
            $this->queues[$queue->id] = ['queue_prefix' => $queue->queue_prefix, 'is_active' => true, 'print_tickets' => false, 'display_screen_enabled' => false];
        });

        return view('livewire.settings.workflow.index', [
            'workflowSettings' => self::ACTIVE_SETTINGS,
            'workflowModes' => WorkflowMode::cases(),
            'procedures' => currentFacility() ? app(ReceptionDirectProcedureService::class)->procedures(currentFacility()) : collect(),
            'departmentQueues' => DepartmentQueue::query()->forCurrentFacility()->with('department')->orderBy('queue_prefix')->get(),
        ])->layout('components.layouts.app', ['title' => 'Workflow Settings', 'description' => 'Facility patient movement and queue rules.']);
    }
}
