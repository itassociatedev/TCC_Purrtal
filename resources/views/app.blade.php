<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title inertia>{{ config('app.name', 'The Cat Clinic Purrtal') }}</title>
        <link rel="icon" href="{{ asset('favicon.png') }}" type="image/x-icon">
        <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
        <meta name="theme-color" content="#ffffff">
        <link rel="apple-touch-icon" href="{{ asset('icons/pwa-192.png') }}">

        {{-- Seen while the site's code is still on its way. It hides by itself once the page is in #app. --}}
        <style>
            #page-opening { position: fixed; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 14px; background: #f7f8fc; color: #4b5563; font: 500 14px/1.4 ui-sans-serif, system-ui, sans-serif; pointer-events: none; }
            .dark #page-opening { background: #111827; color: #d1d5db; }
            #app:not(:empty) ~ #page-opening { display: none; }
            #page-opening i { width: 160px; height: 4px; border-radius: 4px; overflow: hidden; background: #8883; }
            #page-opening i::after { content: ''; display: block; width: 40%; height: 100%; border-radius: 4px; background: #6366f1; animation: page-opening 1.2s ease-in-out infinite alternate; }
            #page-opening small { font-size: 13px; opacity: 0; animation: page-opening-slow .3s 8s forwards; }
            @keyframes page-opening { to { transform: translateX(150%); } }
            @keyframes page-opening-slow { to { opacity: 1; } }
            @media (prefers-reduced-motion: reduce) { #page-opening i::after { animation: none; } }
            @media print { #page-opening { display: none; } }
        </style>
        <script>
            // The chosen theme before the first paint (Utils/displayPreferences.mjs keeps it from here).
            try {
                const theme = JSON.parse(localStorage.getItem('tcc-display-preferences') || '{}')?.theme ?? 'system';
                document.documentElement.classList.toggle('dark', ['dark', 'gray'].includes(theme) || (theme === 'system' && matchMedia('(prefers-color-scheme: dark)').matches));
            } catch {}
        </script>

        <!-- Scripts -->
        {{-- Whoever scans a sticker without a login uses none of the site's addresses, so they are not told what they are. --}}
        @unless ($page['component'] === 'PublicAssetImage' && auth()->guest())
            @routes
        @endunless
        @viteReactRefresh
        @vite(['resources/js/app.jsx', "resources/js/Pages/{$page['component']}.jsx"])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
        <div id="page-opening" role="status"><i></i>Opening the page…<small>Still loading. The connection is slow.</small></div>
    </body>
</html>
