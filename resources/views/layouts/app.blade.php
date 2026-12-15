<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <link rel="icon" type="image/png" sizes="64x64" href="{{ asset('favicon.png') }}?v=2">
    <link rel="shortcut icon" type="image/x-icon" href="{{ asset('favicon.ico') }}?v=2">
    <link rel="apple-touch-icon" href="{{ asset('apple-touch-icon.png') }}?v=2">
    <title>@yield('title', 'ERPLY Integration') &mdash; ERPLY Integration</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.css" rel="stylesheet">
    <link href="{{ asset('assets/css/app.css') }}" rel="stylesheet">
    @stack('styles')
</head>
<body>

<aside class="sidebar" id="sidebar">
    <div class="sidebar-brand">
        <div class="sidebar-brand-icon"><i class="bi bi-arrow-left-right"></i></div>
        <div class="sidebar-brand-text">
            <span class="sidebar-brand-name">ERPLY Integration</span>
            <span class="sidebar-brand-sub">Integration Suite</span>
        </div>
        <button class="sidebar-collapse-btn d-none d-lg-block" id="sidebarCollapseBtn" aria-label="Toggle sidebar" title="Collapse sidebar">
            <i class="bi bi-chevron-left"></i>
        </button>
        <button class="sidebar-close d-lg-none" id="sidebarClose" aria-label="Close menu">
            <i class="bi bi-x-lg"></i>
        </button>
    </div>

    <div class="px-3 pb-2">
        @if ($activeMode === 'live')
            <span class="badge bg-success w-100 py-1" style="font-size:.75rem;letter-spacing:.05em;">&#9679; LIVE MODE</span>
        @else
            <span class="badge bg-warning text-dark w-100 py-1" style="font-size:.75rem;letter-spacing:.05em;">&#9675; DEMO MODE</span>
        @endif
    </div>

    <nav class="sidebar-nav">
        @foreach ($navSections as $sectionName => $sectionItems)
            <div class="sidebar-section">
                <div class="sidebar-section-header">
                    <span class="sidebar-section-label">{{ $sectionName }}</span>
                    <button class="sidebar-section-toggle" aria-label="Toggle section">
                        <i class="bi bi-chevron-down"></i>
                    </button>
                </div>
                <div class="sidebar-section-content">
                    @foreach ($sectionItems as $item)
                        @php $active = (($currentPage ?? '') === $item->menu_key) ? 'active' : ''; @endphp
                            <a href="{{ url($item->route) }}" class="sidebar-link {{ $active }}" data-tooltip="{{ $item->label }}">
                                <i class="bi bi-{{ $item->icon }}"></i>
                                <span>{{ $item->label }}</span>
                            </a>
                    @endforeach
                </div>
            </div>
        @endforeach
    </nav>

    @auth
        <div class="sidebar-user">
            <div class="sidebar-user-info">
                <div class="sidebar-avatar">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</div>
                <div class="sidebar-user-meta">
                    <div class="sidebar-user-name">{{ auth()->user()->name }}</div>
                    <div class="sidebar-user-role">{{ auth()->user()->roleLabel() }}</div>
                </div>
            </div>
            <div class="sidebar-user-actions">
                <a href="{{ url('/profile') }}" class="sidebar-icon-btn" title="My Profile">
                    <i class="bi bi-person-gear"></i>
                </a>
                <form method="POST" action="{{ url('/logout') }}" class="d-inline">
                    @csrf
                    <button type="submit" class="sidebar-icon-btn sidebar-logout-btn" title="Sign Out">
                        <i class="bi bi-box-arrow-right"></i>
                    </button>
                </form>
            </div>
        </div>
    @endauth
</aside>

<div class="sidebar-overlay" id="sidebarOverlay"></div>

<div class="main-wrapper">
    <header class="topbar">
        <div class="topbar-left">
            <button class="topbar-toggle d-lg-none" id="sidebarToggle" aria-label="Open menu">
                <i class="bi bi-list"></i>
            </button>
            <button class="topbar-expand-btn d-none" id="sidebarExpandBtn" aria-label="Expand sidebar" title="Expand sidebar">
                <i class="bi bi-chevron-right"></i>
            </button>
            <div class="topbar-breadcrumb">
                <span class="topbar-title">@yield('title', 'Dashboard')</span>
            </div>
        </div>
        <div class="topbar-right">
            @auth
                <div class="dropdown">
                    <button class="topbar-user-btn" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                        <div class="topbar-avatar">{{ strtoupper(substr(auth()->user()->name, 0, 1)) }}</div>
                        <i class="bi bi-chevron-down topbar-chevron"></i>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end topbar-dropdown">
                        <li>
                            <div class="topbar-dropdown-header">
                                <div class="fw-semibold">{{ auth()->user()->name }}</div>
                                <div class="text-muted small">{{ auth()->user()->email }}</div>
                            </div>
                        </li>
                        <li><hr class="dropdown-divider my-1"></li>
                        <li>
                            <a class="dropdown-item" href="{{ url('/profile') }}">
                                <i class="bi bi-person-gear me-2 text-muted"></i> My Profile
                            </a>
                        </li>
                        @if (Gate::allows('menu-read', 'settings'))
                            <li>
                                <a class="dropdown-item" href="{{ url('/settings') }}">
                                    <i class="bi bi-gear me-2 text-muted"></i> Settings
                                </a>
                            </li>
                        @endif
                        <li><hr class="dropdown-divider my-1"></li>
                        <li>
                            <form method="POST" action="{{ url('/logout') }}">
                                @csrf
                                <button type="submit" class="dropdown-item text-danger">
                                    <i class="bi bi-box-arrow-right me-2"></i> Sign Out
                                </button>
                            </form>
                        </li>
                    </ul>
                </div>
            @endauth
        </div>
    </header>

    @if (session('flash_message'))
        <div class="flash-container">
            <div class="alert alert-{{ session('flash_type', 'info') }} alert-dismissible fade show mb-0 rounded-3">
                {{ session('flash_message') }}
                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
            </div>
        </div>
    @endif

    <main class="page-content">
        @yield('content')
    </main>

    <footer class="page-footer">
        <span>ERPLY Integration &copy; {{ date('Y') }} RetailCare Australia</span>
        <span class="footer-version">{{ \Modules\Settings\Models\AppSetting::version() }}</span>
    </footer>
</div>

<!-- Scroll to Top Button -->
<button class="scroll-to-top" id="scrollToTop" aria-label="Scroll to top">
    <i class="bi bi-arrow-up"></i>
</button>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="{{ asset('assets/js/app.js') }}"></script>
<script>
(function () {
    var sidebar  = document.getElementById('sidebar');
    var overlay  = document.getElementById('sidebarOverlay');
    var toggle   = document.getElementById('sidebarToggle');
    var closeBtn = document.getElementById('sidebarClose');

    function openSidebar()  { sidebar.classList.add('open'); overlay.classList.add('show'); document.body.classList.add('sidebar-open'); }
    function closeSidebar() { sidebar.classList.remove('open'); overlay.classList.remove('show'); document.body.classList.remove('sidebar-open'); }

    if (toggle)   toggle.addEventListener('click',  openSidebar);
    if (closeBtn) closeBtn.addEventListener('click', closeSidebar);
    if (overlay)  overlay.addEventListener('click',  closeSidebar);
})();
</script>
@stack('scripts')
</body>
</html>
