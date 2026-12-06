<?php

declare(strict_types=1);

use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\StaffController;
use Illuminate\Support\Facades\Route;

// Staff API (docs/14 §১). Same session as the admin pages today; tokens for the apps come later.
Route::middleware(['auth', 'auth.session', 'session.valid', 'throttle:staff-api'])->group(function () {
    Route::get('me', MeController::class)->name('api.me');
    Route::get('staff', StaffController::class)->name('api.staff')->defaults('paginated', true);
});
