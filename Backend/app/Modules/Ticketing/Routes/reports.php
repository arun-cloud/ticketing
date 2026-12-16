<?php

use App\Modules\Ticketing\Http\Controllers\ReportsController;
use Illuminate\Support\Facades\Route;

// Admin reports API (summary endpoint).
// Loaded from routes/api.php inside the 'request.locale' group.
Route::middleware(['auth:sanctum'])->group(function () {
    // "reports.view_all" is the seeded head-supervisor permission for the same page.
    Route::get('/admin/reports/summary', [ReportsController::class, 'summary'])
        ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.reports.view,reports.view_all');
    Route::get('/admin/reports/export', [ReportsController::class, 'export'])
        ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.reports.view,reports.view_all');
});
