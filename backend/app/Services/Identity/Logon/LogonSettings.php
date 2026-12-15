<?php

namespace App\Services\Identity\Logon;

use App\Models\ConnectorInstance;
use App\Models\ControlPlaneSetting;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Settings of the Windows sign-in feature, stored per organisation in control_plane_settings under "identity.logon.*" (same
 * storage as IdentitySettings). They hold SELECTIONS and POLICIES only: the OpenLDAP and Samba AD connections, including their
 * service-account passwords, live in Integrations (connector secrets, encrypted with APP_KEY). No key here may ever hold a
 * password or secret, and set() refuses such keys.
 */
class LogonSettings
{
    public const PREFIX = 'identity.logon.';

    public const DEFAULTS = [
        'ldap_connector_id' => '',
        'samba_connector_id' => '',
        'username_attribute' => 'uid',
        'attribute_map' => ['sAMAccountName' => 'uid', 'givenName' => 'givenName', 'sn' => 'sn', 'displayName' => 'cn', 'mail' => 'mail'],
        'auto_provisioning' => true,
        'rate_limit_user_per_min' => 5,
        'rate_limit_device_per_min' => 30,
        // deny: strict online (default). offline_grace: native fallback only for a user DMS verified on this PC within offline_grace_hours.
        // native: legacy and insecure (Windows signs in with AD's stale copy of the password when DMS cannot be reached).
        'on_bridge_unavailable' => 'deny',
        'offline_grace_hours' => 24,
        'bridge_timeout_ms' => 4000,
        'service_port' => 9443,
        'tile_label' => 'Sign in with your organization account',
        'tile_help' => '',
        'university_only' => false,
        'event_retention_days' => 90,
    ];

    public const AVAILABILITY_MODES = ['deny', 'offline_grace', 'native'];

    /** Any setting or attribute name matching this is refused: secrets do not belong in these settings. */
    private const SECRET_PATTERN = '/pass(word|wd|phrase)?|pwd|secret|credential|private.?key/i';

    /** @return array<string,mixed> */
    public function all(): array
    {
        $out = self::DEFAULTS;
        foreach (array_keys(self::DEFAULTS) as $key) {
            $row = ControlPlaneSetting::query()->find(self::PREFIX.$key);
            if ($row && is_array($row->value) && array_key_exists('value', $row->value)) {
                $out[$key] = $row->value['value'];
            }
        }

        return $out;
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    /** The stored mode, or deny when the stored value is unknown (a damaged or future value must never mean a weaker policy). */
    public function availabilityMode(): string
    {
        $mode = (string) $this->get('on_bridge_unavailable');

        return in_array($mode, self::AVAILABILITY_MODES, true) ? $mode : 'deny';
    }

    public function offlineGraceHours(): int
    {
        return max(1, min(720, (int) ($this->get('offline_grace_hours') ?? 24)));
    }

    public function retentionDays(): int
    {
        return max(1, min(3650, (int) $this->get('event_retention_days')));
    }

    /** True when a setting key or attribute name looks like it would carry a password or secret. */
    public static function looksSecret(string $name): bool
    {
        return preg_match(self::SECRET_PATTERN, $name) === 1;
    }

    /**
     * @param  array<string,mixed>  $values  validated, typed values
     * @return array{before:array<string,mixed>,after:array<string,mixed>} only the keys that changed
     */
    public function set(array $values): array
    {
        $current = $this->all();
        $before = [];
        $after = [];
        foreach ($values as $key => $value) {
            if (! is_string($key) || self::looksSecret($key)) {
                throw ValidationException::withMessages(['settings' => 'Passwords and secrets are never stored in these settings; the directory accounts are set in Integrations.']);
            }
            if (! array_key_exists($key, self::DEFAULTS)) {
                throw ValidationException::withMessages(['settings' => 'Unknown setting: '.$key]);
            }
            if ($current[$key] === $value) {
                continue;
            }
            $before[$key] = $current[$key];
            $after[$key] = $value;
            ControlPlaneSetting::query()->updateOrCreate(['key' => self::PREFIX.$key], ['value' => ['value' => $value]]);
        }

        return ['before' => $before, 'after' => $after];
    }

    /**
     * Validates the form (or API) input and returns typed values. The attribute map may be given as text (one "a=b" per line).
     *
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function validate(array $input): array
    {
        foreach (array_keys($input) as $key) {
            if (is_string($key) && self::looksSecret($key)) {
                throw ValidationException::withMessages(['settings' => 'Passwords and secrets are never stored in these settings; the directory accounts are set in Integrations.']);
            }
        }

        $map = $this->parseMap($input['attribute_map'] ?? []);
        foreach ($map as $ad => $ldap) {
            if (self::looksSecret((string) $ad) || self::looksSecret((string) $ldap)) {
                throw ValidationException::withMessages(['attribute_map' => 'Password attributes cannot be mapped; passwords are checked by the service and never copied.']);
            }
        }

        $attr = '/^[A-Za-z][A-Za-z0-9-]{0,63}$/';
        $data = Validator::make($input, [
            'ldap_connector_id' => ['nullable', 'uuid'],
            'samba_connector_id' => ['nullable', 'uuid'],
            'username_attribute' => ['required', 'string', 'regex:'.$attr],
            'rate_limit_user_per_min' => ['required', 'integer', 'min:1', 'max:600'],
            'rate_limit_device_per_min' => ['required', 'integer', 'min:1', 'max:6000'],
            'on_bridge_unavailable' => ['required', 'in:'.implode(',', self::AVAILABILITY_MODES)],
            'offline_grace_hours' => ['nullable', 'integer', 'min:1', 'max:720'],
            // The insecure legacy mode needs a deliberate, explicit confirmation; the confirmation itself is not stored.
            'confirm_insecure_native' => ['accepted_if:on_bridge_unavailable,native'],
            'bridge_timeout_ms' => ['required', 'integer', 'min:500', 'max:30000'],
            'service_port' => ['required', 'integer', 'min:1024', 'max:65535'],
            'tile_label' => ['required', 'string', 'max:60', 'regex:/^[^\x00-\x1f]*$/'],
            'tile_help' => ['nullable', 'string', 'max:300', 'regex:/^[^\x00-\x1f]*$/'],
            'event_retention_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'university_only' => ['nullable', 'boolean'],
        ], [
            'confirm_insecure_native.accepted_if' => 'Tick the confirmation to use the insecure native fallback, or choose Deny or Offline grace.',
        ])->validate();
        $universityOnly = filter_var($data['university_only'] ?? false, FILTER_VALIDATE_BOOLEAN);

        foreach ($map as $ad => $ldap) {
            if (preg_match($attr, (string) $ad) !== 1 || preg_match($attr, (string) $ldap) !== 1) {
                throw ValidationException::withMessages(['attribute_map' => 'Each line is "directory attribute = LDAP attribute", for example sAMAccountName=uid.']);
            }
        }
        if (count($map) > 40) {
            throw ValidationException::withMessages(['attribute_map' => 'At most 40 attribute mappings.']);
        }

        $ldapId = (string) ($data['ldap_connector_id'] ?? '');
        $sambaId = (string) ($data['samba_connector_id'] ?? '');
        $this->assertConnector($ldapId, 'ldap', 'ldap_connector_id');
        $this->assertConnector($sambaId, 'samba_ad', 'samba_connector_id');

        return [
            'ldap_connector_id' => $ldapId,
            'samba_connector_id' => $sambaId,
            'username_attribute' => (string) $data['username_attribute'],
            'attribute_map' => $map,
            'auto_provisioning' => filter_var($input['auto_provisioning'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'rate_limit_user_per_min' => (int) $data['rate_limit_user_per_min'],
            'rate_limit_device_per_min' => (int) $data['rate_limit_device_per_min'],
            'on_bridge_unavailable' => (string) $data['on_bridge_unavailable'],
            'offline_grace_hours' => (int) ($data['offline_grace_hours'] ?? self::DEFAULTS['offline_grace_hours']),
            'bridge_timeout_ms' => (int) $data['bridge_timeout_ms'],
            'service_port' => (int) $data['service_port'],
            'tile_label' => trim((string) $data['tile_label']),
            'tile_help' => trim((string) ($data['tile_help'] ?? '')),
            'university_only' => $universityOnly,
            'event_retention_days' => (int) $data['event_retention_days'],
        ];
    }

    /** The selected Integrations instance must exist in this organisation and be of the expected connector. */
    private function assertConnector(string $id, string $connector, string $field): void
    {
        if ($id === '') {
            return;
        }
        $ok = ConnectorInstance::query()->whereKey($id)->where('connector', $connector)->exists();
        if (! $ok) {
            throw ValidationException::withMessages([$field => 'Choose one of the configured '.($connector === 'ldap' ? 'directory server (LDAP)' : 'Samba AD').' connections from Integrations.']);
        }
    }

    /** @return array<string,string> */
    private function parseMap(mixed $value): array
    {
        if (is_array($value)) {
            $pairs = [];
            foreach ($value as $k => $v) {
                $pairs[(string) $k] = trim((string) $v);
            }

            return $pairs;
        }
        $out = [];
        foreach (preg_split('/\r\n|\r|\n/', (string) $value) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode('=', $line, 2));
            if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
                throw ValidationException::withMessages(['attribute_map' => 'Each line is "directory attribute = LDAP attribute", for example sAMAccountName=uid.']);
            }
            $out[$parts[0]] = $parts[1];
        }

        return $out;
    }
}
