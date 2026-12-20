<?php

namespace App\Livewire\Opd;

use App\Enums\VisitStatus;
use App\Models\Visit;
use App\Services\ClinicalEncounterService;
use App\Support\Notifier;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Queue extends Component
{
    use WithPagination;

    /** Summary cards; each filters the list to these visit statuses. */
    public const STAGES = [
        // Every "still waiting" status a visit can carry at OPD (after payment, a return from
        // the lab or from reception), so no patient sitting at OPD drops out of the list.
        'waiting' => ['label' => 'Wanasubiri daktari', 'statuses' => [VisitStatus::AwaitingDepartment, VisitStatus::InQueue, VisitStatus::Registered, VisitStatus::Waiting, VisitStatus::Called]],
        'consulting' => ['label' => 'Wako na daktari', 'statuses' => [VisitStatus::InProgress, VisitStatus::InConsultation, VisitStatus::Serving]],
        'review' => ['label' => 'Majibu ya kupitia', 'statuses' => [VisitStatus::AwaitingDoctorReview]],
    ];

    #[Url(as: 'q')]
    public string $search = '';

    #[Url]
    public string $priority = '';

    #[Url(as: 'payer')]
    public string $payerType = '';

    #[Url]
    public string $stage = '';

    public function setStage(string $stage): void
    {
        $this->stage = $this->stage === $stage || ! array_key_exists($stage, self::STAGES) ? '' : $stage;
        $this->resetPage();
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['search', 'priority', 'payerType'], true)) {
            $this->resetPage();
        }
    }

    public function mount(): void
    {
        Gate::authorize('opd.view-queue');
    }

    public function startConsultation(Visit $visit, ClinicalEncounterService $service): mixed
    {
        Gate::authorize('opd.start-consultation');
        abort_unless($visit->facility_id === currentFacility()?->id, 403);
        $service->startEncounter($visit, auth()->user());
        Notifier::success('Consultation imeanza.');

        return redirect()->route('opd.consultation', $visit);
    }

    public function render(): View
    {
        $statusCounts = $this->baseQuery()->selectRaw('visit_status, COUNT(*) as total')->groupBy('visit_status')->pluck('total', 'visit_status');
        $stageCounts = collect(self::STAGES)->map(fn ($stage) => collect($stage['statuses'])->sum(fn (VisitStatus $status) => (int) ($statusCounts[$status->value] ?? 0)));

        $visits = $this->baseQuery()->with([
            'patient',
            'currentQueue',
            'latestCompletedTriageAssessment.clinicalAlerts',
            'activeClinicalEncounter',
            'invoice',
        ])
            ->when($this->stage !== '', fn ($query) => $query->whereIn('visit_status', array_map(fn (VisitStatus $status) => $status->value, self::STAGES[$this->stage]['statuses'])))
            // Today's patients first: visits left open from earlier days must not push them to a later page.
            ->orderByRaw('case when registered_at >= ? then 0 else 1 end', [today()->toDateTimeString()])
            ->orderByRaw("case priority when 'emergency' then 1 when 'urgent' then 2 else 3 end")
            ->oldest('registered_at')
            ->paginate(25);

        return view('livewire.opd.queue', [
            'visits' => $visits,
            'stageCounts' => $stageCounts,
            'emergencyCount' => $this->baseQuery()->where('priority', 'emergency')->count(),
        ])->layout('components.layouts.app', ['title' => 'Foleni ya OPD', 'description' => 'Wagonjwa wanaosubiri consultation.']);
    }

    private function baseQuery(): Builder
    {
        $search = trim($this->search);
        $statuses = collect(self::STAGES)->flatMap(fn ($stage) => $stage['statuses'])->map(fn (VisitStatus $status) => $status->value)->all();

        return Visit::query()->forCurrentFacility()
            ->whereHas('currentDepartment', fn ($query) => $query->where('code', 'OPD'))
            ->whereIn('visit_status', $statuses)
            ->when($this->priority !== '', fn ($query) => $query->where('priority', $this->priority))
            ->when($this->payerType !== '', fn ($query) => $query->where('payer_type', $this->payerType))
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('visit_number', 'like', "%{$search}%")
                ->orWhereHas('currentQueue', fn ($queue) => $queue->where('queue_number', 'like', "%{$search}%"))
                ->orWhereHas('patient', fn ($patient) => $patient->where('first_name', 'like', "%{$search}%")
                    ->orWhere('last_name', 'like', "%{$search}%")
                    ->orWhere('patient_number', 'like', "%{$search}%")
                    ->orWhere('primary_phone', 'like', "%{$search}%"))));
    }
}
