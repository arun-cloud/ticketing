<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CorsMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');
        $allowed = array_filter(array_map('trim', (array) config('chatbot.allowed_origins')));
        $allowOrigin = in_array($origin, $allowed, true) ? $origin : '';

        if ($request->getMethod() === 'OPTIONS') {
            return response('', 204)
                ->withHeaders($this->corsHeaders($allowOrigin));
        }

        $response = $next($request);

        foreach ($this->corsHeaders($allowOrigin) as $key => $value) {
            $response->headers->set($key, $value);
        }

        return $response;
    }

    private function corsHeaders(string $allowOrigin): array
    {
        $headers = [
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, PATCH, DELETE, OPTIONS',
            'Access-Control-Allow-Headers' => 'Accept, Accept-Language, Authorization, Content-Type, X-Chatbot-Api-Key',
            'Access-Control-Max-Age' => '600',
        ];

        if ($allowOrigin !== '') {
            $headers['Access-Control-Allow-Origin'] = $allowOrigin;
            $headers['Vary'] = 'Origin';
        }

        return $headers;
    }
}
