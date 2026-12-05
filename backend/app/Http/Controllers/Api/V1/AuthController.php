<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ControlPlaneSetting;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\MfaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    public function login(Request $request, AuditLogger $auditLogger, MfaService $mfa): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:120'],
            'mfa_code' => ['nullable', 'string', 'max:32'],
        ]);

        $email = strtolower(trim((string) $credentials['email']));
        $policy = $this->authPolicy();
        $throttleKey = $this->loginThrottleKey($email, (string) $request->ip());

        if (RateLimiter::tooManyAttempts($throttleKey, $policy['max_login_attempts'])) {
            $retryAfter = RateLimiter::availableIn($throttleKey);

            return response()->json([
                'message' => 'Too many login attempts. Try again later.',
                'retry_after_seconds' => $retryAfter,
            ], 429)->header('Retry-After', (string) $retryAfter);
        }

        $user = User::query()->where('email', $email)->first();
        if (! $user || ! (bool) $user->is_active || ! Hash::check($credentials['password'], $user->password)) {
            RateLimiter::hit($throttleKey, $policy['lockout_minutes'] * 60);

            if (RateLimiter::tooManyAttempts($throttleKey, $policy['max_login_attempts'])) {
                $retryAfter = RateLimiter::availableIn($throttleKey);

                return response()->json([
                    'message' => 'Too many login attempts. Try again later.',
                    'retry_after_seconds' => $retryAfter,
                ], 429)->header('Retry-After', (string) $retryAfter);
            }

            return response()->json(['message' => 'Invalid credentials'], 401);
        }

        // Second factor: same rules as the web console. Users with MFA must present a TOTP (or recovery) code;
        // when the organisation requires MFA, users that are not enrolled cannot get an API token at all.
        $userHasMfa = $mfa->userHasMfa($user);
        $requireMfa = $this->settingBool('auth.require_mfa', ! app()->environment(['local', 'testing']));
        if ($requireMfa && ! $userHasMfa) {
            $auditLogger->log('auth.login.mfa_enrollment_required', 'user', (string) $user->id, null, ['email' => $user->email], (int) $user->id);

            return response()->json([
                'message' => 'MFA is required by admin policy. Enrol in MFA in the web console, then log in again.',
                'mfa_enrollment_required' => true,
            ], 403);
        }

        if ($userHasMfa) {
            $code = trim((string) ($credentials['mfa_code'] ?? ''));
            if ($code === '') {
                return response()->json(['message' => 'MFA code required.', 'mfa_required' => true], 401);
            }

            if (! $mfa->verify($user, $code)) {
                RateLimiter::hit($throttleKey, $policy['lockout_minutes'] * 60);
                $auditLogger->log('auth.login.mfa_failed', 'user', (string) $user->id, null, ['email' => $user->email], (int) $user->id);

                return response()->json(['message' => 'Invalid MFA code.', 'mfa_required' => true], 401);
            }
        }

        RateLimiter::clear($throttleKey);

        $expiresAt = now()->addMinutes($this->interactiveTtlMinutes());
        $token = $user->createToken($credentials['device_name'] ?? 'admin-api', ['*'], $expiresAt)->plainTextToken;
        $auditLogger->log('auth.login', 'user', (string) $user->id, null, ['email' => $user->email], (int) $user->id);

        return response()->json([
            'token' => $token,
            'expires_at' => $expiresAt->toIso8601String(),
            'user' => $user,
        ]);
    }

    /**
     * Long-lived, named, scoped API token. Abilities are permission slugs the user already holds; a scoped token
     * can never do more than its abilities. Requires the password again (and the MFA code for MFA users) and is
     * always bounded by auth.api_token_max_ttl_days.
     */
    public function createApiToken(Request $request, MfaService $mfa, AuditLogger $auditLogger): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'abilities' => ['required', 'array', 'min:1', 'max:50'],
            'abilities.*' => ['string', 'max:100', 'regex:/^[a-z0-9._-]+$/'],
            'expires_in_days' => ['nullable', 'integer', 'min:1'],
            'password' => ['required', 'string'],
            'mfa_code' => ['nullable', 'string', 'max:32'],
        ]);

        $user = $request->user();
        if (! Hash::check($data['password'], (string) $user->password)) {
            return response()->json(['message' => 'Password is incorrect.'], 403);
        }
        if ($mfa->userHasMfa($user) && ! $mfa->verify($user, (string) ($data['mfa_code'] ?? ''))) {
            return response()->json(['message' => 'MFA code required or invalid.', 'mfa_required' => true], 403);
        }

        $abilities = array_values(array_unique($data['abilities']));
        foreach ($abilities as $ability) {
            if (str_starts_with($ability, 'platform.') || ! $user->hasPermission($ability)) {
                return response()->json(['message' => 'Ability not allowed: '.$ability], 422);
            }
        }

        $maxDays = max(1, $this->settingInt('auth.api_token_max_ttl_days', 365));
        $days = min($maxDays, (int) ($data['expires_in_days'] ?? 90));
        $expiresAt = now()->addDays($days);
        $token = $user->createToken('api:'.$data['name'], $abilities, $expiresAt)->plainTextToken;
        $auditLogger->log('auth.api_token.create', 'user', (string) $user->id, null, [
            'name' => $data['name'],
            'abilities' => $abilities,
            'expires_at' => $expiresAt->toIso8601String(),
        ], (int) $user->id);

        return response()->json([
            'token' => $token,
            'abilities' => $abilities,
            'expires_at' => $expiresAt->toIso8601String(),
        ], 201);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['user' => $request->user()]);
    }

    public function logout(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $user = $request->user();
        $request->user()->currentAccessToken()?->delete();
        $auditLogger->log('auth.logout', 'user', (string) $user->id, null, null, (int) $user->id);

        return response()->json(['message' => 'Logged out']);
    }

    public function logoutAll(Request $request, AuditLogger $auditLogger): JsonResponse
    {
        $user = $request->user();
        $user->tokens()->delete();
        $auditLogger->log('auth.logout_all', 'user', (string) $user->id, null, null, (int) $user->id);

        return response()->json(['message' => 'All tokens revoked']);
    }

    /**
     * @return array{max_login_attempts:int,lockout_minutes:int}
     */
    private function authPolicy(): array
    {
        return [
            'max_login_attempts' => max(1, $this->settingInt('auth.max_login_attempts', 5)),
            'lockout_minutes' => max(1, $this->settingInt('auth.lockout_minutes', 15)),
        ];
    }

    private function loginThrottleKey(string $email, string $ip): string
    {
        return 'api.auth.login:'.sha1($email.'|'.$ip);
    }

    private function interactiveTtlMinutes(): int
    {
        $configured = $this->settingInt('auth.token_ttl_minutes', (int) config('dms.api_token_ttl_minutes', 480));

        return max(5, min(43200, $configured));
    }

    private function settingBool(string $key, bool $default): bool
    {
        $setting = ControlPlaneSetting::query()->find($key);
        if (! $setting || ! is_array($setting->value)) {
            return $default;
        }

        return (bool) ($setting->value['value'] ?? $default);
    }

    private function settingInt(string $key, int $default): int
    {
        $setting = ControlPlaneSetting::query()->find($key);
        if (! $setting || ! is_array($setting->value)) {
            return $default;
        }

        return (int) ($setting->value['value'] ?? $default);
    }
}
