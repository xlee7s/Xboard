<?php

use Illuminate\Support\Facades\Route;
use Plugin\SubscriptionGateway\Controllers\SubscriptionGatewayController;

$adminPath = trim((string) admin_setting('secure_path', admin_setting('frontend_admin_path', hash('crc32b', config('app.key')))), '/');

Route::prefix('api/v2/' . $adminPath . '/subscription-gateway')
    ->middleware('admin')
    ->group(function () {
        Route::get('/summary', [SubscriptionGatewayController::class, 'summary']);
        Route::get('/watchlist', [SubscriptionGatewayController::class, 'watchlist']);
        Route::get('/banlist', [SubscriptionGatewayController::class, 'banlist']);
        Route::get('/pulls', [SubscriptionGatewayController::class, 'pulls']);
        Route::get('/pull-logs', [SubscriptionGatewayController::class, 'pullLogs']);
        Route::get('/events', [SubscriptionGatewayController::class, 'events']);
        Route::post('/release', [SubscriptionGatewayController::class, 'release']);
        Route::post('/ban', [SubscriptionGatewayController::class, 'ban']);
        Route::post('/unban', [SubscriptionGatewayController::class, 'unban']);
    });
