<?php

use App\Enums\Permission;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\CarModelController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\MasterCvController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\BindUserAuditContext;
use App\Http\Middleware\RequireActiveUser;
use App\Http\Middleware\RequireCurrentPasswordSession;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route('login'));

Route::middleware([
    RequireActiveUser::class,
    'guest:web',
])->group(function (): void {
    Route::view('/login', 'auth.login')
        ->name('login');

    Route::post('/login', [SessionController::class, 'store'])
        ->name('login.store');
});

Route::post('/logout', [SessionController::class, 'destroy'])
    ->middleware('auth:web')
    ->name('logout');

Route::middleware([
    'auth:web',
    RequireActiveUser::class,
    RequireCurrentPasswordSession::class,
    BindUserAuditContext::class,
])->group(function (): void {

    Route::get('/dashboard', [DashboardController::class, 'index'])
        ->can(Permission::ViewDashboard->value)
        ->name('dashboard');

    Route::get('/car-models', [CarModelController::class, 'index'])
        ->can(Permission::ViewDashboard->value)
        ->name('car-models.index');

    Route::get('/import-data', [ImportController::class, 'index'])
        ->can(Permission::ImportOrders->value)
        ->name('imports.index');

    Route::prefix('master-cv')->name('master-cv.')->can(Permission::ViewMasterCv->value)->group(function (): void {
        Route::get('/', [MasterCvController::class, 'index'])->name('index');
        Route::get('/versions', [MasterCvController::class, 'versions'])->name('versions');
        Route::get('/history/{mapping}', [MasterCvController::class, 'history'])->whereNumber('mapping')->name('history');

        Route::post('/manual', [MasterCvController::class, 'manual'])->can(Permission::ManageMasterCv->value)->name('manual');
        Route::post('/uploads', [MasterCvController::class, 'upload'])->can(Permission::ImportCv->value)->middleware('throttle:8,1')->name('upload');
        Route::post('/drafts/{draft}/layout', [MasterCvController::class, 'selectLayout'])->whereUuid('draft')->can(Permission::ImportCv->value)->name('layout');
        Route::get('/drafts/{draft}', [MasterCvController::class, 'draft'])->whereUuid('draft')->name('draft');
        Route::post('/drafts/{draft}/commit', [MasterCvController::class, 'commit'])->whereUuid('draft')->name('commit');
    });

    Route::middleware('can:'.Permission::ManageCustomers->value)
        ->prefix('customers')
        ->name('customers.')
        ->group(function (): void {

            Route::get('/', [CustomerController::class, 'index'])
                ->name('index');

            Route::post('/', [CustomerController::class, 'store'])
                ->name('store');

            Route::put('/{customer}', [CustomerController::class, 'update'])
                ->whereNumber('customer')
                ->name('update');

            Route::patch('/{customer}/status', [CustomerController::class, 'setStatus'])
                ->whereNumber('customer')
                ->name('status');
        });

    Route::middleware('can:'.Permission::ManageUsers->value)
        ->prefix('kelola-pengguna')
        ->name('users.')
        ->group(function (): void {

            Route::get('/', [UserController::class, 'index'])
                ->name('index');

            Route::post('/', [UserController::class, 'store'])
                ->name('store');

            Route::get('/{account}/edit', [UserController::class, 'edit'])
                ->whereNumber('account')
                ->name('edit');

            Route::put('/{account}', [UserController::class, 'update'])
                ->whereNumber('account')
                ->name('update');

            Route::patch('/{account}/status', [UserController::class, 'setStatus'])
                ->whereNumber('account')
                ->name('status');

            Route::put('/{account}/password', [UserController::class, 'resetPassword'])
                ->whereNumber('account')
                ->middleware('throttle:5,1')
                ->name('password');
        });

    Route::get('/profil/password', [UserController::class, 'password'])
        ->name('profile.password');

    Route::put('/profil/password', [UserController::class, 'changePassword'])
        ->middleware('throttle:5,1')
        ->name('profile.password.update');
});
