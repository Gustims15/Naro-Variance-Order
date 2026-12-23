@php
    $currentUser = auth()->user();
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

        @yield('navbar-context')
    </div>

    <div class="navbar-right">
        @yield('navbar-actions')

        <div class="profile-dropdown" id="profileDropdown">

            <button type="button"
                    class="user-profile"
                    id="profileToggle"
                    aria-label="Buka menu profil"
                    aria-expanded="false"
                    aria-controls="profileMenu">

                <span class="user-profile-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" focusable="false">
                        <circle cx="12" cy="8" r="4"/>
                        <path d="M4 21v-2a5 5 0 0 1 5-5h6a5 5 0 0 1 5 5v2"/>
                    </svg>
                </span>

                <span class="user-profile-info">
                    <strong>{{ $currentUser->FullName }}</strong>
                    <span class="user-profile-role">
                        {{ $currentUser->Role->label() }}
                    </span>
                </span>

                <svg class="profile-chevron"
                     viewBox="0 0 24 24"
                     fill="none"
                     stroke="currentColor"
                     stroke-width="2"
                     stroke-linecap="round"
                     stroke-linejoin="round"
                     aria-hidden="true">
                    <path d="m6 9 6 6 6-6"/>
                </svg>

            </button>

            <div class="profile-menu" id="profileMenu" hidden>

                <div class="profile-menu-header">
                    <strong>{{ $currentUser->FullName }}</strong>
                    <span>{{ $currentUser->Role->label() }}</span>
                </div>

                <div class="profile-menu-divider"></div>

                <a href="{{ route('profile.password') }}"
                   class="profile-menu-item">

                    <svg viewBox="0 0 24 24"
                         fill="none"
                         stroke="currentColor"
                         stroke-width="1.75"
                         stroke-linecap="round"
                         stroke-linejoin="round"
                         aria-hidden="true">
                        <circle cx="8" cy="15" r="5"/>
                        <path d="m12 11 8-8 2 2-3 3 1 1-2 2-1-1-3 3"/>
                    </svg>

                    <span>Ubah Password</span>
                </a>

                <div class="profile-menu-divider"></div>

                <form method="POST"
                      action="{{ route('logout') }}"
                      class="profile-logout-form">
                    @csrf

                    <button type="submit"
                            class="profile-menu-item profile-menu-logout">

                        <svg viewBox="0 0 24 24"
                             fill="none"
                             stroke="currentColor"
                             stroke-width="1.75"
                             stroke-linecap="round"
                             stroke-linejoin="round"
                             aria-hidden="true">
                            <path d="M10 17l5-5-5-5"/>
                            <path d="M15 12H3"/>
                            <path d="M12 3h7a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-7"/>
                        </svg>

                        <span>Logout</span>

                    </button>
                </form>
            </div>
        </div>
    </div>
</header>