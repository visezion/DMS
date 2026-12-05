<?php

namespace App\Http\Controllers\Web\Directory;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Identity\Webauthn\WebauthnException;
use App\Services\Identity\Webauthn\WebauthnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Second step of console sign-in with a security key or passkey. It only works for a person who already passed the
 * password (or SSO) step in this session; the key is the second factor, never the only one.
 */
class WebauthnLoginController extends Controller
{
    public function options(Request $request, WebauthnService $webauthn): JsonResponse
    {
        $user = $this->pendingUser($request);
        if (! $user || ! $webauthn->hasCredentials($user)) {
            return response()->json(['message' => 'Your sign-in session expired. Start again.'], 401);
        }

        return response()->json($webauthn->assertionOptions($user, $request->session(), $request));
    }

    public function verify(Request $request, WebauthnService $webauthn): JsonResponse
    {
        $user = $this->pendingUser($request);
        if (! $user) {
            return response()->json(['message' => 'Your sign-in session expired. Start again.'], 401);
        }
        $key = 'admin.auth.webauthn.fail:'.$user->id;
        if ((int) Cache::get($key, 0) >= 8) {
            return response()->json(['message' => 'Too many failed attempts. Try again in a few minutes.'], 429);
        }
        try {
            $webauthn->assert($user, $request->only(['id', 'clientDataJSON', 'authenticatorData', 'signature']), $request->session(), $request);
        } catch (WebauthnException $e) {
            Cache::put($key, (int) Cache::get($key, 0) + 1, now()->addMinutes(10));

            return response()->json(['message' => $e->getMessage()], 422);
        }
        Cache::forget($key);
        $remember = (bool) $request->session()->get('admin_mfa_remember', true);
        Auth::login($user, $remember);
        $request->session()->forget(['admin_mfa_user_id', 'admin_mfa_remember', 'admin_mfa_started_at', 'admin_mfa_login_context']);
        $request->session()->regenerate();

        return response()->json(['redirect' => route('admin.dashboard')]);
    }

    private function pendingUser(Request $request): ?User
    {
        $id = (int) $request->session()->get('admin_mfa_user_id', 0);

        return $id > 0 ? User::query()->where('is_active', true)->find($id) : null;
    }
}
