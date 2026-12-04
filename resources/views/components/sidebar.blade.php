@php
    $role = auth()->user()?->Role ?? ($previewRole ?? 'Staff');
    $previewParameters = ($previewRole ?? null) === 'Admin' ? ['preview' => 'admin'] : [];
    $dashboardActive = request()->routeIs('dashboard');
    $importsActive = request()->routeIs('imports.*');
    $usersActive = request()->routeIs('users.*');
    $customersActive = request()->routeIs('customers.*');
@endphp

<aside class="sidebar" id="sidebar">

    <div class="sidebar-brand">
        <img class="sidebar-brand-logo"
             src="{{ asset('images/Yazaki.png') }}"
             alt="Yazaki">
    </div>

    <nav class="sidebar-nav" aria-label="Menu utama">
        <p class="sidebar-nav-label">MENU</p>

        <a href="{{ route('dashboard', $previewParameters) }}"
           class="menu-link {{ $dashboardActive ? 'active' : '' }}"
           @if ($dashboardActive) aria-current="page" @endif>
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                <rect x="3" y="3" width="7" height="9" rx="1"/>
                <rect x="14" y="3" width="7" height="5" rx="1"/>
                <rect x="14" y="12" width="7" height="9" rx="1"/>
                <rect x="3" y="16" width="7" height="5" rx="1"/>
            </svg>
            Dashboard
        </a>

        <a href="{{ route('imports.index', $previewParameters) }}"
           class="menu-link {{ $importsActive ? 'active' : '' }}"
           @if ($importsActive) aria-current="page" @endif>
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/>
                <path d="M14 2v6h6M12 18v-7m-3 3 3-3 3 3"/>
            </svg>
            Impor Data
        </a>

        @if ($role === 'Admin')
            <p class="sidebar-nav-label sidebar-section-label">MASTER DATA</p>

            <a href="{{ route('customers.index', $previewParameters) }}"
               class="menu-link {{ $customersActive ? 'active' : '' }}"
               @if ($customersActive) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path d="M3 21h18M5 21V7a2 2 0 0 1 2-2h5v16m0-12h5a2 2 0 0 1 2 2v10M8 9h1m-1 4h1m-1 4h1m6-4h1m-1 4h1"/>
                </svg>
                Customer
            </a>

            <p class="sidebar-nav-label sidebar-section-label">ADMINISTRASI</p>

            <a href="{{ route('users.index', $previewParameters) }}"
               class="menu-link {{ $usersActive ? 'active' : '' }}"
               @if ($usersActive) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m20 0v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>
                </svg>
                Kelola Pengguna
            </a>
        @endif

    </nav>

    <div class="sidebar-logout">
        <a class="logout-link" href="{{ route('login') }}">
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                <path d="M10 4H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h4m6-13 5 5-5 5m5-5H9"/>
            </svg>
            Logout
        </a>
    </div>

</aside>
