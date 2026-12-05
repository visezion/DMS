<?php

namespace App\Services\Identity\Sso;

use App\Integrations\ConnectorRegistry;
use App\Integrations\Connectors\OidcConnector;
use App\Models\ConnectorInstance;
use App\Models\Identity\ConsoleIdentityLink;
use App\Models\Role;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\Integrations\ConnectorManager;
use App\Services\Identity\IdentitySettings;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Console sign-in with an OIDC provider. Pure service: the controller owns the HTTP session and the login itself.
 *
 * Decisions (docs/strategy/IDENTITY.md):
 *  - A person is refused unless a claim maps to a DMS role (no "everybody in the company is an admin" by accident).
 *  - Accounts are created just-in-time only when mapped; they get a random password nobody knows (local login is not usable for them).
 *  - An existing account is linked by email only when the instance allows it, the provider says the email is verified, and the
 *    account does not hold platform.admin (break-glass accounts stay outside SSO).
 *  - Roles in the role map are re-synchronised at every sign-in; roles not in the map are never touched.
 *  - Roles that carry platform.admin are refused in the map.
 *  - MFA: if the provider asserts MFA through amr (and the instance trusts that) DMS does not ask again, otherwise the
 *    controller sends the person through DMS's own second factor.
 */
class OidcLoginService
{
    private const SESSION_KEY = 'oidc_flow';

    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly ConnectorManager $manager,
        private readonly JwtVerifier $jwt,
        private readonly AuditLogger $audit,
        private readonly IdentitySettings $settings,
    ) {
    }

    /**
     * @return array<int,array{id:string,label:string}> enabled OIDC instances for the sign-in page
     */
    public function buttons(): array
    {
        try {
            return ConnectorInstance::query()->withoutGlobalScopes()->where('connector', 'oidc')->where('enabled', true)->orderBy('name')->get()
                ->filter(fn (ConnectorInstance $i) => $this->manager->isConfigured($i))
                ->map(fn (ConnectorInstance $i) => ['id' => $i->id, 'label' => (string) (($i->config ?? [])['button_label'] ?? 'Sign in with single sign-on')])
                ->values()->all();
        } catch (Throwable) {
            return []; // the sign-in page must render even before migrations ran
        }
    }

    /**
     * Stores the flow in the session and returns the provider URL to redirect to.
     *
     * @throws SsoException
     */
    public function begin(string $instanceId, Session $session, string $redirectUri): string
    {
        $instance = $this->instance($instanceId);
        $connector = $this->connector();
        $context = $this->manager->context($instance);
        $doc = $connector->discovery($context);
        $verifier = $this->b64u(random_bytes(48));
        $flow = ['instance' => $instance->id, 'state' => $this->b64u(random_bytes(24)), 'nonce' => $this->b64u(random_bytes(24)), 'verifier' => $verifier, 'at' => time()];
        $session->put(self::SESSION_KEY, $flow);

        return $connector->authorizationUrl($context, $doc, $redirectUri, $flow['state'], $flow['nonce'], $this->b64u(hash('sha256', $verifier, true)));
    }

    /**
     * Completes the flow from the provider's redirect.
     *
     * @param  array<string,mixed>  $query
     * @return array{user:User,idp_mfa:bool,instance:ConnectorInstance}
     *
     * @throws SsoException
     */
    public function complete(array $query, Session $session, string $redirectUri): array
    {
        $flow = $session->pull(self::SESSION_KEY);
        if (! is_array($flow) || (time() - (int) ($flow['at'] ?? 0)) > 600) {
            throw new SsoException('This sign-in link expired or was not started here. Please start again.');
        }
        if (isset($query['error'])) {
            $this->audit->log('sso.denied', 'connector_instance', (string) $flow['instance'], null, ['reason' => 'provider_error', 'error' => preg_replace('/[^A-Za-z0-9_ -]/', '', (string) $query['error'])]);
            throw new SsoException('The identity provider did not sign you in ('.preg_replace('/[^A-Za-z0-9_ -]/', '', (string) $query['error']).').');
        }
        if (! hash_equals((string) $flow['state'], (string) ($query['state'] ?? '')) || empty($query['code'])) {
            throw new SsoException('The sign-in response did not match this sign-in attempt. Please start again.');
        }
        $instance = $this->instance((string) $flow['instance']);
        $connector = $this->connector();
        $context = $this->manager->context($instance);
        $doc = $connector->discovery($context);
        $tokens = $connector->exchangeCode($context, $doc, (string) $query['code'], $redirectUri, (string) $flow['verifier']);
        try {
            $claims = $this->jwt->verify((string) $tokens['id_token'], $connector->jwks($context, $doc), rtrim((string) $context->config('issuer'), '/'), (string) $context->config('client_id'), (string) $flow['nonce']);
        } catch (SsoException $e) {
            // A rotated signing key: refresh the cache once and retry before refusing.
            $claims = $this->jwt->verify((string) $tokens['id_token'], $connector->jwks($context, $doc, true), rtrim((string) $context->config('issuer'), '/'), (string) $context->config('client_id'), (string) $flow['nonce']);
        }

        $user = $this->resolveUser($instance, $claims);
        $amr = array_map('strtolower', array_map('strval', (array) ($claims['amr'] ?? [])));
        $mfaValues = array_filter(array_map('trim', explode(',', strtolower((string) ($context->config('mfa_amr_values') ?: 'mfa,otp,hwk,swk,fpt')))));
        $idpMfa = (bool) $context->config('trust_idp_mfa', true) && array_intersect($amr, $mfaValues) !== [];
        $this->audit->log('sso.login', 'user', (string) $user->id, null, ['instance' => $instance->name, 'idp_mfa' => $idpMfa], $user->id);

        return ['user' => $user, 'idp_mfa' => $idpMfa, 'instance' => $instance];
    }

    /**
     * @param  array<string,mixed>  $claims
     *
     * @throws SsoException
     */
    public function resolveUser(ConnectorInstance $instance, array $claims): User
    {
        $cfg = (array) ($instance->config ?? []);
        $source = 'oidc:'.$instance->id;
        $sub = (string) ($claims['sub'] ?? '');
        if ($sub === '') {
            throw new SsoException('The identity provider did not send a subject.');
        }
        $email = strtolower(trim((string) ($claims['email'] ?? '')));
        $verified = ($claims['email_verified'] ?? null);
        $emailVerified = $verified === true || $verified === 'true';
        if ($email !== '' && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $email = '';
        }
        $domains = array_filter(array_map(fn ($d) => strtolower(trim($d)), explode(',', (string) ($cfg['allowed_email_domains'] ?? ''))));
        if ($domains !== [] && ($email === '' || ! in_array(substr(strrchr($email, '@') ?: '', 1), $domains, true))) {
            $this->deny($instance, 'email_domain', $email);
            throw new SsoException('Your email domain is not allowed to sign in here.');
        }

        $roleMap = $this->parseRoleMap((string) ($cfg['role_map'] ?? ''));
        $groups = $claims[(string) ($cfg['groups_claim'] ?? 'groups')] ?? [];
        $groups = is_array($groups) ? array_map('strval', $groups) : [(string) $groups];
        $mappedSlugs = [];
        foreach ($groups as $g) {
            foreach ($roleMap[strtolower($g)] ?? [] as $slug) {
                $mappedSlugs[$slug] = true;
            }
        }
        $managedSlugs = $roleMap === [] ? [] : array_values(array_unique(array_merge(...array_values($roleMap))));
        $displayName = trim((string) ($claims['name'] ?? ''));

        try {
            return $this->transact($instance, $cfg, $source, $sub, $email, $emailVerified, $mappedSlugs, $managedSlugs, $displayName);
        } catch (SsoException $e) {
            if ($e->reason !== null) {
                $this->deny($instance, $e->reason, $email);
            }
            throw $e;
        }
    }

    /**
     * @param  array<string,mixed>  $cfg
     * @param  array<string,bool>  $mappedSlugs
     * @param  array<int,string>  $managedSlugs
     */
    private function transact(ConnectorInstance $instance, array $cfg, string $source, string $sub, string $email, bool $emailVerified, array $mappedSlugs, array $managedSlugs, string $displayName): User
    {
        return DB::transaction(function () use ($instance, $cfg, $source, $sub, $email, $emailVerified, $mappedSlugs, $managedSlugs, $displayName) {
            $link = ConsoleIdentityLink::query()->where('source', $source)->where('subject', $sub)->first();
            $user = $link ? User::query()->withoutGlobalScopes()->find($link->user_id) : null;
            if ($link && ! $user) {
                $link->delete();
                $link = null;
            }
            if (! $user && ($cfg['link_by_email'] ?? false) && $email !== '') {
                if (! $emailVerified) {
                    throw new SsoException('The identity provider has not verified your email address.', 'email_not_verified');
                }
                $existing = User::query()->withoutGlobalScopes()->where('email', $email)->first();
                if ($existing) {
                    if ($existing->hasPermission('platform.admin') || $this->holdsPlatformAdmin($existing)) {
                        throw new SsoException('This account is a break-glass account and signs in locally only.', 'platform_admin_not_linkable');
                    }
                    $user = $existing;
                    $link = ConsoleIdentityLink::query()->create(['user_id' => $user->id, 'source' => $source, 'subject' => $sub, 'jit_created' => false]);
                }
            }
            if (! $user) {
                if (! ($cfg['jit'] ?? true) || $email === '') {
                    throw new SsoException('There is no DMS account for you. Ask an administrator.', 'no_account');
                }
                if ($mappedSlugs === []) {
                    throw new SsoException('Your account is not in a group that has access to DMS.', 'no_role_mapped');
                }
                if (User::query()->withoutGlobalScopes()->where('email', $email)->exists()) {
                    throw new SsoException('A local account with your email already exists. Ask an administrator to link it.', 'email_taken');
                }
                $user = new User();
                $user->forceFill([
                    'tenant_id' => $instance->tenant_id, 'name' => mb_substr(($displayName !== '' ? $displayName : $email), 0, 255),
                    'email' => $email, 'password' => Str::random(48), 'is_active' => true,
                ])->save();
                $link = ConsoleIdentityLink::query()->create(['user_id' => $user->id, 'source' => $source, 'subject' => $sub, 'jit_created' => true]);
                $this->audit->log('sso.jit_created', 'user', (string) $user->id, null, ['instance' => $instance->name, 'email' => $email], $user->id);
            }
            if (! $user->is_active) {
                throw new SsoException('Your DMS account is disabled.', 'inactive');
            }
            $this->syncRoles($user, $mappedSlugs, $managedSlugs);
            if ($mappedSlugs === [] && $link->jit_created) {
                throw new SsoException('Your account is no longer in a group that has access to DMS.', 'no_role_mapped');
            }
            $link->forceFill(['last_login_at' => now(), 'managed_roles' => array_keys($mappedSlugs)])->save();

            return $user;
        });
    }

    /**
     * @return array<string,array<int,string>> lower-case claim value => role slugs
     */
    public function parseRoleMap(string $text): array
    {
        $map = [];
        foreach (preg_split('/\r\n|\n|\r/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }
            [$claim, $slug] = array_map('trim', explode('=', $line, 2));
            if ($claim !== '' && preg_match('/^[a-z0-9._-]+$/i', $slug)) {
                $map[strtolower($claim)][] = $slug;
            }
        }

        return $map;
    }

    /**
     * @param  array<string,bool>  $mapped
     * @param  array<int,string>  $managed
     */
    private function syncRoles(User $user, array $mapped, array $managed): void
    {
        $roles = Role::query()->withoutGlobalScope('tenant')->whereIn('slug', $managed)
            ->where(fn ($q) => $q->whereNull('tenant_id')->orWhere('tenant_id', $user->tenant_id))->with('permissions')->get();
        $want = [];
        $managedIds = [];
        foreach ($roles as $role) {
            if ($role->permissions->contains('slug', 'platform.admin')) {
                continue; // never grantable through SSO
            }
            $managedIds[] = $role->id;
            if (isset($mapped[$role->slug])) {
                $want[] = $role->id;
            }
        }
        $have = $user->roles()->withoutGlobalScopes()->pluck('roles.id')->all();
        $user->roles()->detach(array_values(array_diff(array_intersect($managedIds, $have), $want)));
        $user->roles()->syncWithoutDetaching($want);
    }

    private function holdsPlatformAdmin(User $user): bool
    {
        return $user->roles()->withoutGlobalScopes()->whereHas('permissions', fn ($q) => $q->where('slug', 'platform.admin'))->exists();
    }

    private function deny(ConnectorInstance $instance, string $reason, string $email): void
    {
        $this->audit->log('sso.denied', 'connector_instance', $instance->id, null, ['reason' => $reason, 'email' => $email]);
    }

    private function instance(string $id): ConnectorInstance
    {
        $instance = ConnectorInstance::query()->withoutGlobalScopes()->where('connector', 'oidc')->find($id);
        if (! $instance || ! $instance->enabled || ! $this->manager->isConfigured($instance)) {
            throw new SsoException('Single sign-on is not available.');
        }

        return $instance;
    }

    private function connector(): OidcConnector
    {
        $c = $this->registry->make('oidc');
        assert($c instanceof OidcConnector);

        return $c;
    }

    private function b64u(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
