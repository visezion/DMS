<?php

namespace App\Integrations\Connectors\Oidc;

/**
 * Network seam for the OIDC connector (discovery, JWKS, token endpoint). Production uses HttpOidcTransport; tests bind a fake.
 */
interface OidcTransport
{
    /**
     * @return array<string,mixed> decoded JSON object
     *
     * @throws \RuntimeException on transport errors, non-2xx answers or non-JSON bodies
     */
    public function getJson(string $url, bool $allowPrivate): array;

    /**
     * @param  array<string,string>  $form
     * @param  array<string,string>  $headers
     * @return array<string,mixed> decoded JSON object (an OAuth error object is returned as such, not thrown)
     *
     * @throws \RuntimeException on transport errors or non-JSON bodies
     */
    public function postForm(string $url, array $form, array $headers, bool $allowPrivate): array;
}
