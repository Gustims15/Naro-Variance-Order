@extends('layouts.guest')

@section('title', 'Login')

@section('content')

<main class="login-page">
    <section class="card login-card" aria-labelledby="loginTitle">
        <img class="login-brand"
             src="{{ asset('images/logo-Nora.png') }}"
             alt="NORA-PPC"
             width="1986"
             height="792">
        <h1 class="login-title" id="loginTitle">Selamat Datang</h1>
        <p class="login-subtitle">Silakan masuk untuk mengakses NORA.</p>

        <form id="loginForm" method="POST" action="{{ route('login.store') }}">
            @csrf
            <div class="login-field">
                <label for="nik">NIK</label>
                <div class="login-input">
                    <svg class="login-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                        <circle cx="12" cy="8" r="4"/>
                        <path d="M4 21v-2a7 7 0 0 1 7-7h2a7 7 0 0 1 7 7v2"/>
                    </svg>
                    <input id="nik"
                           name="nik"
                           type="text"
                           autocomplete="username"
                           placeholder="Masukkan NIK Anda"
                           value="{{ old('nik', $nik ?? '') }}"
                           @error('nik') aria-invalid="true" aria-describedby="loginMessage" @enderror
                           required>
                </div>
            </div>

            <div class="login-field">
                <label for="password">Password</label>
                <div class="login-input">
                    <svg class="login-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                        <rect x="5" y="11" width="14" height="10" rx="2"/>
                        <path d="M8 11V7a4 4 0 0 1 8 0v4m-4 4v2"/>
                    </svg>
                    <input id="password"
                           name="password"
                           type="password"
                           autocomplete="current-password"
                           placeholder="Masukkan password"
                           @error('password') aria-invalid="true" aria-describedby="loginMessage" @enderror
                           required>

                    <button type="button"
                            id="passwordToggle"
                            class="password-toggle"
                            aria-label="Tampilkan password"
                            aria-controls="password"
                            aria-pressed="false">
                        <svg class="login-icon password-toggle-eye" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                            <path d="M2 12s3.6-6 10-6 10 6 10 6-3.6 6-10 6S2 12 2 12Z"/>
                            <circle cx="12" cy="12" r="2.5"/>
                        </svg>
                        <svg class="login-icon password-toggle-eye-off" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                            <path d="m3 3 18 18M10 6.2a11 11 0 0 1 2-.2c6.4 0 10 6 10 6a15 15 0 0 1-3.2 3.6M6 7.9A15 15 0 0 0 2 12s3.6 6 10 6c1.4 0 2.7-.3 3.8-.8"/>
                        </svg>
                    </button>
                </div>
            </div>

            <button type="submit" class="btn btn-primary login-submit">
                Login
            </button>

            @if ($errors->any() || isset($loginError))
                <div class="login-message" id="loginMessage" role="alert">
                    @isset($loginError)
                        <p>{{ $loginError }}</p>
                    @endisset
                    @foreach ($errors->all() as $error)
                        <p>{{ $error }}</p>
                    @endforeach
                </div>
            @endif
        </form>

    </section>

    <footer class="login-footer">
        <p>Production Planning &amp; Control</p>
        <p>© 2026 NORA-PPC | PT. EDS Manufacturing Indonesia</p>
    </footer>
</main>

@endsection
