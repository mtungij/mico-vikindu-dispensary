{{-- Billing-only number-only registration: no patient details, one click, cash, OPD, consultation paid first. --}}
<form wire:submit="quickSave" class="space-y-5">
    @if($errors->any())
        <div role="alert" class="rounded-md border border-red-200 bg-red-50 p-4 text-sm text-red-800 dark:border-red-900 dark:bg-red-950/40 dark:text-red-200">
            <p class="font-semibold">Tafadhali rekebisha taarifa zifuatazo.</p>
            <ul class="mt-2 list-disc space-y-1 pl-5">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
        </div>
    @endif

    <p class="text-sm text-slate-500 dark:text-slate-400">Mgonjwa atapewa namba ya leo (mf. <span class="font-semibold">{{ now()->format('dm') }}-047</span>) na ataitwa kwa namba hiyo. Hakuna taarifa binafsi zinazohitajika.</p>

    @if($quickChargesConsultation)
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
            <span wire:loading.remove wire:target="quickSave" class="inline-flex items-center gap-2"><x-lucide-ticket class="h-4 w-4" /> Sajili na toa namba</span>
            <span wire:loading wire:target="quickSave">Inasajili...</span>
        </x-primary-button>
    </div>
</form>
