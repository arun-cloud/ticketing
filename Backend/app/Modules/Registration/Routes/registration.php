<?php

use App\Modules\Registration\Http\Controllers\CoursesController;
use App\Modules\Registration\Http\Controllers\RegistrationController;
use App\Modules\Registration\Http\Controllers\RegistrationRequestsController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/registration', [RegistrationController::class, 'index']);
    Route::get('/courses', [CoursesController::class, 'index']); // GET /api/courses?active=true
    Route::post('/registration/requests', [RegistrationRequestsController::class, 'store']);
});
