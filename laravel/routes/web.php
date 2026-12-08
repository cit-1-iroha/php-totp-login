<?php

use Cit\TotpLogin\Http\Controllers\TotpController;
use Illuminate\Support\Facades\Route;

Route::middleware('web')
    ->prefix('totp-login')
    ->name('totp-login.')
    ->group(function (): void {
        Route::match(['get', 'post'], '/enroll', [TotpController::class, 'enroll'])->name('enroll');
        Route::match(['get', 'post'], '/verify', [TotpController::class, 'verify'])->name('verify');
    });
