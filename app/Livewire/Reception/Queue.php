<?php

namespace App\Livewire\Reception;

use App\Enums\QueueStatus;
use App\Models\Department;
use App\Models\PatientQueue;
use App\Services\BillingOnlySettlementService;
use App\Services\LaboratoryReportService;
use App\Services\VisitCancellationService;
use App\Support\Notifier;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;

class Queue extends Component
{
    /** Status filters shown as summary cards, with Swahili labels. */
    public const STATUSES = [
        'waiting' => 'Wanasubiri',
        'called' => 'Wameitwa',
        'serving' => 'Wanahudumiwa',
        'skipped' => 'Waliorukwa',
        'completed' => 'Wamemaliza',
    ];

    public const PRIORITIES = [
        'emergency' => 'Dharura',
        'urgent' => 'Haraka',
        'normal' => 'Kawaida',
    ];

    /** Statuses that still need attention; counted on the department tabs. */
    private const ACTIVE = ['waiting', 'called', 'serving', 'skipped'];

    #[Url]
    public string $department = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $priority = '';

    #[Url(as: 'q')]
    public string $search = '';

    /** Queue row whose visit the admin is cancelling, and why. */
    public ?int $cancelQueueId = null;

    public string $cancelReason = '';

    public function mount(): void
    {
        Gate::authorize('reception.manage-queue');
    }

    public function setStatus(string $status): void
    {
        $this->status = $this->status === $status || ! array_key_exists($status, self::STATUSES) ? '' : $status;
    }

    public function setDepartment(string $department): void
    {
        $this->department = $department;
    }

    public function callPatient(int $queueId): void
    {
        $queue = $this->todaysQueue($queueId, ['waiting', 'skipped', 'called']);
        $queue?->update(['queue_status' => QueueStatus::Called, 'called_at' => now()]);
    }

    public function skip(int $queueId): void
    {
        $queue = $this->todaysQueue($queueId, ['waiting', 'called']);
        $queue?->update(['queue_status' => QueueStatus::Skipped, 'skipped_at' => now()]);
    }

    public function complete(int $queueId): void
    {
        $queue = $this->todaysQueue($queueId, ['waiting', 'called', 'serving', 'skipped']);
        $queue?->update(['queue_status' => QueueStatus::Completed, 'service_completed_at' => now()]);
    }

    /** Send a closed billing-only visit of today back to the doctor without re-registering. */
    public function returnToDoctor(int $queueId, BillingOnlySettlementService $billingOnly): void
    {
        Gate::authorize('reception.manage-queue');
        $queue = PatientQueue::query()->forCurrentFacility()->whereDate('queue_date', today())->with('visit')->find($queueId);
        if (! $queue?->visit) {
            return;
        }

        try {
            $billingOnly->returnToDoctor($queue->visit, auth()->user());
        } catch (ValidationException $exception) {
            Notifier::error(collect($exception->errors())->flatten()->first());

            return;
        }
        Notifier::success('Mgonjwa amerudishwa kwenye foleni ya daktari.');
    }

    public function confirmCancelVisit(int $queueId, VisitCancellationService $cancellation): void
    {
        abort_unless($cancellation->canCancel(auth()->user()), 403);
        $this->resetErrorBag();
        $this->cancelQueueId = $queueId;
        $this->cancelReason = '';
    }

    public function cancelVisit(VisitCancellationService $cancellation): void
    {
        abort_unless($cancellation->canCancel(auth()->user()), 403);
        $this->resetErrorBag();
        $queue = PatientQueue::query()->forCurrentFacility()->with('visit')->find($this->cancelQueueId);
        if (! $queue?->visit) {
            $this->reset('cancelQueueId', 'cancelReason');

            return;
        }

        try {
            $cancellation->cancel($queue->visit, auth()->user(), $this->cancelReason);
        } catch (ValidationException $exception) {
            $this->addError('cancelReason', collect($exception->errors())->flatten()->first());

            return;
        }
        $this->reset('cancelQueueId', 'cancelReason');
        Notifier::success('Ziara imeghairiwa.');
    }

    public function render(LaboratoryReportService $reports, BillingOnlySettlementService $billingOnly, VisitCancellationService $cancellation): View
    {
        $counts = $this->baseQuery(withStatus: false)
            ->selectRaw('queue_status, COUNT(*) as total')
            ->groupBy('queue_status')
            ->pluck('total', 'queue_status');

        $departmentCounts = PatientQueue::query()->forCurrentFacility()->whereDate('queue_date', today())
            ->whereIn('queue_status', self::ACTIVE)
            ->selectRaw('department_id, COUNT(*) as total')
            ->groupBy('department_id')
            ->pluck('total', 'department_id');

        $queues = $this->baseQuery()
            ->with(['patient', 'visit.laboratoryOrders.items.results', 'department'])
            ->orderByRaw("case queue_status when 'called' then 1 when 'serving' then 2 when 'waiting' then 3 when 'skipped' then 4 else 5 end")
            ->orderByRaw("case priority when 'emergency' then 1 when 'urgent' then 2 else 3 end")
            ->orderBy('created_at')
            ->get();

        $reportEligibility = $queues
            ->flatMap(fn (PatientQueue $queue) => $queue->visit->laboratoryOrders)
            ->mapWithKeys(fn ($order): array => [$order->id => $reports->isEligible($order)]);

        // One "return to doctor" button per closed billing-only visit, on its latest row.
        $returnable = $queues->groupBy('visit_id')
            ->map(fn ($rows) => $rows->sortByDesc('id')->first())
            ->filter(fn (PatientQueue $queue): bool => $billingOnly->canReturnToDoctor($queue->visit))
            ->pluck('id')
            ->all();

        return view('livewire.reception.queue', [
            'returnable' => $returnable,
            'canCancelVisits' => $cancellation->canCancel(auth()->user()),
            'cancelQueue' => $this->cancelQueueId ? $queues->firstWhere('id', $this->cancelQueueId) : null,
            'queues' => $queues,
            'counts' => $counts,
            'departments' => Department::query()->forCurrentFacility()->where('queue_enabled', true)->where('is_active', true)->orderBy('name')->get(),
            'departmentCounts' => $departmentCounts,
            'reportEligibility' => $reportEligibility,
        ])->layout('components.layouts.app', ['title' => 'Reception Queue', 'description' => 'Foleni ya wagonjwa wa leo.']);
    }

    private function baseQuery(bool $withStatus = true): Builder
    {
        $search = trim($this->search);

        return PatientQueue::query()->forCurrentFacility()->whereDate('queue_date', today())
            ->when($this->department !== '', fn ($query) => $query->where('department_id', (int) $this->department))
            ->when($this->priority !== '', fn ($query) => $query->where('priority', $this->priority))
            ->when($withStatus && $this->status !== '', fn ($query) => $query->where('queue_status', $this->status))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('queue_number', 'like', "%{$search}%")
                ->orWhereHas('visit', fn ($visit) => $visit->where('visit_number', 'like', "%{$search}%"))
                ->orWhereHas('patient', fn ($patient) => $patient->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('patient_number', 'like', "%{$search}%")
                    ->orWhere('primary_phone', 'like', "%{$search}%"))));
    }

    /** A queue entry of this facility, today, in one of the allowed states. */
    private function todaysQueue(int $queueId, array $allowedStatuses): ?PatientQueue
    {
        Gate::authorize('reception.manage-queue');

        return PatientQueue::query()->forCurrentFacility()->whereDate('queue_date', today())
            ->whereIn('queue_status', $allowedStatuses)
            ->find($queueId);
    }
}
