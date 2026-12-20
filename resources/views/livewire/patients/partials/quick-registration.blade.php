{{-- Billing-only quick registration: patient name only, cash, OPD, consultation paid first. --}}
<form wire:submit="quickSave" class="space-y-5">
    @if($errors->any())
        <div role="alert" class="rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200">
            <p class="font-semibold">Tafadhali rekebisha taarifa zifuatazo.</p>
            <ul class="mt-2 list-disc space-y-1 pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <div>
        <x-input-label for="quick-name" value="Jina la mgonjwa" />
        <x-text-input id="quick-name" wire:model="quickName" placeholder="Mf. Asha Juma" autocomplete="off" autofocus class="mt-1 w-full text-base" />
        <x-input-error :messages="$errors->get('quickName')" class="mt-1" />
        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Jina tu linatosha. Mgonjwa ataitwa kwa jina hili na namba ya foleni.</p>
    </div>

    @php
        $chosenProcedures = $directProcedures->whereIn('id', array_map('intval', $quickProcedureIds));
        $procedureQty = fn ($id) => max(1, (int) ($quickProcedureQty[$id] ?? 1));
        $chosenTotal = $chosenProcedures->sum(fn ($procedure) => $procedure->cash_price * $procedureQty($procedure->id));
    @endphp
    @if($directProcedures->isNotEmpty())
    <div>
        <x-input-label value="Procedure bila kwenda OPD (hiari)" />
        <div class="mt-1 max-h-56 space-y-1 overflow-y-auto rounded-md border border-slate-200 p-2 dark:border-slate-700">
            @foreach($directProcedures as $procedure)
                <label wire:key="direct-procedure-{{ $procedure->id }}" class="flex cursor-pointer items-center justify-between gap-3 rounded px-2 py-1.5 text-sm hover:bg-slate-50 dark:hover:bg-slate-800">
                    <span class="flex min-w-0 items-center gap-2">
                        <x-checkbox wire:model.live="quickProcedureIds" value="{{ $procedure->id }}" />
                        <span class="truncate">{{ $procedure->name }}</span>
                    </span>
                    <span class="flex shrink-0 items-center gap-2">
                        @if(in_array((string) $procedure->id, array_map('strval', $quickProcedureIds), true))
                            <span class="text-xs text-slate-500">Idadi</span>
                            <input type="number" min="1" max="500" wire:model.live.debounce.300ms="quickProcedureQty.{{ $procedure->id }}" placeholder="1"
                                x-on:click.stop class="w-16 rounded-md border border-slate-300 px-2 py-1 text-sm dark:border-slate-700 dark:bg-slate-900" aria-label="Idadi ya {{ $procedure->name }}">
                        @endif
                        <span class="text-xs text-slate-500">TSh {{ number_format($procedure->cash_price, 0) }}</span>
                    </span>
                </label>
            @endforeach
        </div>
        <x-input-error :messages="$errors->get('quickProcedureIds')" class="mt-1" />
        <x-input-error :messages="$errors->get('quickProcedureQty')" class="mt-1" />
        <p class="mt-1 text-xs text-slate-500 dark:text-slate-400">Wagonjwa wengi wa huduma moja (mf. kubembesha): weka idadi yao, jina si lazima. Malipo yanapokelewa kwa jumla na kila mgonjwa anapata risiti yake.</p>
    </div>
    @endif

    @if($chosenProcedures->isNotEmpty())
    <div class="rounded-md bg-slate-50 p-4 text-sm dark:bg-slate-800">
        <p class="text-slate-500">Kiasi cha kulipa sasa (cash)</p>
        @foreach($chosenProcedures as $procedure)
            <p class="flex justify-between gap-3 text-slate-600 dark:text-slate-300"><span>{{ $procedure->name }} × {{ $procedureQty($procedure->id) }}</span><span>TSh {{ number_format($procedure->cash_price * $procedureQty($procedure->id)) }}</span></p>
        @endforeach
        <p class="text-lg font-semibold">TSh {{ number_format($chosenTotal, 2) }}</p>
        <p class="mt-1 text-slate-600 dark:text-slate-300">Mgonjwa analipia procedure hapa Reception, hapiti OPD.</p>
    </div>
    @elseif($quickChargesConsultation)
    <div>
        <x-input-label value="Huduma (OPD)" />
        <x-select-input wire:model.live="visit.consultation_service_id" class="mt-1 w-full">
            <option value="">Chagua huduma</option>
            @foreach($services as $service)<option value="{{ $service->id }}">{{ $service->name }}</option>@endforeach
        </x-select-input>
        <x-input-error :messages="$errors->get('visit.consultation_service_id')" />
    </div>

    <div class="rounded-md bg-slate-50 p-4 text-sm dark:bg-slate-800">
        <p class="text-slate-500">Kiasi cha kulipa sasa (cash)</p>
        <p class="text-lg font-semibold">TSh {{ number_format($chargePreview['patient_amount'] ?? 0, 2) }}</p>
        @foreach(($chargePreview['blocking_errors'] ?? []) as $error)<p class="mt-1 text-red-700 dark:text-red-300">{{ $error }}</p>@endforeach
    </div>
    @else
        <p class="rounded-md bg-slate-50 p-4 text-sm text-slate-600 dark:bg-slate-800 dark:text-slate-300">Kituo hakitozi consultation: mgonjwa anaenda moja kwa moja kwenye foleni ya OPD.</p>
    @endif

    <div class="flex justify-end border-t border-slate-200 pt-4 dark:border-slate-700">
        <x-primary-button wire:loading.attr="disabled" wire:target="quickSave" class="w-full justify-center sm:w-auto">
            <span wire:loading.remove wire:target="quickSave" class="inline-flex items-center gap-2"><x-lucide-ticket class="h-4 w-4" /> Sajili na toa tiketi</span>
            <span wire:loading wire:target="quickSave">Inasajili...</span>
        </x-primary-button>
    </div>
</form>
