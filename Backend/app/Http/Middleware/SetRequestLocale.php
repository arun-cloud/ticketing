<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Symfony\Component\HttpFoundation\Response;

class SetRequestLocale
{
    /**
     * @var array<int, string>
     */
    private array $supportedLocales = ['en', 'ar'];

    public function handle(Request $request, Closure $next): Response
    {
        $locale = $this->resolveLocale($request);

        App::setLocale($locale);

        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('Content-Language', $locale);

        return $response;
    }

    private function resolveLocale(Request $request): string
    {
        // An explicit Accept-Language header wins: the frontends send the language the
        // user is currently viewing (the AR/EN toggle), which must override the saved
        // profile preference. Note getPreferredLanguage() returns the first supported
        // locale when the header is absent, so only consult it when the header exists.
        if ($request->headers->has('Accept-Language')) {
            $headerLocale = $request->getPreferredLanguage($this->supportedLocales);
            if (is_string($headerLocale) && in_array($headerLocale, $this->supportedLocales, true)) {
                return $headerLocale;
            }
        }

        $userLocale = $request->user()?->preferred_locale;
        if (is_string($userLocale) && in_array($userLocale, $this->supportedLocales, true)) {
            return $userLocale;
        }

        $defaultLocale = (string) config('app.locale', 'en');

        return in_array($defaultLocale, $this->supportedLocales, true) ? $defaultLocale : 'en';
    }
}
