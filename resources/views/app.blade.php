<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        {{-- The design's plain fetch() POSTs (hand-delivered, scan
             console, phone, storefront, settings) read this token;
             without it they sent an empty X-CSRF-TOKEN and every one
             died 419 in a real browser (tests bypass CSRF). --}}
        <meta name="csrf-token" content="{{ csrf_token() }}">

        @php
            $__brand = [];
            try {
                $__brand = app(\App\Services\PlatformDynamicSettings::class)->section('branding');
            } catch (\Throwable) {
                $__brand = [];
            }
            $__brandName = trim((string) ($__brand['site_name'] ?? '')) ?: config('app.name', 'Scalenow Bd');
            $__favicon = trim((string) ($__brand['favicon_url'] ?? '')) ?: (trim((string) ($__brand['logo_url'] ?? '')) ?: '/images/scalenow-logo.png');
        @endphp
        <title inertia>{{ $__brandName }}</title>
        <link rel="icon" href="{{ $__favicon }}" />

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=figtree:400,500,600&display=swap" rel="stylesheet" />

        <script>
            // Apply the saved theme before first paint (no flash).
            try {
                var savedTheme = localStorage.getItem('skaleup_theme');
                if (savedTheme) document.documentElement.dataset.theme = savedTheme;
            } catch (e) {}
        </script>

        <!-- Scripts -->
        @routes
        @viteReactRefresh
        @vite(['resources/js/app.jsx', "resources/js/Pages/{$page['component']}.jsx"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
