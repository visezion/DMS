<?php

namespace App\Services\Settings;

use App\Models\PlatformSetting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Throwable;

/**
 * DB-backed, typed platform settings. Replaces runtime edits of .env files.
 *
 * Only keys declared in DEFINITIONS can be read or written; values are validated against the declared type.
 * Secret settings are encrypted with the application key before they are stored.
 */
class SettingsService
{
    /**
     * type: bool|int|string|enum|datetime. A null default means "no value".
     *
     * @var array<string,array{type:string,default:mixed,values?:array<int,string>,min?:int,max?:int,secret?:bool}>
     */
    public const DEFINITIONS = [
        'device_auth.mode' => ['type' => 'enum', 'default' => null, 'values' => ['required', 'compat']],
        'device_auth.compat_until' => ['type' => 'datetime', 'default' => null],
        'auth.token_ttl_minutes' => ['type' => 'int', 'default' => 480, 'min' => 5, 'max' => 43200],
        'auth.api_token_max_ttl_days' => ['type' => 'int', 'default' => 365, 'min' => 1, 'max' => 3650],
        'app.url' => ['type' => 'string', 'default' => null],
        'app.force_debug_off' => ['type' => 'bool', 'default' => false],
        'session.secure_cookie' => ['type' => 'bool', 'default' => false],
        'security.break_glass_until' => ['type' => 'datetime', 'default' => null],
        'trust.root_offer_until' => ['type' => 'datetime', 'default' => null],
        // Agent code signing (docs/strategy/SETUP_AND_PKI.md): optional RFC 3161 timestamp server (empty = none), and the
        // retired certificate thumbprints (public values, comma separated) the agents remove after they run a build signed with the new one.
        'code_signing.timestamp_url' => ['type' => 'string', 'default' => null],
        'code_signing.retired_thumbprints' => ['type' => 'string', 'default' => null],
        // First-run setup wizard and internal PKI (docs/strategy/SETUP_AND_PKI.md). org.name / org.timezone are defined below.
        'setup.completed_at' => ['type' => 'datetime', 'default' => null],
        'setup.token_hash' => ['type' => 'string', 'default' => null, 'secret' => true],
        'setup.token_expires_at' => ['type' => 'datetime', 'default' => null],
        'setup.wizard_admin_id' => ['type' => 'int', 'default' => null, 'min' => 1],
        'server.public_urls' => ['type' => 'string', 'default' => null],
        'server.cert_hosts' => ['type' => 'string', 'default' => null],
        'pki.mode' => ['type' => 'enum', 'default' => null, 'values' => ['internal', 'imported', 'acme']],
        'agent_transport.mtls' => ['type' => 'enum', 'default' => 'off', 'values' => ['off', 'optional', 'required']],
        // Organization basics (Settings > Organization). Nothing here is required; empty means "not set".
        'org.name' => ['type' => 'string', 'default' => null],
        'org.support_contact' => ['type' => 'string', 'default' => null],
        'org.timezone' => ['type' => 'string', 'default' => null],
        'org.locale' => ['type' => 'string', 'default' => null],
        // Optional prefills for the network policy forms (replace the former hardcoded example addresses).
        'network.preset_dns_primary' => ['type' => 'string', 'default' => null],
        'network.preset_dns_secondary' => ['type' => 'string', 'default' => null],
        'network.preset_address' => ['type' => 'string', 'default' => null],
        'network.preset_gateway' => ['type' => 'string', 'default' => null],
    ];

    /** @var array<string,mixed>|null */
    private ?array $cache = null;

    public function has(string $key): bool
    {
        $this->assertKnown($key);

        return array_key_exists($key, $this->load());
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $definition = $this->assertKnown($key);
        $values = $this->load();

        if (array_key_exists($key, $values)) {
            return $values[$key];
        }

        return $default ?? $definition['default'];
    }

    public function set(string $key, mixed $value, ?int $updatedBy = null): void
    {
        $definition = $this->assertKnown($key);
        $normalized = $this->normalize($key, $definition, $value);
        $secret = (bool) ($definition['secret'] ?? false);
        $encoded = json_encode($normalized);

        PlatformSetting::query()->updateOrCreate(
            ['key' => $key],
            [
                'value' => $secret ? Crypt::encryptString((string) $encoded) : $encoded,
                'is_secret' => $secret,
                'updated_by' => $updatedBy,
            ]
        );

        $this->cache = null;
    }

    public function forget(string $key): void
    {
        $this->assertKnown($key);
        PlatformSetting::query()->where('key', $key)->delete();
        $this->cache = null;
    }

    public function flush(): void
    {
        $this->cache = null;
    }

    /**
     * @return array<string,mixed>
     */
    private function load(): array
    {
        if ($this->cache !== null) {
            return $this->cache;
        }

        $this->cache = [];
        try {
            if (! Schema::hasTable('platform_settings')) {
                return $this->cache;
            }

            foreach (PlatformSetting::query()->get() as $row) {
                $definition = self::DEFINITIONS[$row->key] ?? null;
                if ($definition === null) {
                    continue;
                }

                // One unreadable secret (APP_KEY changed, damaged row) only loses that setting, never the ones after it.
                try {
                    $raw = (string) $row->value;
                    if ($row->is_secret) {
                        $raw = Crypt::decryptString($raw);
                    }
                    $this->cache[$row->key] = json_decode($raw, true);
                } catch (Throwable $exception) {
                    report(new \RuntimeException("Platform setting [{$row->key}] could not be read; its default is used.", 0, $exception));
                }
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return $this->cache;
    }

    /**
     * @return array{type:string,default:mixed,values?:array<int,string>,min?:int,max?:int,secret?:bool}
     */
    private function assertKnown(string $key): array
    {
        if (! isset(self::DEFINITIONS[$key])) {
            throw new InvalidArgumentException("Unknown setting [{$key}].");
        }

        return self::DEFINITIONS[$key];
    }

    private function normalize(string $key, array $definition, mixed $value): mixed
    {
        switch ($definition['type']) {
            case 'bool':
                return filter_var($value, FILTER_VALIDATE_BOOL);
            case 'int':
                if (! is_numeric($value)) {
                    throw new InvalidArgumentException("Setting [{$key}] must be an integer.");
                }
                $int = (int) $value;
                if ($int < ($definition['min'] ?? PHP_INT_MIN) || $int > ($definition['max'] ?? PHP_INT_MAX)) {
                    throw new InvalidArgumentException("Setting [{$key}] is out of range.");
                }

                return $int;
            case 'enum':
                if (! in_array($value, $definition['values'] ?? [], true)) {
                    throw new InvalidArgumentException("Setting [{$key}] must be one of: ".implode(', ', $definition['values'] ?? []).'.');
                }

                return $value;
            case 'datetime':
                try {
                    return \Illuminate\Support\Carbon::parse((string) $value)->toIso8601String();
                } catch (Throwable) {
                    throw new InvalidArgumentException("Setting [{$key}] must be a date/time.");
                }
            default:
                if (! is_string($value) || strlen($value) > 2000) {
                    throw new InvalidArgumentException("Setting [{$key}] must be a string.");
                }

                return $value;
        }
    }
}
