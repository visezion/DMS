<?php

namespace App\Http\Controllers\Web\Directory;

use App\Http\Controllers\Controller;
use App\Models\Identity\WebauthnCredential;
use App\Services\AuditLogger;
use App\Services\Identity\Webauthn\WebauthnException;
use App\Services\Identity\Webauthn\WebauthnService;
use App\Services\MfaService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;

/**
 * "My security keys": register several passkeys / security keys for the signed-in console account, remove them, and
 * (re)generate recovery codes. Changes need the account password again.
 */
class SecurityKeysController extends Controller
{
    public function index(Request $request, MfaService $mfa): View
    {
        $user = $request->user();

        return view('admin.directory.security-keys', [
            'keys' => WebauthnCredential::query()->where('user_id', $user->id)->orderBy('created_at')->get(),
            'hasTotp' => $mfa->userHasMfa($user),
            'recoveryLeft' => $mfa->remainingRecoveryCodes($user),
            'newCodes' => null,
        ]);
    }

    public function options(Request $request, WebauthnService $webauthn): JsonResponse
    {
        return response()->json($webauthn->registrationOptions($request->user(), $request->session(), $request));
    }

    public function register(Request $request, WebauthnService $webauthn, MfaService $mfa): JsonResponse
    {
        $user = $request->user();
        if (! Hash::check((string) $request->input('current_password', ''), (string) $user->password)) {
            return response()->json(['message' => 'Your password was not accepted.'], 422);
        }
        try {
            $credential = $webauthn->register($user, (string) $request->input('name', ''), $request->only(['clientDataJSON', 'attestationObject', 'transports']), $request->session(), $request);
        } catch (WebauthnException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $codes = null;
        if ($mfa->remainingRecoveryCodes($user) === 0) {
            $codes = $mfa->generateRecoveryCodes($user); // a key can be lost: make sure recovery codes exist
        }

        return response()->json(['id' => $credential->id, 'name' => $credential->name, 'recovery_codes' => $codes]);
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $user = $request->user();
        if (! Hash::check((string) $request->input('current_password', ''), (string) $user->password)) {
            return back()->withErrors(['keys' => 'Your password was not accepted.']);
        }
        $credential = WebauthnCredential::query()->where('user_id', $user->id)->findOrFail($id);
        $credential->delete();
        app(AuditLogger::class)->log('mfa.passkey_removed', 'user', (string) $user->id, ['name' => $credential->name], null, $user->id);

        return back()->with('status', 'Key removed.');
    }

    public function recoveryCodes(Request $request, MfaService $mfa): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $mfa->userHasAnyMfa($user)) {
            return back()->withErrors(['keys' => 'Set up an authenticator app or a security key first.']);
        }
        if (! Hash::check((string) $request->input('current_password', ''), (string) $user->password)) {
            return back()->withErrors(['keys' => 'Your password was not accepted.']);
        }
        $codes = $mfa->generateRecoveryCodes($user);
        app(AuditLogger::class)->log('mfa.recovery_codes_regenerated', 'user', (string) $user->id, null, null, $user->id);

        return response()->view('admin.directory.security-keys', [
            'keys' => WebauthnCredential::query()->where('user_id', $user->id)->orderBy('created_at')->get(),
            'hasTotp' => $mfa->userHasMfa($user), 'recoveryLeft' => count($codes), 'newCodes' => $codes,
        ])->header('Cache-Control', 'no-store, private');
    }
}
