<!DOCTYPE html>
<html lang="id">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <link rel="icon" type="image/png" href="{{ asset('images/YazakiLogosfavicon.png') }}">

        <title>@yield('title', 'Login') | NORA-PPC</title>

        @vite(['resources/css/app.css', 'resources/js/app.js'])
        @stack('styles')
    </head>

    <body class="guest-body">

        @yield('content')
        @stack('scripts')
    </body>

</html>