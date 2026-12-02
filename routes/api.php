<?php

use App\Http\Controllers\Api\V1\HealthController;
use App\Http\Controllers\Api\V1\MeController;
use App\Http\Controllers\Api\V1\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('health', HealthController::class)->name('health');

    Route::middleware('auth:clerk')->group(function () {
        Route::get('me', MeController::class)->name('me');

        Route::apiResource('users', UserController::class)->only(['index', 'store', 'update']);
    });
});
