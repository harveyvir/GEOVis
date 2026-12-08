<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetLocale;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LocaleController extends Controller
{
    /**
     * Store the interface language in the session and a one-year
     * cookie, then return to the page the switcher was used on.
     */
    public function update(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'locale' => ['required', 'string', Rule::in(SetLocale::SUPPORTED_LOCALES)],
        ]);

        $locale = $validated['locale'];
        $request->session()->put('locale', $locale);
        app()->setLocale($locale);

        return redirect()->back(fallback: '/')
            ->withCookie(cookie('locale', $locale, 60 * 24 * 365));
    }
}
