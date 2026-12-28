<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        @include('partials.pwa-head')

        <title>{{ $workspace ? $workspace->displayName().' · ' : '' }}{{ config('app.name', 'Laravel') }}</title>

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        @vite(['resources/css/app.css', 'resources/js/app.js'])
    </head>
    <body class="font-sans antialiased">
        <div class="macho-app-shell min-h-screen {{ $brandColor ? 'macho-branded' : '' }}"
             @if ($brandColor) style="--brand: {{ $brandColor }}; --brand-contrast: {{ $brandContrast }};" @endif
             x-data="consoleShell"
             @keydown.escape.window="close()">
            <a href="#main-content" class="sr-only focus:not-sr-only focus:fixed focus:left-3 focus:top-3 focus:z-[60] focus:rounded-lg focus:bg-white focus:px-4 focus:py-2 focus:text-sm focus:font-bold">Skip to content</a>

            @include('layouts.navigation')

            <div class="macho-content min-w-0 lg:pl-60">
                @isset($header)
                    <header class="macho-page-header">
                        <div class="max-w-7xl mx-auto py-6 px-4 sm:px-6 lg:px-8">
                            {{ $header }}
                        </div>
                    </header>
                @endisset

                <main id="main-content" class="relative">
                    @if (session('password_confirmed'))
                        <div class="mx-auto max-w-7xl px-4 pt-4 sm:px-6 lg:px-8">
                            <p role="status" class="rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800">{{ session('password_confirmed') }}</p>
                        </div>
                    @endif
                    {{ $slot }}
                </main>
            </div>
        </div>
    </body>
</html>
