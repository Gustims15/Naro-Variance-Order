<?php

use App\Enums\Permission;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\Auth\SessionController;
use App\Http\Controllers\CarMakerController;
use App\Http\Controllers\CarModelController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ExportController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\MasterCvController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VarianceController;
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

    Route::prefix('exports')->name('exports.')->can(Permission::SelectExportFilters->value)->group(function (): void {
        Route::get('/options', [ExportController::class, 'options'])->middleware('throttle:90,1,export-options:')->name('options');
        Route::post('/', [ExportController::class, 'store'])->middleware('throttle:8,1,export-submit:')->name('store');
        Route::get('/submissions/{submission}', [ExportController::class, 'submissionStatus'])->whereUuid('submission')->middleware('throttle:30,1,export-submission:')->name('submission');
        Route::get('/{batch}/status', [ExportController::class, 'status'])->whereUuid('batch')->middleware('throttle:60,1,export-status:')->name('status');
        Route::post('/{batch}/download', [ExportController::class, 'download'])->whereUuid('batch')->middleware('throttle:12,1,export-download:')->name('download');
    });

    Route::get('/variance/aggregate', [VarianceController::class, 'aggregate'])
        ->can(Permission::ViewDashboard->value)->name('variance.aggregate');
    Route::post('/variance/snapshots/{snapshot}/recalculate', [VarianceController::class, 'recalculate'])
        ->whereNumber('snapshot')->can(Permission::ProcessVariance->value)
        ->middleware('throttle:8,1')->name('variance.recalculate');

    Route::get('/car-models', [CarModelController::class, 'index'])
        ->can(Permission::ViewDashboard->value)
        ->name('car-models.index');

    Route::prefix('import-data')->name('imports.')->can(Permission::ImportOrders->value)->group(function (): void {
        Route::get('/', [ImportController::class, 'index'])->name('index');
        Route::post('/', [ImportController::class, 'store'])->middleware('throttle:8,1')->name('store');
        Route::post('/{batch}/confirm', [ImportController::class, 'confirm'])->where('batch', '[0-9]{1,10}')->name('confirm');
        Route::delete('/{batch}', [ImportController::class, 'destroy'])->where('batch', '[0-9]{1,10}')->name('destroy');
        Route::get('/{batch}/status', [ImportController::class, 'status'])->where('batch', '[0-9]{1,10}')->name('status');
    });

    Route::prefix('master-cv')->name('master-cv.')->can(Permission::ViewMasterCv->value)->group(function (): void {
        Route::get('/', [MasterCvController::class, 'index'])->name('index');
        Route::post('/manual', [MasterCvController::class, 'manual'])->can(Permission::ManageMasterCv->value)->name('manual');
        Route::post('/uploads', [MasterCvController::class, 'upload'])->can(Permission::ImportCv->value)->middleware('throttle:8,1')->name('upload');
        Route::post('/drafts/{draft}/layout', [MasterCvController::class, 'selectLayout'])->whereUuid('draft')->can(Permission::ImportCv->value)->name('layout');
        Route::get('/drafts/{draft}', [MasterCvController::class, 'draft'])->whereUuid('draft')->name('draft');
        Route::post('/drafts/{draft}/commit', [MasterCvController::class, 'commit'])->whereUuid('draft')->name('commit');
    });

    Route::middleware('can:'.Permission::ManageCarMakers->value)
        ->prefix('car-makers')
        ->name('carmakers.')
        ->group(function (): void {

            Route::get('/', [CarMakerController::class, 'index'])
                ->name('index');

            Route::post('/', [CarMakerController::class, 'store'])
                ->name('store');

            Route::put('/{carmaker}', [CarMakerController::class, 'update'])
                ->whereNumber('carmaker')
                ->name('update');

            Route::patch('/{carmaker}/status', [CarMakerController::class, 'setStatus'])
                ->whereNumber('carmaker')
                ->name('status');

            Route::delete('/{carmaker}', [CarMakerController::class, 'destroy'])
                ->whereNumber('carmaker')
                ->can(Permission::DeleteCarMakers->value)
                ->name('destroy');
        });

    Route::middleware('can:'.Permission::ManageUsers->value)
        ->prefix('kelola-pengguna')
        ->name('users.')
        ->group(function (): void {

            Route::get('/', [UserController::class, 'index'])
                ->name('index');

            Route::post('/', [UserController::class, 'store'])
                ->name('store');

            Route::put('/{account}', [UserController::class, 'update'])
                ->whereNumber('account')
                ->name('update');

            Route::patch('/{account}/status', [UserController::class, 'setStatus'])
                ->whereNumber('account')
                ->name('status');

            Route::delete('/{account}', [UserController::class, 'destroy'])
                ->whereNumber('account')
                ->name('destroy');

            Route::put('/{account}/password', [UserController::class, 'resetPassword'])
                ->whereNumber('account')
                ->middleware('throttle:5,1')
                ->name('password');
        });

    Route::prefix('riwayat-aktivitas')->name('activity-logs.')->can(Permission::ViewActivityLogs->value)->group(function (): void {
        Route::get('/', [ActivityLogController::class, 'index'])->name('index');
        Route::get('/{activity}', [ActivityLogController::class, 'show'])->where('activity', '[0-9]{1,10}')->name('show');
    });

    Route::get('/profil/password', [UserController::class, 'password'])
        ->name('profile.password');

    Route::put('/profil/password', [UserController::class, 'changePassword'])
        ->middleware('throttle:5,1')
        ->name('profile.password.update');
});
