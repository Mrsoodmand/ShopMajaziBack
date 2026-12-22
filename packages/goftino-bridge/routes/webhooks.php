<?php

use GoftinoBridge\Http\BridgeController;
use Illuminate\Support\Facades\Route;

// Outside the app's `api` group on purpose: Goftino and the bots each call from a few addresses, and the group's
// 60-a-minute limit per IP would drop messages. {key} is checked in the controller.
Route::prefix('api/goftino-bridge')->group(function () {
    Route::post('goftino/{key}', [BridgeController::class, 'goftino']);
    Route::post('bot/{platform}/{key}', [BridgeController::class, 'bot']);
    Route::get('file/{token}', [BridgeController::class, 'file'])
        ->where('token', '[A-Za-z0-9]{40}')->middleware('throttle:60,1')->name('goftino-bridge.file');
});
