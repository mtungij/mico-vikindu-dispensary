<div class="space-y-6">
    <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
        <div class="grid gap-3 md:grid-cols-4 lg:min-w-[820px]">
            <x-text-input wire:model.live.debounce.300ms="search" placeholder="Tafuta mgonjwa..." />
            <x-select-input wire:model.live="gender">
                <option value="">Gender zote</option>
                @foreach($genders as $g)<option value="{{ $g->value }}">{{ $g->label() }}</option>@endforeach
            </x-select-input>
            <x-select-input wire:model.live="status">
                <option value="">Status zote</option>
                @foreach($statuses as $s)<option value="{{ $s->value }}">{{ $s->label() }}</option>@endforeach
            </x-select-input>
            <x-select-input wire:model.live="payerType">
                <option value="">Payers zote</option>
                @foreach($payerTypes as $p)<option value="{{ $p->value }}">{{ $p->label() }}</option>@endforeach
            </x-select-input>
        </div>
        @can('create', \App\Models\Patient::class)
            <x-primary-button wire:click="create"><x-lucide-user-plus class="h-4 w-4" /> Sajili Mgonjwa</x-primary-button>
        @endcan
    </div>

    <x-card>
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-slate-200 text-sm dark:divide-slate-700">
                <thead><tr class="text-left text-xs font-semibold uppercase text-slate-500"><th class="px-4 py-3">Patient</th><th>Number</th><th>Gender/Age</th><th>Phone</th><th>Payer</th><th>Last Visit</th><th>Active Visit</th><th>Status</th><th class="text-right">Actions</th></tr></thead>
                <tbody class="divide-y divide-slate-100 dark:divide-slate-800">
                    @forelse($patients as $patient)
                        <tr>
                            <td class="px-4 py-3"><div class="flex items-center gap-3"><div class="flex h-10 w-10 items-center justify-center rounded-md bg-primary text-white">{{ $patient->initials() }}</div><a class="font-semibold hover:text-primary" href="{{ route('patients.show', $patient) }}">{{ $patient->fullName() }}</a></div></td>
                            <td>{{ $patient->patient_number }}</td><td>{{ $patient->gender->label() }} / {{ $patient->ageLabel() }}</td><td>{{ $patient->primary_phone ?? '-' }}</td><td>{{ $patient->primaryPayerProfile?->payer_type?->label() ?? '-' }}</td><td>{{ $patient->latestVisit?->visit_number ?? '-' }}</td><td>{{ $patient->activeVisit?->visit_number ?? '-' }}</td>
                            <td><x-badge :tone="$patient->patient_status->badge()">{{ $patient->patient_status->label() }}</x-badge></td>
                            <td class="text-right"><div class="flex justify-end gap-1"><a class="rounded-md p-2 hover:bg-slate-100 dark:hover:bg-slate-800" href="{{ route('patients.show', $patient) }}"><x-lucide-eye class="h-4 w-4" /></a>@can('replaceCard', $patient)<a class="rounded-md p-2 hover:bg-slate-100 dark:hover:bg-slate-800" href="{{ route('patients.show', $patient) }}"><x-lucide-refresh-cw class="h-4 w-4" /></a>@endcan</div></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="px-4 py-10"><x-empty-state icon="users" title="Hakuna wagonjwa" message="Wagonjwa wataonekana hapa." /></td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $patients->links() }}</div>
    </x-card>

    <x-modal :show="$showModal" title="Sajili Mgonjwa" close="$set('showModal', false)" :maxWidth="$quickMode ? '2xl' : '6xl'">
        @if($quickMode)
            @include('livewire.patients.partials.quick-registration')
        @else
        <form wire:submit="save" class="space-y-5">
            <div class="grid gap-2 sm:grid-cols-6">
                @foreach([1 => 'Tafuta', 2 => 'Binafsi', 3 => 'Mawasiliano', 4 => 'Malipo', 5 => 'Visit', 6 => 'Hakiki'] as $n => $label)
                    <button type="button" wire:click="$set('step', {{ $n }})" class="rounded-md px-3 py-2 text-xs font-semibold {{ $step === $n ? 'bg-primary text-white' : 'bg-slate-100 dark:bg-slate-800' }}">{{ $n }}. {{ $label }}</button>
                @endforeach
            </div>

            @if($errors->any())
                <div role="alert" class="rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200">
                    <p class="font-semibold">Tafadhali rekebisha taarifa zifuatazo.</p>
                    <ul class="mt-2 list-disc space-y-1 pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
                </div>
            @endif

            @if($step === 1)
                <div class="space-y-3">
                    @if($selectedPatient)
                        <div class="flex flex-col justify-between gap-3 rounded-md border border-emerald-200 bg-emerald-50 p-4 dark:border-emerald-900 dark:bg-emerald-950/40 md:flex-row">
                            <div><p class="font-semibold">Existing patient selected: {{ $selectedPatient->fullName() }}</p><p class="text-sm text-slate-600 dark:text-slate-300">{{ $selectedPatient->patient_number }} · {{ $selectedPatient->primary_phone ?: '-' }} · Last visit: {{ $selectedPatient->latestVisit?->visit_number ?: '-' }}</p>@if($selectedPatient->activeVisit)<p class="mt-1 font-semibold text-amber-700">Active visit: {{ $selectedPatient->activeVisit->visit_number }}</p>@endif</div>
                            <x-secondary-button type="button" wire:click="clearSelectedPatient">Change Patient</x-secondary-button>
                        </div>
                    @endif
                    <p class="text-sm text-slate-500">Tafuta kwa namba ya mgonjwa, jina, simu, NIDA au namba ya bima.</p>
                    <div class="relative"><x-text-input wire:model.live.debounce.300ms="patientLookup" placeholder="Andika angalau herufi/namba 2..." class="w-full" /><span wire:loading wire:target="patientLookup" class="absolute right-3 top-2 text-xs text-slate-500">Inatafuta...</span></div>
                    @if(mb_strlen($patientLookup) >= 2)
                        <div class="space-y-2">
                            @forelse($patientMatches as $match)
                                <div class="rounded-md border border-slate-200 p-3 dark:border-slate-700"><div class="flex flex-col justify-between gap-3 md:flex-row"><div><p class="font-semibold">{{ $match['name'] }} · {{ $match['patient_number'] }}</p><p class="text-xs font-semibold text-primary">{{ $match['match_reason'] }}</p><p class="text-xs text-slate-500">{{ $match['age'] }} · {{ $match['sex'] }} · {{ $match['phone'] ?: '-' }} · NIDA {{ $match['nida'] ?: '-' }}</p><p class="text-xs text-slate-500">Last visit: {{ $match['last_visit'] ?: '-' }} · Payer: {{ $match['payer'] ?: '-' }} · Status: {{ $match['status'] ?: '-' }}</p>@if($match['active_visit'])<p class="mt-1 font-semibold text-amber-700">Active visit: {{ $match['active_visit'] }}</p>@endif</div><div class="flex flex-wrap gap-2"><x-primary-button type="button" wire:click="selectExistingPatient({{ $match['id'] }})">Select Patient</x-primary-button><a href="{{ route('patients.show', $match['id']) }}" class="rounded-md border border-slate-300 px-3 py-2 text-xs font-semibold">View Patient</a>@if($match['active_visit_id'])<a href="{{ $match['active_visit_url'] }}" class="rounded-md border border-amber-400 px-3 py-2 text-xs font-semibold text-amber-700">Open Active Visit</a>@endif</div></div></div>
                            @empty
                                <p class="rounded-md bg-slate-50 p-4 text-sm text-slate-500 dark:bg-slate-800">Hakuna mgonjwa aliyepatikana.</p>
                            @endforelse
                        </div>
                    @endif
                    <div class="border-t border-slate-200 pt-3 dark:border-slate-700">
                        <p class="mb-2 text-sm font-semibold">Au anza rekodi mpya</p>
                        <div class="grid gap-3 md:grid-cols-3"><x-text-input wire:model="personal.first_name" placeholder="First name" /><x-text-input wire:model="personal.last_name" placeholder="Last name" /><x-text-input wire:model="personal.primary_phone" placeholder="Simu (si lazima)" /></div>
                        <x-input-error :messages="$errors->get('personal.primary_phone')" class="mt-2" />
                        <x-secondary-button type="button" wire:click="searchDuplicates" class="mt-3"><x-lucide-search class="h-4 w-4" /> Kagua duplicate</x-secondary-button>
                        <x-input-error :messages="$errors->get('duplicate')" class="mt-2" />
                        @include('livewire.patients.partials.duplicate-review')
                    </div>
                </div>
            @endif

            @if($step === 2)
                <div class="grid gap-4 md:grid-cols-3"><div><x-input-label value="First name" /><x-text-input wire:model="personal.first_name" /></div><div><x-input-label value="Middle" /><x-text-input wire:model="personal.middle_name" /></div><div><x-input-label value="Last name" /><x-text-input wire:model="personal.last_name" /></div><div><x-input-label value="Gender" /><x-select-input wire:model="personal.gender"><option value="">Chagua</option>@foreach($genders as $g)<option value="{{ $g->value }}">{{ $g->label() }}</option>@endforeach</x-select-input></div><div><x-input-label value="DOB" /><x-text-input type="date" wire:model="personal.date_of_birth" /></div><div><x-input-label value="Umri (kama hakuna DOB)" /><div class="grid grid-cols-2 gap-2"><label class="block text-xs text-slate-500">Miaka<x-text-input type="number" min="0" max="130" wire:model="personal.age_years" placeholder="0" /></label><label class="block text-xs text-slate-500">Miezi<x-text-input type="number" min="0" max="11" wire:model="personal.age_months" placeholder="0" /></label></div><x-input-error :messages="$errors->get('personal.age_years')" class="mt-1" /><x-input-error :messages="$errors->get('personal.age_months')" class="mt-1" /></div><div><x-input-label value="NIDA" /><x-text-input wire:model="personal.nida_number" /></div><div><x-input-label value="Blood group" /><x-select-input wire:model="personal.blood_group">@foreach(\App\Livewire\Forms\PatientPersonalForm::BLOOD_GROUPS as $value => $label)<option value="{{ $value }}">{{ $label }}</option>@endforeach</x-select-input><x-input-error :messages="$errors->get('personal.blood_group')" class="mt-1" /></div><div><x-input-label value="Occupation" /><x-text-input wire:model="personal.occupation" /></div></div>
            @endif

            @if($step === 3)
                <div class="grid gap-4 md:grid-cols-3"><div><x-input-label value="Phone (si lazima)" /><x-text-input wire:model="personal.primary_phone" placeholder="Mfano 0712345678" /><x-input-error :messages="$errors->get('personal.primary_phone')" class="mt-1" /></div><div><x-input-label value="Email" /><x-text-input wire:model="personal.email" /></div><div><x-input-label value="Region" /><x-text-input wire:model="personal.region" /></div><div><x-input-label value="District" /><x-text-input wire:model="personal.district" /></div><div><x-input-label value="Ward" /><x-text-input wire:model="personal.ward" /></div><div><x-input-label value="Address" /><x-text-input wire:model="personal.physical_address" /></div></div>
            @endif

            @if($step === 4)
                <div class="grid gap-4 md:grid-cols-2"><div><x-input-label value="Payer type" /><x-select-input wire:model.live="payer.payer_type">@foreach($registrationPayerTypes as $p)<option value="{{ $p->value }}">{{ $p->label() }}</option>@endforeach</x-select-input></div>@if($payer->payer_type === 'insurance')<div><x-input-label value="Provider" /><x-select-input wire:model.live="payer.insurance_provider_id"><option value="">Chagua</option>@foreach($providers as $provider)<option value="{{ $provider->id }}">{{ $provider->name }}</option>@endforeach</x-select-input></div><div><x-input-label value="Membership" /><x-text-input wire:model="payer.membership_number" /></div>@endif @if($payer->payer_type === 'corporate')<div><x-input-label value="Corporate" /><x-select-input wire:model.live="payer.corporate_account_id"><option value="">Chagua</option>@foreach($corporates as $corp)<option value="{{ $corp->id }}">{{ $corp->name }}</option>@endforeach</x-select-input></div>@endif</div>
            @endif

            @if($step === 5)
                <div class="grid gap-4 md:grid-cols-3"><div><x-input-label value="Visit type" /><x-select-input wire:model.live="visit.visit_type"><option value="new_patient">New</option><option value="returning_patient" @disabled(!$selectedPatientId)>Returning</option><option value="emergency">Emergency</option></x-select-input>@if(!$selectedPatientId)<p class="mt-1 text-xs text-slate-500">Select an existing patient in Step 1 to open a Returning visit.</p>@endif</div><div><x-input-label value="Destination" /><x-select-input wire:model.live="visit.destination_department_id"><option value="">Chagua</option>@foreach($departments as $department)<option value="{{ $department->id }}">{{ $department->name }}</option>@endforeach</x-select-input></div>@if(!$this->isDirectLaboratory())<div><x-input-label :value="$rchDestination ? 'RCH service' : 'Consultation service'" /><x-select-input wire:model.live="visit.consultation_service_id" :required="$rchDestination"><option value="">{{ $rchDestination ? 'Select RCH service' : 'None' }}</option>@foreach($services as $service)<option value="{{ $service->id }}">{{ $rchDestination ? \App\Enums\RchService::from($service->code)->label() : $service->name }}</option>@endforeach</x-select-input><x-input-error :messages="$errors->get('visit.consultation_service_id')" />
                @if($rchDestination)
                    <p class="mt-1 text-xs text-slate-600 dark:text-slate-400">Child Growth Monitoring requires a valid date of birth or an existing RCH child record.</p>
                @endif
                </div>@endif<div><x-input-label value="Priority" /><x-select-input wire:model="visit.priority"><option value="normal">Normal</option><option value="urgent">Urgent</option><option value="emergency">Emergency</option></x-select-input></div><div><x-input-label value="Source" /><x-text-input wire:model="visit.source" /></div><div><x-input-label value="Reason for visit" /><x-text-input wire:model="visit.reason_for_visit" /></div>@unless($rchDestination)<label class="flex items-center gap-2 pt-6 text-sm"><x-checkbox wire:model.live="visit.require_payment_before_service" /> Payment before service</label>@endunless</div>
                @if($this->isDirectLaboratory())<x-card class="mt-4"><h3 class="font-semibold">Laboratory Tests <span class="text-red-600">*</span></h3><p class="mt-1 text-sm text-slate-500">Chagua kipimo kimoja au zaidi. Vipimo vilivyochaguliwa vitaongezwa kwenye invoice.</p><div class="mt-3 grid gap-2 md:grid-cols-2">@foreach($laboratoryTests as $test)<label class="flex items-start gap-3 rounded border border-slate-200 p-3 dark:border-slate-700"><x-checkbox wire:model.live="selectedLaboratoryTestIds" value="{{ $test->service_id }}" /><span><span class="block font-medium">{{ $test->name }}</span><span class="text-xs text-slate-500">{{ $test->specimenType?->name ?? 'Specimen not specified' }}</span></span></label>@endforeach</div><x-input-error :messages="$errors->get('selectedLaboratoryTestIds')" class="mt-2" /></x-card>@endif
                <x-card class="mt-4"><div class="flex items-center justify-between"><h3 class="font-semibold">Muhtasari wa Gharama</h3><span wire:loading class="text-xs text-slate-500">Inahesabu...</span></div>@foreach(($chargePreview['blocking_errors'] ?? []) as $error)<div class="mt-3 rounded-md bg-red-50 p-3 text-sm text-red-700 dark:bg-red-950/40 dark:text-red-200">{{ $error }}</div>@endforeach @foreach(($chargePreview['warnings'] ?? []) as $warning)<div class="mt-3 rounded-md bg-amber-50 p-3 text-sm text-amber-800 dark:bg-amber-950/40 dark:text-amber-200">{{ $warning }}</div>@endforeach<div class="mt-4 divide-y divide-slate-200 text-sm dark:divide-slate-700">@forelse(($chargePreview['lines'] ?? []) as $line)<div class="flex items-center justify-between py-2"><div><p class="font-medium">{{ $line['service_name'] }}</p><p class="text-xs uppercase text-slate-500">{{ $line['kind'] }}</p></div><div class="text-right"><p class="font-semibold">TSh {{ number_format($line['amount'], 2) }}</p><p class="text-xs text-slate-500">Patient {{ number_format($line['patient_amount'], 2) }} / Cover {{ number_format($line['insurance_amount'], 2) }}</p></div></div>@empty<p class="py-3 text-sm text-slate-500">Hakuna gharama.</p>@endforelse</div><div class="mt-4 grid gap-3 border-t border-slate-200 pt-4 text-sm dark:border-slate-700 md:grid-cols-4"><div><p class="text-slate-500">Total</p><p class="font-semibold">TSh {{ number_format($chargePreview['total'] ?? 0, 2) }}</p></div><div><p class="text-slate-500">Patient Pays</p><p class="font-semibold">TSh {{ number_format($chargePreview['patient_amount'] ?? 0, 2) }}</p></div><div><p class="text-slate-500">Insurance Covers</p><p class="font-semibold">TSh {{ number_format($chargePreview['insurance_amount'] ?? 0, 2) }}</p></div><div><p class="text-slate-500">Next</p><p class="font-semibold">{{ $chargePreview['next_step'] ?? '-' }}</p></div></div></x-card>
            @endif

            @if($step === 6)
                @if($this->returningPatientIsMissing())<div class="rounded-md border border-red-200 bg-red-50 p-4 text-sm font-semibold text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200">Chagua mgonjwa wa zamani kabla ya kuhifadhi Returning Visit.</div>@endif
                @if($selectedPatient?->activeVisit)<div class="rounded-md border border-amber-300 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200"><p class="font-semibold">Mgonjwa huyu tayari ana visit inayoendelea: {{ $selectedPatient->activeVisit->visit_number }}.</p><div class="mt-3 flex flex-wrap gap-2"><a href="{{ $this->activeVisitUrl($selectedPatient) }}" class="rounded-md border border-amber-500 px-3 py-2 font-semibold">Open Active Visit</a><a href="{{ $this->activeVisitUrl($selectedPatient) }}" class="rounded-md border border-amber-500 px-3 py-2 font-semibold">Continue Existing Visit</a></div>@if(! $rchDestination && auth()->user()->can('reception.override-active-visit'))<div class="mt-3"><x-input-label value="Reason for creating another visit" /><x-textarea wire:model="activeVisitOverrideReason" rows="2" placeholder="Eleza sababu ya kuunda visit nyingine" /><x-input-error :messages="$errors->get('activeVisitOverrideReason')" /></div>@endif</div>@endif
                <div class="grid gap-4 md:grid-cols-2">
                    <x-card><h3 class="font-semibold">Patient</h3>@if($selectedPatient)<p>{{ $selectedPatient->fullName() }}</p><p class="text-sm text-slate-500">{{ $selectedPatient->patient_number }} · {{ $selectedPatient->primary_phone ?: '-' }}</p><p class="text-sm text-slate-500">Last visit: {{ $selectedPatient->latestVisit?->visit_number ?: '-' }}</p><p class="text-sm font-medium text-emerald-700">Patient status: Existing</p>@else<p>{{ $personal->first_name }} {{ $personal->last_name }}</p><p class="text-sm text-slate-500">Patient status: New</p>@if($confirmDuplicateCreation && ($duplicates['status'] ?? 'none') === 'exact')<p class="mt-1 text-sm font-semibold text-amber-700">Duplicate override approved</p>@endif @endif</x-card>
                    <x-card><h3 class="font-semibold">Payer</h3><p>{{ $payer->payer_type }}</p></x-card>
                    <x-card><h3 class="font-semibold">Visit</h3><p>{{ $selectedPatient ? 'Returning' : $visit->visit_type }} / {{ $visit->priority }}</p><p class="text-sm text-slate-500">Destination: {{ $departments->firstWhere('id', (int) $visit->destination_department_id)?->name ?? '-' }}</p><p class="text-sm text-slate-500">{{ $rchDestination ? 'RCH service' : 'Consultation' }}: {{ $chargePreview['consultation']['service_name'] ?? '-' }}</p><p class="text-sm text-slate-500">Next step: {{ $chargePreview['next_step'] ?? '-' }}</p></x-card>
                    <x-card><h3 class="font-semibold">Charges</h3><div class="mt-2 space-y-1 text-sm">@if($rchDestination)<div class="flex justify-between"><span>Registration</span><span>TSh 0.00</span></div>@endif @foreach(($chargePreview['lines'] ?? []) as $line)<div class="flex justify-between"><span>{{ $line['service_name'] }}</span><span>TSh {{ number_format($line['amount'], 2) }}</span></div>@endforeach<div class="flex justify-between border-t border-slate-200 pt-2 font-semibold dark:border-slate-700"><span>Total</span><span>TSh {{ number_format($chargePreview['total'] ?? 0, 2) }}</span></div><div class="flex justify-between"><span>Patient</span><span>TSh {{ number_format($chargePreview['patient_amount'] ?? 0, 2) }}</span></div><div class="flex justify-between"><span>Payer</span><span>TSh {{ number_format($chargePreview['payer_amount'] ?? 0, 2) }}</span></div></div></x-card>
                    @foreach(($chargePreview['blocking_errors'] ?? []) as $error)<div class="rounded-md bg-red-50 p-3 text-sm text-red-700 dark:bg-red-950/40 dark:text-red-200">{{ $error }}</div>@endforeach
                </div>
            @endif

            @php($saveBlocked = $this->returningPatientIsMissing() || ($selectedPatient?->activeVisit && ($rchDestination || !auth()->user()->can('reception.override-active-visit') || mb_strlen(trim($activeVisitOverrideReason)) < 10)))
            <div class="flex justify-between border-t border-slate-200 pt-4 dark:border-slate-700">
                <x-secondary-button type="button" wire:click="previousStep">Nyuma</x-secondary-button>
                @if($step < 6)
                    <x-primary-button type="button" wire:click="nextStep">Endelea</x-primary-button>
                @else
                    <div class="text-right">@if($saveBlocked)<p class="mb-2 text-xs text-red-700">Hifadhi imezuiwa mpaka tatizo lililo juu lirekebishwe.</p>@endif<x-primary-button wire:loading.attr="disabled" wire:target="save" :disabled="$saveBlocked"><span wire:loading.remove wire:target="save" class="inline-flex items-center gap-2"><x-lucide-save class="h-4 w-4" /> Hifadhi</span><span wire:loading wire:target="save">Inahifadhi...</span></x-primary-button></div>
                @endif
            </div>
        </form>
        @endif
    </x-modal>

    <x-modal :show="$showTicketModal" title="Tiketi ya mgonjwa" close="continueAfterTicket" maxWidth="md">
        @if($ticketVisit)
            <div
                x-data="{
                    paper: (() => { try { return localStorage.getItem('ticketPaper') || '80'; } catch (e) { return '80'; } })(),
                    choose(size) { this.paper = size; try { localStorage.setItem('ticketPaper', size); } catch (e) {} },
                    print() { window.open(@js(route('reception.visits.ticket', $ticketVisit)) + '?paper=' + this.paper, 'visit-ticket', 'width=420,height=640'); },
                }"
                class="space-y-5"
            >
                <div class="rounded-lg border-2 border-dashed border-slate-300 p-5 text-center dark:border-slate-600">
                    <p class="text-xs font-semibold uppercase tracking-wide text-slate-500">Mgonjwa</p>
                    <p class="mt-1 break-words text-3xl font-extrabold tracking-wide text-slate-900 dark:text-slate-100">{{ $ticketVisit->patient?->fullName() }}</p>
                    @if($ticketVisit->currentQueue?->queue_number)<p class="mt-1 text-sm font-semibold text-primary">Namba ya foleni: {{ $ticketVisit->currentQueue->queue_number }}</p>@endif
                    <p class="mt-2 text-sm text-slate-500">{{ $ticketVisit->consultationService?->name }} · {{ $ticketVisit->registered_at?->format('d/m/Y H:i') }}</p>
                    @if((float) ($ticketVisit->invoice?->balance_amount ?? 0) > 0)
                        <p class="mt-1 text-sm font-semibold text-amber-700 dark:text-amber-300">Lipa TSh {{ number_format((float) $ticketVisit->invoice->balance_amount) }}</p>
                    @endif
                </div>

                <div>
                    <p class="text-sm font-medium text-slate-700 dark:text-slate-200">Ukubwa wa karatasi ya printer</p>
                    <div class="mt-2 grid grid-cols-2 gap-3">
                        @foreach(['80' => '80mm', '58' => '58mm'] as $size => $label)
                            <button type="button" x-on:click="choose('{{ $size }}')"
                                :class="paper === '{{ $size }}' ? 'border-primary bg-primary/5 text-primary' : 'border-slate-200 text-slate-700 dark:border-slate-700 dark:text-slate-200'"
                                class="rounded-lg border-2 px-4 py-3 text-sm font-semibold">{{ $label }}</button>
                        @endforeach
                    </div>
                </div>

                <div class="flex flex-col-reverse gap-2 border-t border-slate-200 pt-4 dark:border-slate-700 sm:flex-row sm:justify-between">
                    <x-secondary-button type="button" wire:click="continueAfterTicket">{{ $ticketNextUrl ? 'Endelea kwenye malipo' : 'Funga' }}</x-secondary-button>
                    <x-primary-button type="button" x-on:click="print()"><x-lucide-printer class="h-4 w-4" /> Print tiketi</x-primary-button>
                </div>
            </div>
        @endif
    </x-modal>
</div>
