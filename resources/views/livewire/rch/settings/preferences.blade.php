<x-card>
    <h2 class="font-semibold">RCH Preferences</h2>
    <p class="mt-2 text-sm text-slate-500">RCH follows facility workflow settings for payment-first routing, emergency overrides, laboratory, pharmacy and appointment handoffs.</p>

    <form wire:submit="save" class="mt-6 space-y-4">
        <label class="flex items-start gap-3 text-sm">
            <x-checkbox wire:model="triageRequired" class="mt-0.5" />
            <span>
                <span class="font-medium">Wagonjwa wa RCH wapite Triage</span>
                <span class="block text-slate-500">Ukizima, mgonjwa wa RCH anaenda moja kwa moja kwenye foleni ya RCH baada ya usajili au malipo, na encounter inaweza kuanza bila triage.</span>
            </span>
        </label>

        <x-primary-button type="submit">Hifadhi</x-primary-button>
    </form>
</x-card>
