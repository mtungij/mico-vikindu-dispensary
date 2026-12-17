@if(($duplicates['status'] ?? 'none') !== 'none')
    @php($severity = $duplicates['status'])
    <div class="mt-3 rounded-md border p-4 {{ $severity === 'exact' ? 'border-red-300 bg-red-50 text-red-900' : 'border-amber-300 bg-amber-50 text-amber-900' }}">
        <p class="font-semibold">{{ $severity === 'exact' ? 'Mgonjwa huyu anaonekana tayari yupo kwenye mfumo. Chagua rekodi iliyopo.' : 'Kuna mgonjwa anayefanana. Hakiki rekodi iliyopo kabla ya kuunda mpya.' }}</p>
        <div class="mt-3 space-y-2">
            @foreach($duplicates['matches'] as $duplicateMatch)
                @php($matchedPatient = $duplicateMatch['patient'])
                <div class="rounded border border-current/20 bg-white/60 p-3" wire:key="duplicate-match-{{ $matchedPatient->id }}">
                    <p class="font-semibold">{{ $matchedPatient->fullName() }} · {{ $matchedPatient->patient_number }}</p>
                    <p class="text-xs">{{ implode(', ', $duplicateMatch['reasons']) }}</p>
                    @if($matchedPatient->activeVisit)<p class="mt-1 text-xs font-semibold">Active visit: {{ $matchedPatient->activeVisit->visit_number }}</p>@endif
                    <div class="mt-2 flex flex-wrap gap-2"><x-primary-button type="button" wire:click="selectExistingPatient({{ $matchedPatient->id }})">Select Patient</x-primary-button><a href="{{ route('patients.show', $matchedPatient) }}" class="rounded-md border border-slate-400 px-3 py-2 text-xs font-semibold">View Patient</a>@if($matchedPatient->activeVisit)<a href="{{ route('patients.show', $matchedPatient) }}" class="rounded-md border border-amber-500 px-3 py-2 text-xs font-semibold">Open Active Visit</a>@endif</div>
                </div>
            @endforeach
        </div>
        @if($severity === 'exact')
            @can('patients.override-duplicate-warning')
                @if(!$showStrongDuplicateOverride)<x-secondary-button type="button" wire:click="requestDuplicateOverride" class="mt-3">Request New Record Override</x-secondary-button>@else<div class="mt-3 space-y-2"><p class="font-semibold">Thibitisha kuwa huyu ni mgonjwa tofauti na eleza sababu.</p><x-textarea wire:model="duplicateOverrideReason" rows="2" placeholder="Sababu ya kuunda rekodi mpya" /><x-input-error :messages="$errors->get('duplicateOverrideReason')" /><x-primary-button type="button" wire:click="confirmDuplicateOverride">Confirm New Record Override</x-primary-button>@if($confirmDuplicateCreation)<p class="text-sm font-semibold text-emerald-700">Duplicate override approved</p>@endif</div>@endif
            @endcan
        @else
            @if($severity === 'probable')<div class="mt-3"><x-textarea wire:model="duplicateOverrideReason" rows="2" placeholder="Kwa nini huyu ni mgonjwa tofauti?" /><x-input-error :messages="$errors->get('duplicateOverrideReason')" /></div>@endif
            <x-secondary-button type="button" wire:click="confirmDifferentPatient" class="mt-3">This is a Different Patient</x-secondary-button>
            @if($confirmDuplicateCreation)<p class="mt-2 text-sm font-semibold text-emerald-700">Confirmed as a different patient.</p>@endif
        @endif
    </div>
@endif
