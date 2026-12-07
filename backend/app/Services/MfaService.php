<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Second-factor verification shared by the web console and the API login: TOTP with replay protection
 * (a time step is accepted once) and single-use hashed recovery codes.
 */
class MfaService
{
    public const RECOVERY_CODE_COUNT = 10;

    public function __construct(private readonly TotpService $totp)
    {
    }

    public function userHasMfa(User $user): bool
    {
        return (bool) $user->mfa_enabled && is_string($user->mfa_secret) && trim($user->mfa_secret) !== '';
    }

    /** Passkeys / security keys registered for the console account (docs/strategy/IDENTITY.md). */
    public function userHasWebauthn(User $user): bool
    {
        return \App\Models\Identity\WebauthnCredential::query()->where('user_id', $user->getKey())->exists();
    }

    /** Any second factor at all: authenticator app or a registered key. */
    public function userHasAnyMfa(User $user): bool
    {
        return $this->userHasMfa($user) || $this->userHasWebauthn($user);
    }

    /**
     * Accepts a TOTP code (once per time step) or an unused recovery code. A recovery code also works for an account whose
     * only second factor is a security key (that is what recovery codes are for when the key is lost).
     */
    public function verify(User $user, string $code): bool
    {
        if (! $this->userHasAnyMfa($user)) {
            return false;
        }

        $trimmed = trim($code);
        if ($trimmed === '') {
            return false;
        }

        if ($this->userHasMfa($user) && $this->verifyTotp($user, $trimmed)) {
            return true;
        }

        return $this->consumeRecoveryCode($user, $trimmed);
    }

    public function verifyTotp(User $user, string $code): bool
    {
        try {
            $secret = Crypt::decryptString((string) $user->mfa_secret);
        } catch (Throwable) {
            return false;
        }

        // Atomic compare-and-set on the last used step so two parallel requests cannot both use one code.
        $fresh = User::query()->withoutGlobalScopes()->whereKey($user->getKey())->first(['id', 'mfa_last_step']);
        $lastStep = $fresh?->mfa_last_step !== null ? (int) $fresh->mfa_last_step : null;
        $step = $this->totp->verifyCodeOnce($secret, $code, $lastStep);
        if ($step === null) {
            return false;
        }

        $updated = DB::table('users')
            ->where('id', $user->getKey())
            ->where(function ($query) use ($lastStep, $step) {
                $query->whereNull('mfa_last_step');
                if ($lastStep !== null) {
                    $query->orWhere('mfa_last_step', '<', $step);
                }
            })
            ->update(['mfa_last_step' => $step]);

        return $updated === 1;
    }

    /**
     * @return array<int,string> Plain recovery codes; shown once, only hashes are stored.
     */
    public function generateRecoveryCodes(User $user): array
    {
        $plain = [];
        $hashes = [];
        for ($i = 0; $i < self::RECOVERY_CODE_COUNT; $i++) {
            $code = strtolower(Str::random(5).'-'.Str::random(5));
            $plain[] = $code;
            $hashes[] = hash('sha256', $code);
        }

        DB::table('users')->where('id', $user->getKey())->update(['mfa_recovery_codes' => json_encode($hashes)]);
        $user->mfa_recovery_codes = json_encode($hashes);

        return $plain;
    }

    public function remainingRecoveryCodes(User $user): int
    {
        $stored = json_decode((string) DB::table('users')->where('id', $user->getKey())->value('mfa_recovery_codes'), true);

        return is_array($stored) ? count($stored) : 0;
    }

    private function consumeRecoveryCode(User $user, string $code): bool
    {
        $candidate = hash('sha256', strtolower($code));
        $raw = DB::table('users')->where('id', $user->getKey())->value('mfa_recovery_codes');
        $stored = json_decode((string) $raw, true);
        if (! is_array($stored) || $stored === []) {
            return false;
        }

        $remaining = [];
        $matched = false;
        foreach ($stored as $hash) {
            if (! $matched && is_string($hash) && hash_equals($hash, $candidate)) {
                $matched = true;
                continue;
            }
            $remaining[] = $hash;
        }

        if (! $matched) {
            return false;
        }

        // Compare-and-set on the previous value so one recovery code cannot be spent twice concurrently.
        return DB::table('users')
            ->where('id', $user->getKey())
            ->where('mfa_recovery_codes', $raw)
            ->update(['mfa_recovery_codes' => json_encode($remaining)]) === 1;
    }
}
