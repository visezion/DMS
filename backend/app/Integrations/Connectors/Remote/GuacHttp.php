<?php

namespace App\Integrations\Connectors\Remote;

/**
 * One HTTP call to the Guacamole REST API. A seam so tests need no network.
 */
interface GuacHttp
{
    /**
     * @param  array<string,string>  $headers
     * @param  array<string,mixed>|null  $json  JSON body (PATCH/POST/PUT)
     * @param  array<string,string>|null  $form  form body (token request)
     * @return array{status:int,body:array<mixed>|null}
     *
     * @throws \RuntimeException when the server cannot be reached
     */
    public function send(string $method, string $url, array $headers, ?array $json, ?array $form, bool $allowPrivate): array;
}
