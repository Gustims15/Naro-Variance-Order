<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">

    <title>@yield('title', 'Dashboard') | NORA-PPC</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])

    @stack('styles')
</head>

<body>
    @php
        $previewRole = $previewRole ?? (app()->environment('local') && request()->query('preview') === 'admin' ? 'Admin' : 'Staff');
    @endphp

    <div class="app-wrapper" id="appWrapper">
        @include('components.sidebar')
        <div class="main-wrapper">
            @include('components.navbar')
            <main class="main-content">
                @yield('content')
            </main>
            @include('components.footer')
        </div>

        <button type="button"
                class="sidebar-overlay"
                id="sidebarOverlay"
                aria-label="Tutup menu">
        </button>
    </div>

    @stack('scripts')

</body>

</html>
