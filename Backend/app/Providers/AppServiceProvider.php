<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Sign-in: 5 attempts per minute per email+IP, and 20 per minute per IP overall.
        RateLimiter::for('login', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email')));
            $tooMany = fn (Request $request, array $headers) => response()->json([
                'message' => 'Too many sign-in attempts. Please try again later.',
                'code' => 'too_many_attempts',
                'retryAfter' => (int) ($headers['Retry-After'] ?? 60),
            ], 429, $headers);

            return [
                Limit::perMinute(5)->by('login:' . $email . '|' . $request->ip())->response($tooMany),
                Limit::perMinute(20)->by('login-ip:' . $request->ip())->response($tooMany),
            ];
        });

        RateLimiter::for('chatbot', function (Request $request) {
            $limit = (int) config('chatbot.rate_limit_per_minute');

            return Limit::perMinute($limit)->by($request->ip());
        });
    }
}
