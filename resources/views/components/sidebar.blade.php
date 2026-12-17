@use('App\Enums\Permission')

@php
    $dashboardActive = request()->routeIs('dashboard');
    $importsActive = request()->routeIs('imports.*');
    $usersActive = request()->routeIs('users.*');
    $activityActive = request()->routeIs('activity-logs.*');
    $carmakersActive = request()->routeIs('carmakers.*');
    $masterCvActive = request()->routeIs('master-cv.*');
@endphp

<aside class="sidebar" id="sidebar">

    <div class="sidebar-brand">
        <img class="sidebar-brand-logo"
             src="{{ asset('images/Yazaki.png') }}"
             alt="Yazaki">
    </div>

    <nav class="sidebar-nav" aria-label="Menu utama">
        @canany([Permission::ViewDashboard->value, Permission::ImportOrders->value])
            <p class="sidebar-nav-label">MENU</p>
        @endcanany

        @can(Permission::ViewDashboard->value)
        <a href="{{ route('dashboard') }}"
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
        @endcan

        @can(Permission::ImportOrders->value)
        <a href="{{ route('imports.index') }}"
           class="menu-link {{ $importsActive ? 'active' : '' }}"
           @if ($importsActive) aria-current="page" @endif>
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8Z"/>
                <path d="M14 2v6h6M12 18v-7m-3 3 3-3 3 3"/>
            </svg>
            Impor Data
        </a>
        @endcan

        @canany([Permission::ManageCarMakers->value, Permission::ViewMasterCv->value])
            <p class="sidebar-nav-label sidebar-section-label">MASTER DATA</p>
        @endcanany

        @can(Permission::ManageCarMakers->value)
            <a href="{{ route('carmakers.index') }}"
               class="menu-link {{ $carmakersActive ? 'active' : '' }}"
               @if ($carmakersActive) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <path d="M3 21h18M5 21V7a2 2 0 0 1 2-2h5v16m0-12h5a2 2 0 0 1 2 2v10M8 9h1m-1 4h1m-1 4h1m6-4h1m-1 4h1"/>
                </svg>
                Master CarMaker
            </a>
        @endcan

        @can(Permission::ViewMasterCv->value)
        <a href="{{ route('master-cv.index') }}"
           class="menu-link {{ $masterCvActive ? 'active' : '' }}"
           @if ($masterCvActive) aria-current="page" @endif>
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                <rect x="3" y="4" width="18" height="16" rx="2"/>
                <path d="M3 9h18M9 9v11m0-6h12"/>
            </svg>
            Master CV
        </a>
        @endcan

        @canany([Permission::ManageUsers->value, Permission::ViewActivityLogs->value])
            <p class="sidebar-nav-label sidebar-section-label">ADMINISTRASI</p>
        @endcanany

        @can(Permission::ManageUsers->value)
            <a href="{{ route('users.index') }}"
               class="menu-link {{ $usersActive ? 'active' : '' }}"
               @if ($usersActive) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m20 0v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75"/>
                </svg>
                Kelola Pengguna
            </a>
        @endcan
        @can(Permission::ViewActivityLogs->value)
            <a href="{{ route('activity-logs.index') }}"
               class="menu-link {{ $activityActive ? 'active' : '' }}"
               @if ($activityActive) aria-current="page" @endif>
                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                    <circle cx="12" cy="12" r="9"/>
                    <path d="M12 7v5l3 2"/>
                </svg>
                Riwayat Aktivitas
            </a>
        @endcan
    </nav>

    <form class="sidebar-logout" method="POST" action="{{ route('logout') }}">
        @csrf
        <button type="submit" class="logout-link">
            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                <path d="M10 4H6a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h4m6-13 5 5-5 5m5-5H9"/>
            </svg>
            Logout
        </button>
    </form>

</aside>
