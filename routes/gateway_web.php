<?php

use App\Http\Controllers\Gateway\LoginController;
use App\Http\Controllers\Gateway\PaymentController;
use App\Http\Middleware\GatewayPanel;
use Illuminate\Support\Facades\Route;

/*
 * External gateway: the partner sites' panel (config/external_gateway.php). Loaded from routes/web.php. Next.js has no
 * /gateway page, so its fallback sends these here. The admin's screen is in routes/admin.php › gateway-sites.
 */
Route::prefix('gateway')->name('gateway.')->group(function () {
    Route::get('login', [LoginController::class, 'show'])->name('login');
    Route::post('login', [LoginController::class, 'login'])->middleware('throttle:20,1,gateway-login');
    Route::post('logout', [LoginController::class, 'logout'])->name('logout');

    Route::middleware(GatewayPanel::class)->group(function () {
        Route::get('/', [PaymentController::class, 'index'])->name('payments');
        Route::get('payments/{id}', [PaymentController::class, 'show'])->whereNumber('id')->name('payment');
        Route::post('payments/{id}/verify', [PaymentController::class, 'verify'])->whereNumber('id')
            ->middleware('throttle:20,1,gateway-verify')->name('payment.verify');
    });
});
