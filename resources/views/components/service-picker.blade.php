@props([
    'services',
    'selected' => null,
    'search' => '',
    'searchModel',
    'select',
    'clear',
    'errorKey',
    'label' => 'Huduma',
    'placeholder' => 'Andika jina kutafuta...',
    'empty' => 'Hakuna huduma inayolingana',
])

{{-- Searchable service picker. Each service may carry a `price_label`
     attribute and a `price_ready` flag set by the host component. --}}
<div {{ $attributes }} wire:key="service-picker-{{ $searchModel }}">
    @if ($label)
        <label class="mb-1 block text-sm font-medium">{{ $label }}</label>
    @endif
    @if ($selected)
        <div class="flex items-center justify-between gap-3 rounded-md border border-primary/40 bg-primary/5 px-3 py-2 text-sm dark:bg-primary/10">
            <div class="min-w-0">
                <p class="truncate font-semibold">{{ $selected->name }}</p>
                @if ($selected->price_label)
                    <p class="text-xs {{ ($selected->price_ready ?? true) ? 'text-slate-500' : 'text-rose-600' }}">{{ $selected->price_label }}</p>
                @endif
            </div>
            <button type="button" wire:click="{{ $clear }}" class="shrink-0 rounded-md border border-slate-300 px-3 py-1 text-xs font-semibold hover:bg-white dark:border-slate-700 dark:hover:bg-slate-800">Badilisha</button>
        </div>
    @else
        <div class="relative" x-data="{
                open: false,
                active: -1,
                options() { return [...this.$refs.list.querySelectorAll('button')] },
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
            <x-text-input type="search" autocomplete="off" wire:model.live.debounce.250ms="{{ $searchModel }}" placeholder="{{ $placeholder }}"
                x-on:focus="open = true" x-on:input="open = true; active = -1"
                x-on:keydown.arrow-down.prevent="move(1)" x-on:keydown.arrow-up.prevent="move(-1)"
                x-on:keydown.enter.prevent="choose()" x-on:keydown.escape="open = false" />
            <div x-ref="list" x-show="open" x-cloak class="absolute z-30 mt-1 max-h-72 w-full overflow-y-auto rounded-md border border-slate-200 bg-white py-1 shadow-lg dark:border-slate-700 dark:bg-slate-900">
                @forelse ($services as $service)
                    <button type="button" wire:key="{{ $searchModel }}-option-{{ $service->id }}" wire:click="{{ $select }}({{ $service->id }})" x-on:click="open = false"
                        x-bind:class="options().indexOf($el) === active ? 'bg-primary/10' : ''"
                        class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-slate-100 dark:hover:bg-slate-800">
                        <span class="min-w-0 truncate">{{ $service->name }}</span>
                        @if ($service->price_label)
                            <span class="shrink-0 text-xs {{ ($service->price_ready ?? true) ? 'text-slate-500' : 'text-rose-600' }}">{{ $service->price_label }}</span>
                        @endif
                    </button>
                @empty
                    <p class="px-3 py-2 text-sm text-slate-500">{{ $empty }}{{ $search !== '' ? ' na "'.$search.'"' : '' }}.</p>
                @endforelse
            </div>
        </div>
    @endif
    <x-input-error :messages="$errors->get($errorKey)" class="mt-1" />
</div>
