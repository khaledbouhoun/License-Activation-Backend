<?php

use App\Http\Controllers\ActivationController;
use App\Http\Controllers\ApplicationController;
use App\Http\Controllers\ClientController;
use App\Http\Controllers\Cloudflare\TunnelController;
use App\Http\Controllers\LicenseController;
use App\Http\Controllers\SubscriptionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Activation routes used by the client (mobile) applications
Route::post('activate', [ActivationController::class, 'activate']);
Route::post('check', [ActivationController::class, 'check']);
Route::delete('deactivate', [ActivationController::class, 'deactivate']);
Route::get('public-key', [ActivationController::class, 'publicKey']);

Route::get('test', function () {
    return response()->json(['message' => 'Test passed']);
});

// Admin routes for the Softel Control desktop app, protected by DESKTOP_APP_KEY
Route::middleware('desktop.auth')->group(function () {
    // Lets the desktop app verify the admin key typed at login.
    Route::get('admin/ping', fn () => response()->json(['ok' => true]));

    Route::apiResource('applications', ApplicationController::class);
    Route::apiResource('clients', ClientController::class);
    Route::apiResource('subscriptions', SubscriptionController::class);
    Route::apiResource('licenses', LicenseController::class);

    // Cloudflare remotely managed tunnels (credentials stay on the server)
    Route::prefix('cloudflare')->group(function () {
        Route::get('zones', [TunnelController::class, 'zones']);
        Route::get('tunnels', [TunnelController::class, 'index']);
        Route::post('tunnels', [TunnelController::class, 'store']);
        Route::get('tunnels/{tunnel}', [TunnelController::class, 'show']);
        Route::get('tunnels/{tunnel}/install', [TunnelController::class, 'install']);
        Route::delete('tunnels/{tunnel}', [TunnelController::class, 'destroy']);
        Route::post('tunnels/{tunnel}/routes', [TunnelController::class, 'storeRoute']);
        Route::put('tunnels/{tunnel}/routes/{route}', [TunnelController::class, 'updateRoute']);
        Route::delete('tunnels/{tunnel}/routes/{route}', [TunnelController::class, 'destroyRoute']);
    });
});
