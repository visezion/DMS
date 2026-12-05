<?php

namespace App\Integrations\Connectors;

use App\Integrations\Connectors\Oidc\OidcTransport;
use App\Integrations\Contracts\Connector;
use App\Integrations\Contracts\ConnectorContext;
use App\Integrations\Contracts\Health;
use App\Integrations\Contracts\IdentityProvider;
use App\Integrations\Contracts\Manifest;
use App\Integrations\Contracts\Outcome;
use App\Integrations\Support\SafeUrl;
use App\Services\Identity\Sso\SsoException;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use Throwable;

/**
 * Console single sign-on with OpenID Connect: authorization code flow with PKCE (S256), discovery, and ID token validation
 * against the provider's JWKS (see JwtVerifier). Which DMS roles a person gets is decided by the role map on this instance;
 * nobody is created or promoted unless a claim maps to a role. Optional by construction: local sign-in keeps working.
 */
final class OidcConnector implements Connector, IdentityProvider
{
    public function __construct(private readonly OidcTransport $http)
    {
    }

    public static function manifest(): Manifest
    {
        return new Manifest(
            id: 'oidc',
            name: 'Single sign-on (OpenID Connect)',
            description: 'Let administrators sign in to the DMS console with Keycloak, Entra ID, Okta, Google Workspace or any OpenID Connect provider. Local sign-in with a password and MFA always stays available for break-glass accounts.',
            category: 'identity',
            capabilities: ['identity_provider', 'sso'],
            schema: [
                'type' => 'object',
                'required' => ['issuer', 'client_id'],
                'additionalProperties' => false,
                'properties' => [
                    'issuer' => ['type' => 'string', 'title' => 'Issuer URL', 'format' => 'https-uri', 'maxLength' => 500, 'x-order' => 1, 'x-placeholder' => 'https://idp.example.org/realms/dms', 'x-help' => 'The provider publishes its settings at <issuer>/.well-known/openid-configuration. The redirect URI to register at the provider is shown on the Directory sources page.'],
                    'client_id' => ['type' => 'string', 'title' => 'Client ID', 'maxLength' => 255, 'x-order' => 2],
                    'client_secret' => ['type' => 'string', 'title' => 'Client secret (leave empty for a public client)', 'maxLength' => 500, 'x-secret' => true, 'x-order' => 3],
                    'scopes' => ['type' => 'string', 'title' => 'Scopes', 'default' => 'openid email profile', 'maxLength' => 200, 'x-order' => 4, 'x-help' => 'Add the scope your provider needs to send group claims, for example "groups".'],
                    'button_label' => ['type' => 'string', 'title' => 'Button text on the sign-in page', 'default' => 'Sign in with single sign-on', 'maxLength' => 60, 'x-order' => 5],
                    'groups_claim' => ['type' => 'string', 'title' => 'Claim that lists the person\'s groups or roles', 'default' => 'groups', 'maxLength' => 60, 'x-order' => 6],
                    'role_map' => ['type' => 'string', 'title' => 'Who gets which DMS role', 'maxLength' => 4000, 'x-rows' => 5, 'x-order' => 7, 'x-placeholder' => "dms-admins = super-admin\nhelpdesk = helpdesk", 'x-help' => 'One line per mapping: <claim value> = <DMS role slug>. A person with no mapped value is refused; nobody is created without one. Roles that carry platform.admin can never be mapped.'],
                    'jit' => ['type' => 'boolean', 'title' => 'Create the administrator account on first sign-in (only when a role is mapped)', 'default' => true, 'x-order' => 8],
                    'link_by_email' => ['type' => 'boolean', 'title' => 'Link to an existing console account with the same verified email', 'default' => false, 'x-order' => 9, 'x-help' => 'Accounts that hold platform.admin are never linked this way.'],
                    'trust_idp_mfa' => ['type' => 'boolean', 'title' => 'Accept the provider\'s multi-factor sign-in', 'default' => true, 'x-order' => 10, 'x-help' => 'When the provider says (amr claim) that MFA was used, DMS does not ask again. Otherwise DMS asks for its own second factor (authenticator code or security key).'],
                    'mfa_amr_values' => ['type' => 'string', 'title' => 'amr values that count as MFA', 'default' => 'mfa,otp,hwk,swk,fpt', 'maxLength' => 200, 'x-order' => 11],
                    'allowed_email_domains' => ['type' => 'string', 'title' => 'Only accept these email domains (comma separated, optional)', 'maxLength' => 500, 'x-order' => 12],
                    'allow_private_network' => ['type' => 'boolean', 'title' => 'The provider is on a private network address', 'default' => false, 'x-order' => 13],
                ],
            ],
        );
    }

    public function identityKinds(): array
    {
        return ['sso'];
    }

    public function health(ConnectorContext $context): Health
    {
        $start = microtime(true);
        try {
            $doc = $this->discovery($context, true);
            $jwks = $this->jwks($context, $doc, true);
            if (($jwks['keys'] ?? []) === []) {
                return Health::failed('The provider publishes no signing keys.');
            }

            return Health::ok('Discovery and signing keys are available.', (int) round((microtime(true) - $start) * 1000));
        } catch (Throwable $e) {
            return Health::failed($e->getMessage());
        }
    }

    public function test(ConnectorContext $context): Outcome
    {
        $health = $this->health($context);

        return $health->ok ? Outcome::delivered($health->message) : Outcome::failed((string) $health->message, false);
    }

    /**
     * @return array<string,mixed> the provider's discovery document (validated)
     *
     * @throws SsoException
     */
    public function discovery(ConnectorContext $c, bool $fresh = false): array
    {
        $issuer = rtrim((string) $c->config('issuer'), '/');
        $key = 'oidc.discovery.'.sha1($issuer);
        if (! $fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }
        try {
            $doc = $this->http->getJson($issuer.'/.well-known/openid-configuration', $this->allowPrivate($c));
        } catch (Throwable $e) {
            throw new SsoException('The identity provider could not be reached: '.$e->getMessage());
        }
        // Mix-up defence: the document must name exactly the issuer we were configured with.
        if (rtrim((string) ($doc['issuer'] ?? ''), '/') !== $issuer) {
            throw new SsoException('The identity provider\'s discovery document names a different issuer.');
        }
        foreach (['authorization_endpoint', 'token_endpoint', 'jwks_uri'] as $field) {
            try {
                SafeUrl::vet((string) ($doc[$field] ?? ''), $this->allowPrivate($c));
            } catch (InvalidArgumentException $e) {
                throw new SsoException('The identity provider\'s "'.$field.'" is not usable: '.$e->getMessage());
            }
        }
        if (isset($doc['code_challenge_methods_supported']) && ! in_array('S256', (array) $doc['code_challenge_methods_supported'], true)) {
            throw new SsoException('The identity provider does not support PKCE (S256), which DMS requires.');
        }
        Cache::put($key, $doc, now()->addMinutes(10));

        return $doc;
    }

    /**
     * @param  array<string,mixed>  $doc
     * @return array<string,mixed>
     *
     * @throws SsoException
     */
    public function jwks(ConnectorContext $c, array $doc, bool $fresh = false): array
    {
        $key = 'oidc.jwks.'.sha1((string) $doc['jwks_uri']);
        if (! $fresh && is_array($cached = Cache::get($key))) {
            return $cached;
        }
        try {
            $jwks = $this->http->getJson((string) $doc['jwks_uri'], $this->allowPrivate($c));
        } catch (Throwable $e) {
            throw new SsoException('The identity provider\'s signing keys could not be fetched: '.$e->getMessage());
        }
        Cache::put($key, $jwks, now()->addMinutes(10));

        return $jwks;
    }

    /**
     * @param  array<string,mixed>  $doc
     */
    public function authorizationUrl(ConnectorContext $c, array $doc, string $redirectUri, string $state, string $nonce, string $challenge): string
    {
        $query = http_build_query([
            'response_type' => 'code', 'client_id' => (string) $c->config('client_id'), 'redirect_uri' => $redirectUri,
            'scope' => (string) ($c->config('scopes') ?: 'openid email profile'), 'state' => $state, 'nonce' => $nonce,
            'code_challenge' => $challenge, 'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
        $endpoint = (string) $doc['authorization_endpoint'];

        return $endpoint.(str_contains($endpoint, '?') ? '&' : '?').$query;
    }

    /**
     * Exchanges the authorization code for tokens.
     *
     * @param  array<string,mixed>  $doc
     * @return array<string,mixed>
     *
     * @throws SsoException
     */
    public function exchangeCode(ConnectorContext $c, array $doc, string $code, string $redirectUri, string $verifier): array
    {
        $form = ['grant_type' => 'authorization_code', 'code' => $code, 'redirect_uri' => $redirectUri, 'code_verifier' => $verifier];
        $headers = [];
        $secret = (string) $c->secret('client_secret', '');
        $methods = (array) ($doc['token_endpoint_auth_methods_supported'] ?? ['client_secret_basic']);
        if ($secret !== '' && in_array('client_secret_basic', $methods, true)) {
            $headers['Authorization'] = 'Basic '.base64_encode(rawurlencode((string) $c->config('client_id')).':'.rawurlencode($secret));
        } else {
            $form['client_id'] = (string) $c->config('client_id');
            if ($secret !== '') {
                $form['client_secret'] = $secret;
            }
        }
        try {
            $tokens = $this->http->postForm((string) $doc['token_endpoint'], $form, $headers, $this->allowPrivate($c));
        } catch (Throwable $e) {
            throw new SsoException('The identity provider could not be reached: '.$e->getMessage());
        }
        if (isset($tokens['error']) || empty($tokens['id_token'])) {
            throw new SsoException('The identity provider refused the sign-in'.(isset($tokens['error']) ? ' ('.preg_replace('/[^A-Za-z0-9_ -]/', '', (string) $tokens['error']).')' : '').'.');
        }

        return $tokens;
    }

    private function allowPrivate(ConnectorContext $c): bool
    {
        return (bool) $c->config('allow_private_network', false);
    }
}
