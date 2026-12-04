@php
    $currentUser = auth()->user();
    $role = $currentUser?->Role ?? ($previewRole ?? 'Staff');
@endphp

<header class="navbar">
    <div class="navbar-left">
        <button type="button"
                class="sidebar-toggle"
                id="sidebarToggle"
                aria-label="Toggle sidebar"
                aria-controls="sidebar"
                aria-expanded="true">
            &#9776;
        </button>

        <h1 class="navbar-title">
            @yield('title', 'Dashboard')
        </h1>

    </div>

    <div class="navbar-right">
        @yield('navbar-actions')
        <div class="user-profile">
            <span class="user-profile-icon" aria-hidden="true">
                <svg viewBox="0 0 24 24" focusable="false">
                    <circle cx="12" cy="8" r="4"/>
                    <path d="M4 21v-2a5 5 0 0 1 5-5h6a5 5 0 0 1 5 5v2"/>
                </svg>
            </span>
            <div>
                <strong>{{ $currentUser?->User ?? $currentUser?->name ?? '—' }}</strong>
                <span class="user-profile-role">{{ $role }}</span>
            </div>
        </div>
    </div>

</header>
