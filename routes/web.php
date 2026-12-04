<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return redirect()->route('login');
});

Route::get('/login', function () {
    return view('auth.login');
})->name('login');

Route::get('/dashboard', function () {
    abort_unless(app()->environment('local'), 403);

    return view('dashboard.index');
})->name('dashboard');

Route::get('/import-data', function () {
    abort_unless(app()->environment('local'), 403);

    return view('imports.index');
})->name('imports.index');

Route::get('/kelola-pengguna', function () {
    abort_unless(app()->environment('local'), 403);

    $previewRole = request()->query('preview') === 'admin' ? 'Admin' : 'Staff';
    abort_unless((auth()->user()?->Role ?? $previewRole) === 'Admin', 403);

    return view('users.index', [
        'previewRole' => $previewRole,
    ]);
})->name('users.index');

Route::get('/customers', function () {
    abort_unless(app()->environment('local'), 403);

    $previewRole = request()->query('preview') === 'admin' ? 'Admin' : 'Staff';
    abort_unless((auth()->user()?->Role ?? $previewRole) === 'Admin', 403);

    return view('customers.index', [
        'previewRole' => $previewRole,
    ]);
})->name('customers.index');
