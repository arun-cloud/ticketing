<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiKeyMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $expected = (string) config('chatbot.api_key');
        if ($expected === '') {
            return response()->json([
                'error' => 'Chatbot API key is not configured.',
            ], 500);
        }

        $provided = (string) $request->header('X-Chatbot-Api-Key');
        if ($provided === '' || ! hash_equals($expected, $provided)) {
            return response()->json([
                'error' => 'Unauthorized.',
            ], 401);
        }

        return $next($request);
    }
}
