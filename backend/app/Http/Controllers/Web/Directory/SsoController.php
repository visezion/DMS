<?php

namespace App\Http\Controllers\Web\Directory;

use App\Http\Controllers\Controller;
use App\Services\Identity\IdentitySettings;
use App\Services\Identity\Sso\OidcLoginService;
use App\Services\Identity\Sso\SsoException;
use App\Services\MfaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Console sign-in with OpenID Connect. Local sign-in is never disabled by this controller; it stays the break-glass path.
 */
class SsoController extends Controller
{
    public function start(Request $request, string $instance, OidcLoginService $sso): RedirectResponse
    {
        try {
            return redirect()->away($sso->begin($instance, $request->session(), route('admin.sso.callback')));
        } catch (SsoException $e) {
            return redirect()->route('admin.login')->withErrors(['email' => $e->getMessage()]);
        }
    }

    public function callback(Request $request, OidcLoginService $sso, MfaService $mfa, IdentitySettings $settings): RedirectResponse
    {
        try {
            $result = $sso->complete($request->query(), $request->session(), route('admin.sso.callback'));
        } catch (SsoException $e) {
            return redirect()->route('admin.login')->withErrors(['email' => $e->getMessage()]);
        }
        $user = $result['user'];

        if ($result['idp_mfa']) {
            // The provider says MFA happened and this instance trusts that.
            Auth::login($user, false);
            $request->session()->regenerate();

            return redirect()->route('admin.dashboard');
        }
        if ($mfa->userHasAnyMfa($user)) {
            $request->session()->regenerate();
            $request->session()->put('admin_mfa_user_id', (int) $user->id);
            $request->session()->put('admin_mfa_remember', false);
            $request->session()->put('admin_mfa_started_at', now()->toIso8601String());

            return redirect()->route('admin.login.mfa.form');
        }
        if ($settings->requireMfa()) {
            return redirect()->route('admin.login')->withErrors(['email' => 'Your identity provider did not report multi-factor sign-in and your DMS account has no second factor. Turn on MFA at the provider, or ask an administrator.']);
        }
        Auth::login($user, false);
        $request->session()->regenerate();

        return redirect()->route('admin.dashboard');
    }
}
