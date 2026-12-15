<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>@yield('code') @yield('title') &mdash; {{ config('app.name') }}</title>
    @php
        // Error pages must never fail themselves (e.g. DB down on a 500), so every lookup is guarded.
        $accentKey = 'emerald';
        $brandLogo = null;
        try {
            if (auth()->check()) {
                $accentKey = app(\Modules\Company\Services\CurrentCompany::class)->current()?->accent ?: 'emerald';
            }
        } catch (\Throwable $e) {}
        try {
            $brandLogo = \App\Support\BrandImage::url(\Modules\Settings\Models\AppSetting::get('app_logo'));
        } catch (\Throwable $e) {}
        $brandLogo = $brandLogo ?: asset('assets/img/synccare-icon-64.png');
    @endphp
    <script>
        (function () {
            var t = null;
            try { t = localStorage.getItem('erply-theme'); } catch (e) {}
            if (!t) t = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light';
            var d = document.documentElement, l = 'top';
            try { l = localStorage.getItem('erply-layout') || l; } catch (e) {}
            d.setAttribute('data-bs-theme', t);
            d.setAttribute('data-layout', l);
            d.setAttribute('data-accent', @json($accentKey));
        })();
    </script>
    <link rel="icon" type="image/png" sizes="64x64" href="{{ $brandLogo }}">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="{{ asset('assets/css/app.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/css/theme.css') }}" rel="stylesheet">
    <style>
        body { background: var(--bs-tertiary-bg); -webkit-font-smoothing: antialiased; }
        .err-card { max-width: 520px; width: 100%; background: var(--bs-body-bg); color: var(--bs-body-color);
            border: 1px solid var(--bs-border-color); border-radius: 14px; box-shadow: 0 6px 24px rgb(0 0 0 / .08); overflow: hidden; }
        .err-bar { height: 5px; background: linear-gradient(90deg, var(--accent), var(--accent-2)); }
        .err-body { padding: 2rem 1.75rem; }
        .err-icon { width: 56px; height: 56px; border-radius: 50%; display: grid; place-items: center; font-size: 1.6rem;
            color: var(--accent-dark); background: rgba(var(--accent-rgb), .12); margin: 0 auto 1rem; }
        .err-code { font-size: 5rem; font-weight: 800; line-height: 1; letter-spacing: -.03em;
            background: linear-gradient(135deg, var(--accent), var(--accent-2)); -webkit-background-clip: text; background-clip: text; color: transparent; }
        .err-title { font-size: 1.4rem; font-weight: 700; color: var(--bs-emphasis-color); }
        .err-msg { color: var(--bs-secondary-color); }
        .err-detail { font-size: .8rem; text-align: left; word-break: break-word; }
    </style>
</head>
<body>
    <div class="min-vh-100 d-flex align-items-center justify-content-center p-3">
        <div class="err-card text-center">
            <div class="err-bar"></div>
            <div class="err-body">
                <img src="{{ $brandLogo }}" alt="{{ config('app.name') }}" height="30" class="mb-3">
                <div class="err-icon"><i class="bi @yield('icon', 'bi-exclamation-triangle')"></i></div>
                <div class="err-code">@yield('code')</div>
                <h1 class="err-title mt-2 mb-2">@yield('title')</h1>
                <p class="err-msg mb-3">@yield('message')</p>
                @hasSection('detail')
                    <div class="alert alert-secondary err-detail py-2">@yield('detail')</div>
                @endif
                <div class="d-flex flex-wrap justify-content-center gap-2">
                    @hasSection('actions')
                        @yield('actions')
                    @else
                        <a href="{{ url('/') }}" class="btn btn-primary px-4"><i class="bi bi-house"></i> Back to Dashboard</a>
                        <button type="button" class="btn btn-outline-primary" onclick="history.length > 1 ? history.back() : location.assign('{{ url('/') }}')"><i class="bi bi-arrow-left"></i> Go back</button>
                    @endif
                </div>
            </div>
        </div>
    </div>
</body>
</html>
