<?php

use App\Http\Controllers\SystemSettingsController;
use Illuminate\Support\Facades\Route;

// Admin system settings API (per-section load/save).
// Loaded from routes/api.php inside the 'request.locale' group.
Route::middleware(['auth:sanctum'])->group(function () {
    Route::prefix('admin')
        ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.settings.view')
        ->group(function () {
            Route::get('/settings', [SystemSettingsController::class, 'index']);
            Route::put('/settings/{section}', [SystemSettingsController::class, 'update'])
                ->where('section', 'general|sla|notifications|security|emailTemplates');
        });
});
