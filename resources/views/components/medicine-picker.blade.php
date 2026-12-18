@props([
    'medicines',
    'selected' => null,
    'search' => '',
    'errorKey' => 'prescriptionItemForm.medicine_id',
    'label' => 'Dawa',
])

{{-- Searchable medicine picker. The host Livewire component provides
     $medicineSearch, selectMedicine(int $id) and clearMedicine(). --}}
<div {{ $attributes->merge(['class' => 'md:col-span-2']) }} wire:key="medicine-picker">
    <label class="mb-1 block text-sm font-medium">{{ $label }}</label>
    @if ($selected)
        <div class="flex items-center justify-between gap-3 rounded-md border border-primary/40 bg-primary/5 px-3 py-2 text-sm dark:bg-primary/10">
            <div class="min-w-0">
                <p class="truncate font-semibold">{{ $selected->name }} {{ $selected->strength ? '· '.$selected->strength : '' }}</p>
                <p class="text-xs text-slate-500">{{ collect([$selected->dosageForm?->name, $selected->billing_readiness['label'] ?? null])->filter()->join(' — ') }}</p>
            </div>
            <button type="button" wire:click="clearMedicine" class="shrink-0 rounded-md border border-slate-300 px-3 py-1 text-xs font-semibold hover:bg-white dark:border-slate-700 dark:hover:bg-slate-800">Badilisha</button>
        </div>
    @else
        <div class="relative" x-data="{
                open: false,
                active: -1,
                options() { return [...this.$refs.list.querySelectorAll('button:not([disabled])')] },
                move(step) {
                    const items = this.options();
                    if (! items.length) return;
                    this.open = true;
                    this.active = (this.active + step + items.length) % items.length;
                    items[this.active].scrollIntoView({ block: 'nearest' });
                },
                choose() {
                    const items = this.options();
                    const item = items[this.active] ?? (items.length === 1 ? items[0] : null);
                    if (item) item.click();
                },
            }" x-on:click.outside="open = false">
            <x-text-input type="search" autocomplete="off" wire:model.live.debounce.250ms="medicineSearch" placeholder="Andika jina la dawa kutafuta..."
                x-on:focus="open = true" x-on:input="open = true; active = -1"
                x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
                x-on:keydown.enter.prevent="choose()" x-on:keydown.escape="open = false" />
            <div x-ref="list" x-show="open" x-cloak class="absolute z-30 mt-1 max-h-72 w-full overflow-y-auto rounded-md border border-slate-200 bg-white py-1 shadow-lg dark:border-slate-700 dark:bg-slate-900">
                @forelse ($medicines as $medicine)
                    @php($ready = $medicine->billing_readiness['ready'] ?? true)
                    <button type="button" wire:key="medicine-option-{{ $medicine->id }}" wire:click="selectMedicine({{ $medicine->id }})" x-on:click="open = false" @disabled(! $ready)
                        x-bind:class="options().indexOf($el) === active ? 'bg-primary/10' : ''"
                        class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-slate-100 disabled:cursor-not-allowed disabled:opacity-50 dark:hover:bg-slate-800">
                        <span class="min-w-0 truncate">{{ $medicine->name }} {{ $medicine->strength ? '· '.$medicine->strength : '' }}</span>
                        @isset($medicine->billing_readiness['label'])
                            <span class="shrink-0 text-xs {{ $ready ? 'text-slate-500' : 'text-rose-600' }}">{{ $medicine->billing_readiness['label'] }}</span>
                        @endisset
                    </button>
                @empty
                    <p class="px-3 py-2 text-sm text-slate-500">Hakuna dawa inayolingana na "{{ $search }}".</p>
                @endforelse
            </div>
        </div>
    @endif
    <x-input-error :messages="$errors->get($errorKey)" class="mt-1" />
</div>
