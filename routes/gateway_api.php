<?php

use App\Http\Controllers\Gateway\ApiController;
use App\Http\Middleware\GatewayApiKey;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

/*
 * External gateway API (config/external_gateway.php). Loaded from routes/api.php, so every address starts with /api.
 * Partner servers reach it through Next.js's fallback, so they all share the server's IP: the limit is per API key.
 */
RateLimiter::for('external-api', fn (Request $request) => Limit::perMinute(120)->by('ext' . hash('sha256', (string) $request->bearerToken())));

Route::prefix('external')->name('external.')->group(function () {
    Route::middleware([GatewayApiKey::class, 'throttle:external-api'])->group(function () {
        Route::post('step-one', [ApiController::class, 'open'])->name('open');
        Route::get('verify', [ApiController::class, 'verify'])->name('verify');
    });

    Route::get('step-two/{uid}', [ApiController::class, 'pay'])->name('pay');
    Route::match(['get', 'post'], 'callback/{gateway}', [ApiController::class, 'callback'])
        ->where('gateway', 'zarinpal|zibal')->name('callback');
});
