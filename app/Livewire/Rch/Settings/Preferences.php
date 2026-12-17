<?php

namespace App\Livewire\Rch\Settings;

use App\Models\FacilitySetting;
use App\Services\TriageRoutingService;
use App\Support\Notifier;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Component;

class Preferences extends Component
{
    public bool $triageRequired = true;

    public function mount(TriageRoutingService $triageRouting): void
    {
        Gate::authorize('rch.manage-settings');
        $this->triageRequired = $triageRouting->rchTriageRequired((int) currentFacility()?->id);
    }

    public function save(): void
    {
        Gate::authorize('rch.manage-settings');
        $facilityId = currentFacility()?->id;
        abort_unless($facilityId, 404);

        FacilitySetting::query()->updateOrCreate(
            ['facility_id' => $facilityId, 'key' => 'rch.triage_required'],
            ['value' => $this->triageRequired ? '1' : '0', 'type' => 'boolean', 'group' => 'rch', 'is_public' => false],
        );

        Notifier::success('messages.updated');
    }

    public function render(): View
    {
        return view('livewire.rch.settings.preferences')->layout('components.layouts.app', ['title' => 'RCH Preferences']);
    }
}
