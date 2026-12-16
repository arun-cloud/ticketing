<?php

use App\Modules\Auth\Http\Controllers\AdminUsersController;
use App\Modules\Auth\Http\Controllers\AuditLogsController;
use App\Modules\Auth\Http\Controllers\AuthController;
use Illuminate\Support\Facades\Route;

// Throttled against password guessing (see the 'login' limiter in AppServiceProvider).
Route::post('/auth/token', [AuthController::class, 'issue'])->middleware('throttle:login');
// No public registration route: accounts are created by an administrator
// (POST /api/admin/users) or through the official student import.
Route::get('/me', [AuthController::class, 'me'])->middleware('auth:sanctum');
Route::post('/me/avatar', [\App\Modules\Auth\Http\Controllers\ProfilePhotoController::class, 'store'])->middleware('auth:sanctum');
Route::delete('/me/avatar', [\App\Modules\Auth\Http\Controllers\ProfilePhotoController::class, 'destroy'])->middleware('auth:sanctum');
Route::patch('/me/preferences', [AuthController::class, 'updatePreferences'])->middleware('auth:sanctum');
Route::post('/auth/password', [AuthController::class, 'updatePassword'])->middleware('auth:sanctum');
Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

Route::middleware([
    'auth:sanctum',
    // Admin app API supports both admin and staff accounts.
    \App\Http\Middleware\EnsureRole::class . ':admin,staff',
])
    ->prefix('admin')
    ->group(function () {
        Route::get('/me/permissions', [AuthController::class, 'permissions']);

        // Bulk student upload (static paths must stay above /users/{id}).
        Route::middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.users.manage')->group(function () {
            Route::get('/users/import/template', [\App\Modules\Auth\Http\Controllers\StudentImportController::class, 'template']);
            Route::post('/users/import/preview', [\App\Modules\Auth\Http\Controllers\StudentImportController::class, 'preview']);
            Route::post('/users/import/{token}/run', [\App\Modules\Auth\Http\Controllers\StudentImportController::class, 'run']);
        });

        Route::get('/users', [AdminUsersController::class, 'index'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.users.view,admin.users.manage');
        Route::get('/users/{id}', [AdminUsersController::class, 'show'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.users.profile.view,admin.users.view,admin.users.manage');
        Route::post('/users', [AdminUsersController::class, 'store'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.users.manage');
        Route::put('/users/{id}', [AdminUsersController::class, 'update'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.users.manage');
        Route::patch('/users/{id}/status', [AdminUsersController::class, 'updateStatus'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.users.manage');
        Route::delete('/users/{id}', [AdminUsersController::class, 'destroy'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.users.manage');

        // Roles
        // Listing role names is also needed by user managers (to assign custom roles to users).
        Route::get('/roles', [\App\Modules\Auth\Http\Controllers\RolesController::class, 'index'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.roles.manage,admin.users.manage');
        Route::post('/roles', [\App\Modules\Auth\Http\Controllers\RolesController::class, 'store'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.roles.manage');
        Route::get('/roles/{id}', [\App\Modules\Auth\Http\Controllers\RolesController::class, 'show'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.roles.manage');
        Route::put('/roles/{id}', [\App\Modules\Auth\Http\Controllers\RolesController::class, 'update'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.roles.manage');
        Route::delete('/roles/{id}', [\App\Modules\Auth\Http\Controllers\RolesController::class, 'destroy'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.roles.manage');
        Route::get('/roles/{roleId}/departments', [\App\Modules\Auth\Http\Controllers\RoleDepartmentScopesController::class, 'index'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.roles.assign');
        Route::put('/roles/{roleId}/departments', [\App\Modules\Auth\Http\Controllers\RoleDepartmentScopesController::class, 'update'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.roles.assign');

        // Permissions
        Route::get('/permissions', [\App\Modules\Auth\Http\Controllers\PermissionsController::class, 'index'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.permissions.manage');
        Route::post('/permissions', [\App\Modules\Auth\Http\Controllers\PermissionsController::class, 'store'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.permissions.manage');

        // Assign permissions to role
        Route::post('/roles/{roleId}/permissions', [\App\Modules\Auth\Http\Controllers\RolePermissionsController::class, 'attach'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.roles.assign');
        Route::get('/roles/{roleId}/permissions', [\App\Modules\Auth\Http\Controllers\RolePermissionsController::class, 'index'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.roles.assign');

        // Assign roles to users
        Route::post('/users/{userId}/roles', [\App\Modules\Auth\Http\Controllers\UserRolesController::class, 'attach'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.roles.assign');
        Route::delete('/users/{userId}/roles/{roleId}', [\App\Modules\Auth\Http\Controllers\UserRolesController::class, 'destroy'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.roles.assign');
        Route::get('/users/{userId}/roles', [\App\Modules\Auth\Http\Controllers\UserRolesController::class, 'index'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.roles.assign');

        Route::get('/audit-logs', [AuditLogsController::class, 'index'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.audit-log.view');
        Route::get('/audit-logs/export', [AuditLogsController::class, 'export'])
            ->middleware(\App\Http\Middleware\EnsurePermission::class . ':admin.audit-log.view');
    });
