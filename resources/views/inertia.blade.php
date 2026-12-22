<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @php
        // Accent belongs to the company (guests, e.g. the login page, get the default).
        $accentKey = auth()->check() ? (app(\Modules\Company\Services\CurrentCompany::class)->current()?->accent ?: 'emerald') : 'emerald';
    @endphp
    <script>
        (function () {
            var t = null;
            try { t = localStorage.getItem('crud-theme'); } catch (e) {}
            if (!t) t = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
            document.documentElement.setAttribute('data-bs-theme', t);
            var d = document.documentElement, l = 'top', a = @json($accentKey);
            try { l = localStorage.getItem('crud-layout') || l; } catch (e) {}
            d.setAttribute('data-layout', l);
            d.setAttribute('data-accent', a);
        })();
    </script>
    @php $brandLogo = \App\Support\BrandImage::url(\Modules\Settings\Models\AppSetting::get('app_logo')); @endphp
    <link rel="icon" type="image/png" sizes="64x64" href="{{ $brandLogo ?: asset('favicon.png').'?v=2' }}">
    <link rel="shortcut icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=2">
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('apple-touch-icon.png') }}?v=4">
    @if (\Modules\Settings\Models\AppSetting::inspectAllowed())
    {{-- Left out while inspect is blocked: a manifest link is how technology-detect tools spot a PWA (the app is then not installable; push alerts still work). --}}
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}?v=4">
    @endif
    <meta name="application-name" content="Crud Manager">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-title" content="Crud Manager">
    <meta name="theme-color" content="#059669">
    <link href="{{ asset('assets/vendor/ui/ui.css') }}?v=1" rel="stylesheet">
    <link href="{{ asset('assets/vendor/ui/icons.css') }}?v=1" rel="stylesheet">
    <link href="{{ asset('assets/css/app.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/theme.css') }}?v=140433" rel="stylesheet">
    <link href="{{ asset('assets/css/forms.css') }}?v={{ @filemtime(public_path('assets/css/forms.css')) }}" rel="stylesheet">
    @unless (\Modules\Settings\Models\AppSetting::inspectAllowed())
    <script src="{{ asset('assets/js/guard.js') }}?v={{ @filemtime(public_path('assets/js/guard.js')) }}"></script>
    @endunless
    @vite(['resources/js/app.js'])
    @inertiaHead
</head>
<body>
    <div id="boot-loader" role="status" aria-label="Loading">
        <style>
            #boot-loader { position: fixed; inset: 0; z-index: 9999; display: flex; align-items: center; justify-content: center; background: var(--bs-body-bg, #fff); }
            #boot-loader .spinner-border { width: 3rem; height: 3rem; color: var(--bs-primary, #198754); }
        </style>
        <div class="spinner-border"></div>
    </div>
    @inertia
</body>
</html>
