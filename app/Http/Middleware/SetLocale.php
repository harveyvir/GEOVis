<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    /** @var list<string> */
    public const SUPPORTED_LOCALES = ['en', 'zh_CN'];

    /**
     * Resolve the interface locale from the session, then the
     * long-lived cookie, then the configured default. Unsupported
     * values are ignored rather than passed to the translator.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $locale = $request->session()->get('locale');

        if (! in_array($locale, self::SUPPORTED_LOCALES, true)) {
            $locale = $request->cookie('locale');
        }

        if (! in_array($locale, self::SUPPORTED_LOCALES, true)) {
            $locale = config('app.locale', 'en');
        }

        app()->setLocale(in_array($locale, self::SUPPORTED_LOCALES, true) ? $locale : 'en');

        return $next($request);
    }
}
