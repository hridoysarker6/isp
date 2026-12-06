<?php

declare(strict_types=1);

use App\Http\Controllers\DashboardController;
use Illuminate\Support\Facades\Route;

// Every page belongs to one ISP: the tenant comes from the host (docs/14 §1).
Route::middleware('tenant')->group(function () {
    Route::get('/', fn () => redirect()->route('dashboard'))->name('home');

    Route::get('dashboard', DashboardController::class)
        ->middleware(['auth', 'auth.session', 'session.valid'])->name('dashboard');

    require __DIR__.'/auth.php';
    require __DIR__.'/settings.php';
});
