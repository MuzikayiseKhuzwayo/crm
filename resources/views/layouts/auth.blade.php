<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title>{{ config('app.name', 'Alchemy') }} — Techfusion Automata</title>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        {{ \Illuminate\Support\Facades\Vite::useBuildDirectory('vendor/laravel-crm')->withEntryPoints(['resources/css/app.css', 'resources/js/app.js']) }}

        <!-- Styles -->
        @livewireStyles

        @include('laravel-crm::layouts.partials.favicon')
    </head>
    <body class="font-sans antialiased bg-base-200">
        <div class="min-h-screen flex flex-col justify-center items-center p-4">
            <div class="mb-6">
                <a href="{{ route('laravel-crm.login') }}" class="inline-flex items-center gap-3 text-2xl font-bold tracking-tight text-base-content">
                    <img src="{{ asset('vendor/laravel-crm/img/alchemy-logo.png') }}" alt="Alchemy" width="40" height="40" class="h-10 w-10 rounded-xl object-contain shrink-0" />
                    <span class="leading-none">
                        <span class="block">Alchemy</span>
                        <span class="block text-[11px] font-medium uppercase tracking-widest text-base-content/60">Techfusion Automata</span>
                    </span>
                </a>
            </div>

            <div class="w-full max-w-md">
                {{ $slot }}
            </div>

            <div class="mt-6 flex items-center gap-3 text-sm text-base-content/50">
                <span>&copy; {{ date('Y') }} Techfusion Automata · Alchemy</span>
                <x-mary-theme-toggle class="btn btn-ghost btn-xs" />
            </div>
        </div>

        <x-mary-toast />
        @livewireScripts
    </body>
</html>


