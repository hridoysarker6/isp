<?php

declare(strict_types=1);

use App\Domain\Operations\HealthController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Auth\StepUpController;
use App\Http\Controllers\Central\LoginController as CentralLoginController;
use App\Http\Controllers\Central\TenantController as CentralTenantController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ImpersonationController;
use Illuminate\Support\Facades\Route;

// Uptime probe for any host; touches only shared parts.
Route::get('health', HealthController::class)->name('health');

// Our own admin: only on the central host, with its own guard (docs/13 §১১). Registered first so
// this host never falls through to the tenant lookup below.
Route::domain((string) config('tenancy.central_host'))->name('central.')->group(function () {
    Route::get('login', [CentralLoginController::class, 'create'])->name('login');
    Route::post('login', [CentralLoginController::class, 'store'])->name('login.store');

    Route::middleware('auth:platform')->group(function () {
        Route::get('/', fn () => redirect('/tenants'))->name('home');
        Route::post('logout', [CentralLoginController::class, 'destroy'])->name('logout');
        Route::get('tenants', [CentralTenantController::class, 'index'])->name('tenants');
        Route::get('tenants/{tenant}', [CentralTenantController::class, 'show'])->name('tenants.show');
        Route::post('tenants/{tenant}/paid', [CentralTenantController::class, 'markPaid'])->name('tenants.paid');
        Route::post('tenants/{tenant}/impersonate', [CentralTenantController::class, 'impersonate'])->name('tenants.impersonate');
    });
});

// Every other page belongs to one ISP: the tenant comes from the host (docs/14 §1).
Route::middleware(['tenant', 'tenant.locale', 'readonly.guard', 'impersonation.guard'])->group(function () {
    Route::get('/', fn () => redirect()->route('dashboard'))->name('home');

    // Support staff arrive here with a one-time link made on the central host.
    Route::get('impersonate/{token}', [ImpersonationController::class, 'enter'])->name('impersonation.enter');

    Route::middleware(['auth', 'auth.session', 'session.valid'])->group(function () {
        Route::get('dashboard', DashboardController::class)->name('dashboard');

        Route::post('step-up', [StepUpController::class, 'store'])->name('step-up');
        Route::post('impersonation/stop', [ImpersonationController::class, 'stop'])->name('impersonation.stop');

        Route::prefix('admin')->group(function () {
            Route::get('users', [UserController::class, 'index'])->name('admin.users');
            Route::post('users', [UserController::class, 'store'])->name('admin.users.store');
            Route::patch('users/{user}/status', [UserController::class, 'status'])->name('admin.users.status');
            Route::put('users/{user}/password', [UserController::class, 'resetPassword'])->name('admin.users.password');
            Route::get('audit', [AuditController::class, 'index'])->name('admin.audit');
        });
    });

    require __DIR__.'/auth.php';
    require __DIR__.'/settings.php';
});
