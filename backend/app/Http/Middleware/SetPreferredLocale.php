<?php

namespace App\Http\Middleware;

use App\Models\ControlPlaneSetting;
use App\Support\LocaleManager;
use Carbon\Carbon;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetPreferredLocale
{
    /** Plain (not encrypted) cookie with the language, for pages rendered without the session (errors of unknown addresses). */
    public const COOKIE = 'dms_locale';

    public function handle(Request $request, Closure $next): Response
    {
        $locale = LocaleManager::normalize((string) config('app.locale', 'en'));

        // A language picked explicitly (login page switch) lives in the session and wins over the saved profile language until changed again.
        $sessionLocale = $request->session()->get('locale');
        if (is_string($sessionLocale) && LocaleManager::isSupported($sessionLocale)) {
            $locale = LocaleManager::normalize($sessionLocale);
        } elseif ($request->user()) {
            $profileSetting = ControlPlaneSetting::query()->find('users.profile.'.$request->user()->id);
            $profile = is_array($profileSetting?->value ?? null) ? ($profileSetting->value['value'] ?? []) : [];
            $preferredLocale = is_array($profile) ? ($profile['locale'] ?? null) : null;

            if (is_string($preferredLocale) && $preferredLocale !== '' && LocaleManager::isSupported($preferredLocale)) {
                $locale = LocaleManager::normalize($preferredLocale);
            }

            $request->session()->put('locale', $locale);
        } else {
            // Signed out (login page, after sign-out): keep the language this browser last used.
            $cookieLocale = (string) $request->cookies->get(self::COOKIE, '');
            if ($cookieLocale !== '' && LocaleManager::isSupported($cookieLocale)) {
                $locale = LocaleManager::normalize($cookieLocale);
            } elseif (($browser = self::browserLocale($request)) !== null) {
                // First visit from this browser (public request form, login page): the language the browser asks for, when DMS has it.
                $locale = $browser;
            }
        }

        app()->setLocale($locale);
        Carbon::setLocale($locale);

        $response = $next($request);
        // The action may have changed the language (language switch): the cookie follows the session, not the value read before.
        $current = $request->session()->get('locale');
        if (is_string($current) && LocaleManager::isSupported($current)) {
            $locale = LocaleManager::normalize($current);
        }
        if ($request->cookies->get(self::COOKIE) !== $locale) {
            $response->headers->setCookie(\Symfony\Component\HttpFoundation\Cookie::create(self::COOKIE, $locale, now()->addYear(), '/', null, $request->isSecure(), true, false, 'lax'));
        }

        return $response;
    }

    /** The first supported language in the browser's Accept-Language list, or null (then the configured default stays). */
    private static function browserLocale(Request $request): ?string
    {
        if (! $request->headers->has('Accept-Language')) {
            return null;
        }
        foreach ($request->getLanguages() as $language) {
            $primary = strtolower(strtok(str_replace('_', '-', (string) $language), '-') ?: '');
            if ($primary !== '' && LocaleManager::isSupported($primary)) {
                return LocaleManager::normalize($primary);
            }
        }

        return null;
    }
}
