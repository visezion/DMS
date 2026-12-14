<?php

namespace App\Services\Setup;

use App\Models\User;
use App\Services\AuditLogger;
use App\Services\MfaService;
use App\Services\Pki\PkiService;
use App\Services\Pki\SanList;
use App\Services\Settings\SettingsService;
use App\Services\TotpService;
use App\Services\Trust\TrustRootService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * State and actions of the first-run web wizard (docs/strategy/SETUP_AND_PKI.md).
 *
 * Access rule: the wizard exists only while setup is not complete AND (no user exists OR the only user is the one this
 * wizard created and has not finished). Every request additionally needs the one-time setup token printed by
 * `php artisan dms:setup --web`; only a hash of the token is stored.
 */
class SetupWizardService
{
    public const STEPS = ['organization', 'admin', 'urls', 'pki', 'summary'];

    public function __construct(
        private readonly SettingsService $settings,
        private readonly InitialSetupService $setup,
        private readonly PkiService $pki,
        private readonly AuditLogger $audit,
        private readonly TotpService $totp,
        private readonly MfaService $mfa,
        private readonly TrustRootService $trust,
    ) {
    }

    // ---------------------------------------------------------------- access

    public function isComplete(): bool
    {
        return $this->settings->get('setup.completed_at') !== null;
    }

    public function wizardAdmin(): ?User
    {
        $id = $this->settings->get('setup.wizard_admin_id');

        return $id ? User::query()->withoutGlobalScopes()->find((int) $id) : null;
    }

    public function isAvailable(): bool
    {
        if ($this->isComplete()) {
            return false;
        }
        if (! $this->setup->hasAnyUser()) {
            return true;
        }
        $admin = $this->wizardAdmin();

        // Users exist that this wizard did not create: this is an existing installation, never an installer.
        return $admin !== null && User::query()->withoutGlobalScopes()->count() === 1;
    }

    /**
     * Creates (or replaces) the one-time token. Returns the plain token; it is shown once and never stored.
     */
    public function issueToken(): string
    {
        if (! $this->isAvailable()) {
            throw new RuntimeException('Setup is not available: it is complete, or users already exist.');
        }
        $token = 'dms-'.implode('-', str_split(Str::lower(Str::random(24)), 6));
        $this->settings->set('setup.token_hash', $this->hash($token));
        $this->settings->set('setup.token_expires_at', now()->addMinutes(max(5, (int) config('dms.setup.token_ttl_minutes', 120)))->toIso8601String());

        return $token;
    }

    public function verifyToken(string $token): bool
    {
        $stored = $this->settings->get('setup.token_hash');
        $expires = $this->settings->get('setup.token_expires_at');
        if (! is_string($stored) || $stored === '' || ! is_string($expires) || now()->greaterThan($expires)) {
            return false;
        }

        return hash_equals($stored, $this->hash(trim($token)));
    }

    /** What the session stores after a correct token: bound to the current token so reissuing invalidates old sessions. */
    public function sessionProof(): ?string
    {
        $stored = $this->settings->get('setup.token_hash');

        return is_string($stored) && $stored !== '' ? hash('sha256', 'proof|'.$stored) : null;
    }

    public function sessionProofValid(mixed $proof): bool
    {
        $expected = $this->sessionProof();
        $expires = $this->settings->get('setup.token_expires_at');

        return $expected !== null && is_string($proof) && hash_equals($expected, $proof) && is_string($expires) && now()->lessThanOrEqualTo($expires);
    }

    private function hash(string $token): string
    {
        return hash_hmac('sha256', $token, (string) config('app.key'));
    }

    // ---------------------------------------------------------------- progress

    /**
     * @return array<string,bool>
     */
    public function progress(): array
    {
        $admin = $this->wizardAdmin();

        return [
            'organization' => (string) $this->settings->get('org.name') !== '',
            'admin' => $admin !== null && $this->mfa->userHasMfa($admin),
            'urls' => (string) $this->settings->get('server.public_urls') !== '',
            'pki' => $this->settings->get('pki.mode') !== null,
        ];
    }

    public function nextStep(): string
    {
        foreach ($this->progress() as $step => $done) {
            if (! $done) {
                return $step;
            }
        }

        return 'summary';
    }

    public function canOpen(string $step): bool
    {
        $order = self::STEPS;
        $target = array_search($step, $order, true);
        $next = array_search($this->nextStep(), $order, true);

        return $target !== false && $target <= $next;
    }

    // ---------------------------------------------------------------- steps

    public function saveOrganization(string $name, string $timezone): void
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Enter the organization name (up to 120 characters).');
        }
        if (! in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException('Choose a time zone from the list.');
        }
        $this->settings->set('org.name', $name);
        $this->settings->set('org.timezone', $timezone);
        $this->audit->log('setup.organization.saved', 'platform_setting', 'org', null, ['name' => $name, 'timezone' => $timezone], $this->wizardAdmin()?->id);
    }

    /**
     * Creates the first administrator (only once) and a pending TOTP secret. MFA must be confirmed before the step is done.
     *
     * @return array{secret:string,uri:string}
     */
    public function createAdmin(string $name, string $email, string $password, string $confirmation): array
    {
        if ($this->wizardAdmin() !== null || $this->setup->hasAnyUser()) {
            throw new InvalidArgumentException('The administrator already exists. Continue with the next step.');
        }
        if (! hash_equals($password, $confirmation)) {
            throw new InvalidArgumentException('The password confirmation does not match.');
        }
        if (strtolower(trim($email)) === strtolower($password)) {
            throw new InvalidArgumentException('The password must not be the e-mail address.');
        }
        $orgName = (string) $this->settings->get('org.name');
        $this->setup->ensureRbac($orgName !== '' ? $orgName : 'Default Tenant');
        $admin = $this->setup->createAdmin($name, $email, $password);
        $this->settings->set('setup.wizard_admin_id', (int) $admin->id);
        $this->audit->log('setup.admin.created', 'user', (string) $admin->id, null, ['email' => $admin->email], $admin->id);

        return $this->beginMfa($admin);
    }

    /** @return array{secret:string,uri:string} */
    public function beginMfa(User $admin): array
    {
        if ($this->mfa->userHasMfa($admin)) {
            throw new InvalidArgumentException('MFA is already enabled for the administrator.');
        }
        $secret = $this->totp->generateSecret();
        $admin->forceFill(['mfa_secret' => Crypt::encryptString($secret), 'mfa_enabled' => false])->save();

        return ['secret' => $secret, 'uri' => $this->totp->provisioningUri($admin->email, $secret, 'DMS')];
    }

    /** @return array{secret:string,uri:string}|null pending enrolment of the wizard admin */
    public function pendingMfa(): ?array
    {
        $admin = $this->wizardAdmin();
        if (! $admin || $this->mfa->userHasMfa($admin) || ! is_string($admin->mfa_secret) || $admin->mfa_secret === '') {
            return null;
        }
        try {
            $secret = Crypt::decryptString($admin->mfa_secret);
        } catch (\Throwable) {
            return null;
        }

        return ['secret' => $secret, 'uri' => $this->totp->provisioningUri($admin->email, $secret, 'DMS')];
    }

    /**
     * @return array<int,string> one-time recovery codes
     */
    public function confirmMfa(string $code): array
    {
        $admin = $this->wizardAdmin();
        if (! $admin || $this->pendingMfa() === null) {
            throw new InvalidArgumentException('There is no MFA enrollment in progress.');
        }
        if (! $this->mfa->verifyTotp($admin, $code)) {
            throw new InvalidArgumentException('That code is not valid. Check the time on your phone and try again.');
        }
        $admin->forceFill(['mfa_enabled' => true])->save();
        $this->audit->log('setup.admin.mfa.enabled', 'user', (string) $admin->id, ['mfa_enabled' => false], ['mfa_enabled' => true], $admin->id);

        return $this->mfa->generateRecoveryCodes($admin);
    }

    /**
     * @return array<int,string> the normalised public URLs
     */
    public function saveUrls(string $input): array
    {
        $urls = [];
        foreach (preg_split('/[\r\n,]+/', trim($input)) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            SanList::hostOfUrl($line); // throws with a readable message
            $parts = parse_url($line);
            $url = strtolower($parts['scheme']).'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
            $urls[$url] = $url;
        }
        $urls = array_values($urls);
        if ($urls === [] || count($urls) > 10) {
            throw new InvalidArgumentException('Enter between 1 and 10 server addresses, one per line (for example https://dms.example.org).');
        }
        $this->settings->set('server.public_urls', implode("\n", $urls));
        $this->settings->set('app.url', $urls[0]);
        $this->audit->log('setup.urls.saved', 'platform_setting', 'server.public_urls', null, ['urls' => $urls], $this->wizardAdmin()?->id);

        return $urls;
    }

    /** @return array<int,string> */
    public function urls(): array
    {
        return array_values(array_filter(explode("\n", (string) $this->settings->get('server.public_urls'))));
    }

    /**
     * @param  array{ca_cert?:string,ca_key?:string,ca_passphrase?:string,ca_root?:string}  $import
     */
    public function savePki(string $choice, array $import = []): void
    {
        $hosts = $this->urls();
        if ($hosts === []) {
            throw new InvalidArgumentException('Set the server addresses first.');
        }
        $actor = $this->wizardAdmin()?->id;
        switch ($choice) {
            case 'internal':
                if ($this->pki->isInitialised() && $this->settings->get('pki.mode') === 'imported') {
                    throw new InvalidArgumentException('An imported CA is already configured.');
                }
                if (! $this->pki->isInitialised()) {
                    $this->pki->initialiseCa((string) $this->settings->get('org.name'));
                    $this->audit->log('setup.pki.ca.created', 'pki', 'ca', null, ['fingerprint_sha256' => $this->pki->trustAnchorFingerprint()], $actor);
                }
                $this->settings->set('pki.mode', 'internal');
                $server = $this->pki->issueServerCertificate($hosts);
                $this->audit->log('setup.pki.server.issued', 'pki', $server->serial, null, ['hosts' => $server->sans], $actor);
                break;
            case 'imported':
                if ($this->pki->isInitialised() && $this->settings->get('pki.mode') !== 'imported') {
                    throw new InvalidArgumentException('An internal CA was already generated; it cannot be replaced by an import in the wizard.');
                }
                if (! $this->pki->isInitialised()) {
                    $this->pki->importCa(
                        (string) ($import['ca_cert'] ?? ''),
                        (string) ($import['ca_key'] ?? ''),
                        ($import['ca_passphrase'] ?? '') !== '' ? (string) $import['ca_passphrase'] : null,
                        ($import['ca_root'] ?? '') !== '' ? (string) $import['ca_root'] : null,
                    );
                    $this->audit->log('setup.pki.ca.imported', 'pki', 'ca', null, ['fingerprint_sha256' => $this->pki->trustAnchorFingerprint()], $actor);
                }
                $this->settings->set('pki.mode', 'imported');
                $server = $this->pki->issueServerCertificate($hosts);
                $this->audit->log('setup.pki.server.issued', 'pki', $server->serial, null, ['hosts' => $server->sans], $actor);
                break;
            case 'acme':
                if ($this->pki->isInitialised()) {
                    throw new InvalidArgumentException('An internal CA already exists; keep it, or finish setup and change the mode later.');
                }
                $this->settings->set('pki.mode', 'acme');
                $this->audit->log('setup.pki.acme', 'pki', 'mode', null, ['mode' => 'acme'], $actor);
                break;
            default:
                throw new InvalidArgumentException('Choose a certificate option.');
        }
    }

    /**
     * Locks the wizard for good.
     */
    public function complete(): void
    {
        if ($this->nextStep() !== 'summary') {
            throw new InvalidArgumentException('Finish all steps first.');
        }
        $this->settings->set('setup.completed_at', now()->toIso8601String());
        $this->settings->forget('setup.token_hash');
        $this->settings->forget('setup.token_expires_at');
        $this->audit->log('setup.completed', 'platform_setting', 'setup', null, ['pki_mode' => $this->settings->get('pki.mode')], $this->wizardAdmin()?->id);
        $this->ensureTrustRoot();
    }

    /**
     * A new server must not go live without the agent trust root: a freshly enrolled agent refuses the unsigned keyset
     * and every job fails with E_SIG_UNKNOWN_KID. A failure here never blocks the setup (the dashboard shows the
     * missing root and offers the fix).
     */
    private function ensureTrustRoot(): void
    {
        try {
            $outcome = $this->trust->ensure();
            if ($outcome['result'] === 'created') {
                $this->audit->log('trust.root.init.auto', 'key_material', $outcome['key']->kid, null, ['kid' => $outcome['key']->kid, 'fingerprint_sha256' => $outcome['key']->public_fingerprint_sha256], $this->wizardAdmin()?->id);
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @return array<string,mixed>
     */
    public function summary(): array
    {
        return [
            'organization' => $this->settings->get('org.name'),
            'timezone' => $this->settings->get('org.timezone'),
            'admin' => $this->wizardAdmin()?->email,
            'urls' => $this->urls(),
            'pki_mode' => $this->settings->get('pki.mode'),
            'root_fingerprint' => $this->pki->trustAnchorFingerprint(),
            'server_cert' => $this->pki->serverCertificate(),
            'trust_root' => $this->trust->status()['state'],
        ];
    }
}
