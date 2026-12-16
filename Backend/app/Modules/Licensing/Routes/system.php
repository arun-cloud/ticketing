<?php

use App\Modules\Licensing\Http\SystemController;
use Illuminate\Support\Facades\Route;

Route::prefix('system')->group(function () {
    // Vendor lock/unlock. Public intake; only a validly signed command acts.
    Route::post('/command', [SystemController::class, 'command'])->middleware('throttle:30,1');

    // License state + read-only export (reachable while locked; see the
    // EnsureLicensed allowlist).
    Route::middleware('auth:sanctum')->group(function () {
        Route::get('/status', [SystemController::class, 'license']);
        Route::get('/export', [SystemController::class, 'export']);
    });
});
