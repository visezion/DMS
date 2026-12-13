<?php

namespace Tests\Feature\Web;

use Illuminate\Contracts\Debug\ExceptionHandler;
use ReflectionProperty;
use Tests\TestCase;

/**
 * A validation failure flashes the old input into the session. Secret fields of the integration forms (config[...]
 * fields the connectors mark x-secret) and backup storage credential values must never be part of it.
 */
class SecretInputNotFlashedTest extends TestCase
{
    public function test_every_secret_connector_field_and_backup_credential_is_kept_out_of_the_flashed_input(): void
    {
        $handler = $this->app->make(ExceptionHandler::class);
        $property = new ReflectionProperty($handler, 'dontFlash');
        $dontFlash = (array) $property->getValue($handler);

        $secretKeys = [];
        foreach (glob(app_path('Integrations/Connectors/*.php')) ?: [] as $file) {
            $source = (string) file_get_contents($file);
            // Both styles used by the connectors: 'key' => [... 'x-secret' => true ...] and 'key' => $s('Label', n, [... 'x-secret' => true ...]).
            preg_match_all("/'([a-z_]+)'\s*=>\s*(?:\[[^\[\]]*|\\\$s\([^\[\]]*\[[^\[\]]*)'x-secret'\s*=>\s*true/s", $source, $matches);
            foreach ($matches[1] as $key) {
                $secretKeys[$key] = true;
            }
        }

        $this->assertNotEmpty($secretKeys);
        foreach (array_keys($secretKeys) as $key) {
            $this->assertContains('config.'.$key, $dontFlash, "config.$key is a secret connector field and must be in dontFlash (bootstrap/app.php).");
        }
        $this->assertContains('env_values', $dontFlash);
    }
}
