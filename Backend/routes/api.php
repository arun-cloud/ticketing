<?php

use App\Http\Controllers\ChatbotController;
use Illuminate\Support\Facades\Route;

Route::middleware(['request.locale'])->group(function () {
    Route::get('/health', function () {
        return response()->json(['status' => 'ok']);
    });

    Route::middleware(['throttle:chatbot', 'chatbot.apikey'])->group(function () {
        Route::post('/chat', [ChatbotController::class, 'chat']);
    });

    // Auth APIs (Sanctum)
    require __DIR__.'/../app/Modules/Auth/Routes/auth.php';

    // Ticketing APIs
    require __DIR__.'/../app/Modules/Ticketing/Routes/ticketing.php';

    // Reports APIs
    require __DIR__.'/../app/Modules/Ticketing/Routes/reports.php';

    // System settings APIs
    require __DIR__.'/../app/Modules/Ticketing/Routes/settings.php';

    // Registration APIs
    require __DIR__.'/../app/Modules/Registration/Routes/registration.php';

    // License / system APIs (status, lock intake, data export)
    require __DIR__.'/../app/Modules/Licensing/Routes/system.php';
});
