@props(['title' => config('app.name'), 'login' => false])
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1{{ $login ? ', interactive-widget=resizes-content' : '' }}">
    @if (request()->isSecure())
        <meta http-equiv="Content-Security-Policy" content="upgrade-insecure-requests">
    @endif
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title }} - {{ config('app.name') }}</title>
    <script>
        (function () {
            const stored = localStorage.getItem('theme');
            const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;
            if (stored === 'dark' || (!stored && prefersDark)) document.documentElement.classList.add('dark');
        })();
    </script>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @livewireStyles
</head>
<body class="auth-page min-h-screen bg-app-light text-slate-900 antialiased dark:bg-app-dark dark:text-slate-100">
    <main @class(['flex items-center justify-center px-4', 'login-shell relative min-h-svh py-16 sm:py-20' => $login, 'min-h-screen py-8' => ! $login])>
        @if ($login)
            <button
                id="login-theme"
                type="button"
                aria-label="{{ __('auth.toggle_theme') }}"
                x-data="{ dark: document.documentElement.classList.contains('dark') }"
                x-bind:aria-pressed="dark.toString()"
                x-on:click="dark = document.documentElement.classList.toggle('dark'); localStorage.setItem('theme', dark ? 'dark' : 'light')"
                class="absolute top-4 right-4 grid size-11 place-items-center rounded-full border border-white/40 bg-white/95 text-slate-800 shadow-sm transition hover:bg-teal-50 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-white sm:top-6 sm:right-6 dark:border-slate-600 dark:bg-slate-950/90 dark:text-teal-100 dark:hover:bg-slate-800"
            >
                <x-lucide-moon class="size-[1.125rem] dark:hidden" aria-hidden="true" />
                <x-lucide-sun class="hidden size-[1.125rem] dark:block" aria-hidden="true" />
            </button>
        @endif
        {{ $slot }}
    </main>
    <x-toaster-hub />
    @livewireScripts
</body>
</html>
