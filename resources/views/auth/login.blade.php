<x-layouts.auth :title="__('auth.sign_in')" :login="true">
    @php
        $facility = app(\App\Services\FacilityContext::class)->current();
        $logo = app(\App\Services\FacilityLogo::class)->image($facility);
    @endphp

    <section aria-labelledby="login-heading" class="m-auto w-full max-w-[29rem] rounded-3xl border border-white/80 bg-white/95 px-5 py-7 shadow-2xl shadow-slate-950/30 sm:px-10 sm:py-9 dark:border-slate-700 dark:bg-slate-950/95">
        <header class="text-center">
            <div
                x-data="{ loaded: false }"
                @class([
                    'relative mx-auto grid h-[4.5rem] place-items-center rounded-2xl border border-teal-100 bg-teal-50 text-teal-800 dark:border-teal-900/70 dark:bg-teal-950/60 dark:text-teal-300',
                    'w-32' => $logo && $logo['width'] > $logo['height'] * 1.5,
                    'w-[4.5rem]' => ! $logo || $logo['width'] <= $logo['height'] * 1.5,
                ])
            >
                <x-lucide-heart-pulse id="login-logo-fallback" x-show="!loaded" class="size-8" aria-hidden="true" />
                @if ($logo)
                    <img
                        src="{{ route('facility.logo') }}"
                        alt=""
                        width="{{ $logo['width'] }}"
                        height="{{ $logo['height'] }}"
                        class="absolute inset-0 m-auto h-16 w-[calc(100%-0.5rem)] rounded-xl bg-white object-contain p-1.5"
                        x-cloak
                        x-show="loaded"
                        x-init="loaded = $el.complete && $el.naturalWidth > 0"
                        x-on:load="loaded = true"
                        x-on:error="loaded = false"
                    >
                @endif
            </div>
            <h1 id="login-heading" class="mt-4 text-[1.625rem] leading-tight font-semibold tracking-tight text-balance wrap-anywhere text-slate-950 sm:text-[1.875rem] dark:text-white">
                {{ $facility?->name ?? config('app.name') }}
            </h1>
            <p class="mt-2 text-sm text-slate-600 dark:text-slate-300">{{ __('auth.sign_in_subtitle') }}</p>
        </header>

        @if (session('status'))
            <div role="status" class="mt-5 rounded-xl bg-emerald-50 p-3 text-sm text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200">{{ session('status') }}</div>
        @endif

        <form
            method="POST"
            action="{{ route('login') }}"
            class="mt-6 space-y-4"
            x-data="{ showPassword: false, submitting: false }"
            x-on:submit="if (submitting) $event.preventDefault(); else submitting = true"
            x-on:pageshow.window="submitting = false"
            x-bind:aria-busy="submitting.toString()"
        >
            @csrf

            <div>
                <x-input-label for="email" :value="__('auth.email')" />
                <div class="relative mt-1.5">
                    <x-lucide-mail class="pointer-events-none absolute inset-y-0 left-3.5 my-auto size-[1.125rem] text-slate-500 dark:text-slate-400" aria-hidden="true" />
                    <x-text-input
                        id="email" name="email" type="email" :value="old('email')" required autocomplete="username"
                        spellcheck="false" autocapitalize="none"
                        :aria-invalid="$errors->has('email') ? 'true' : 'false'"
                        :aria-describedby="$errors->has('email') ? 'login-email-error' : null"
                        class="min-h-12 rounded-xl pl-11 text-base sm:text-sm"
                    />
                </div>
                <x-input-error id="login-email-error" role="alert" :messages="$errors->get('email')" class="text-red-700 dark:text-red-300" />
            </div>

            <div>
                <x-input-label for="password" :value="__('auth.password_label')" />
                <div class="relative mt-1.5">
                    <x-lucide-lock-keyhole class="pointer-events-none absolute inset-y-0 left-3.5 my-auto size-[1.125rem] text-slate-500 dark:text-slate-400" aria-hidden="true" />
                    <x-text-input
                        id="password" name="password" type="password" x-bind:type="showPassword ? 'text' : 'password'" required autocomplete="current-password"
                        :aria-invalid="$errors->has('password') ? 'true' : 'false'"
                        :aria-describedby="$errors->has('password') ? 'login-password-error' : null"
                        class="min-h-12 rounded-xl pr-12 pl-11 text-base sm:text-sm"
                    />
                    <button
                        type="button"
                        aria-controls="password"
                        aria-label="{{ __('auth.show_password') }}"
                        x-bind:aria-pressed="showPassword.toString()"
                        x-on:click="showPassword = !showPassword"
                        class="absolute inset-y-0 right-0 grid w-12 place-items-center rounded-r-xl text-slate-600 hover:text-teal-800 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-teal-600 dark:text-slate-300 dark:hover:text-teal-300"
                    >
                        <x-lucide-eye x-show="!showPassword" class="size-[1.125rem]" aria-hidden="true" />
                        <x-lucide-eye-off x-show="showPassword" x-cloak class="size-[1.125rem]" aria-hidden="true" />
                    </button>
                </div>
                <x-input-error id="login-password-error" role="alert" :messages="$errors->get('password')" class="text-red-700 dark:text-red-300" />
            </div>

            <div class="flex flex-wrap items-center justify-between gap-x-3 gap-y-0.5 text-sm">
                <label class="inline-flex min-h-10 cursor-pointer items-center gap-2 text-slate-700 dark:text-slate-200">
                    <x-checkbox name="remember" value="1" :checked="old('remember')" class="size-4 accent-primary" />
                    <span>{{ __('auth.remember_me') }}</span>
                </label>
                <a href="{{ route('password.request') }}" class="inline-flex min-h-10 items-center rounded-sm font-semibold text-teal-800 underline-offset-4 hover:underline focus-visible:outline-2 focus-visible:outline-teal-600 dark:text-teal-300">
                    {{ __('auth.forgot_password') }}
                </a>
            </div>

            <x-primary-button x-bind:disabled="submitting" class="min-h-12 w-full rounded-xl shadow-md shadow-teal-950/15 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-teal-600">
                <x-lucide-log-in x-show="!submitting" class="size-4" aria-hidden="true" />
                <x-lucide-loader-circle x-show="submitting" x-cloak class="size-4 motion-safe:animate-spin" aria-hidden="true" />
                <span x-show="!submitting">{{ __('auth.sign_in') }}</span>
                <span x-show="submitting" x-cloak role="status">{{ __('auth.signing_in') }}</span>
            </x-primary-button>
        </form>
    </section>
</x-layouts.auth>
