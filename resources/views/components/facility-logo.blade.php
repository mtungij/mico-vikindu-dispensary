@props(['facility' => null, 'class' => 'h-10 w-10'])
@php
    // The current facility's logo goes through the facility-logo route, which works
    // without the public/storage link; a missing file falls back to the icon.
    $logoUrl = null;
    if ($facility?->logo_path) {
        if ($facility->id === currentFacility()?->id) {
            $logoUrl = app(\App\Services\FacilityLogo::class)->image($facility)
                ? route('facility.logo', ['v' => $facility->updated_at?->timestamp])
                : null;
        } else {
            $logoUrl = asset('storage/'.$facility->logo_path);
        }
    }
@endphp
@if ($logoUrl)
    <img src="{{ $logoUrl }}" alt="{{ $facility->name }}" {{ $attributes->merge(['class' => $class.' rounded-lg object-contain bg-white']) }}>
@else
    <div {{ $attributes->merge(['class' => $class.' flex items-center justify-center rounded-lg bg-primary text-white']) }}>
        <x-lucide-building-2 class="h-5 w-5" />
    </div>
@endif
