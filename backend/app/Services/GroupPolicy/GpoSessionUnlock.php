<?php

namespace App\Services\GroupPolicy;

use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Throwable;

/**
 * "Unlock per session" for Group Policy changes: when the Samba AD connection names the Group Policy admin account but keeps no
 * password, an administrator types the password on the Group Policy pages. It is kept encrypted in that person's server-side
 * session only, for config gpo.unlock_minutes (default 15), bound to the person and the connection, and never written to the
 * database, a log or a job. Locking again, signing out or the time running out forgets it.
 */
class GpoSessionUnlock
{
    public const SESSION_KEY = 'gpo.unlock';

    public function put(#[\SensitiveParameter] string $password, string $instanceId): void
    {
        session()->put(self::SESSION_KEY, [
            'secret' => Crypt::encryptString($password),
            'until' => now()->addMinutes($this->minutes())->timestamp,
            'instance' => $instanceId,
            'user' => Auth::id(),
        ]);
    }

    /** The unlocked password for this connection, or null (no web session, someone else's session, expired, other connection). */
    public function password(string $instanceId): ?string
    {
        if (! app()->bound('session') || app()->runningInConsole() && ! app()->runningUnitTests()) {
            return null; // scheduled tasks and queue workers never act with someone's unlock
        }
        $row = session()->get(self::SESSION_KEY);
        if (! is_array($row)) {
            return null;
        }
        if (($row['until'] ?? 0) < now()->timestamp || ($row['instance'] ?? null) !== $instanceId || ($row['user'] ?? null) !== Auth::id() || Auth::id() === null) {
            $this->forget();

            return null;
        }
        try {
            return Crypt::decryptString((string) $row['secret']);
        } catch (Throwable) {
            $this->forget();

            return null;
        }
    }

    /** Minutes left of the unlock (0 when locked). */
    public function minutesLeft(string $instanceId): int
    {
        $row = app()->bound('session') ? session()->get(self::SESSION_KEY) : null;
        if (! is_array($row) || ($row['instance'] ?? null) !== $instanceId || ($row['user'] ?? null) !== Auth::id()) {
            return 0;
        }

        return max(0, (int) ceil((($row['until'] ?? 0) - now()->timestamp) / 60));
    }

    public function forget(): void
    {
        if (app()->bound('session')) {
            session()->forget(self::SESSION_KEY);
        }
    }

    public function minutes(): int
    {
        return max(1, min(240, (int) config('gpo.unlock_minutes', 15)));
    }
}
