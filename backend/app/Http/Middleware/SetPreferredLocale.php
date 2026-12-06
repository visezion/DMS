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
        }

        app()->setLocale($locale);
        Carbon::setLocale($locale);

        $response = $next($request);
        if ($request->cookies->get(self::COOKIE) !== $locale) {
            $response->headers->setCookie(\Symfony\Component\HttpFoundation\Cookie::create(self::COOKIE, $locale, now()->addYear(), '/', null, $request->isSecure(), true, false, 'lax'));
        }

        return $response;
    }
}
