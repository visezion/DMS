<?php

namespace App\Services\Identity\Lifecycle;

use App\Models\ControlPlaneSetting;
use Illuminate\Support\Facades\Validator;

/**
 * Settings of the account lifecycle (what DMS does in Samba AD when a person changes in OpenLDAP), stored per organisation in
 * control_plane_settings under "identity.lifecycle.*". Policies only; the accounts it uses live in the Samba AD connection.
 *
 *  mode   off: nothing runs. report: every run is a preview (nothing changes in AD). enforce: changes are made.
 */
class LifecycleSettings
{
    public const PREFIX = 'identity.lifecycle.';
    public const MODES = ['off', 'report', 'enforce'];

    public const DEFAULTS = [
        'mode' => 'report',
        'interval_minutes' => 15,
        'max_sync_age_hours' => 6,
        'reenable' => true,
        'move_disabled' => false,
        'quarantine_ou' => '',
        'orphan_action' => 'report',
        'orphan_grace_hours' => 24,
        'delete_after_days' => 0,
        'max_changes_per_run' => 25,
        'max_percent_per_run' => 10,
        'logoff_sessions' => true,
    ];

    /** @return array<string,mixed> */
    public function all(): array
    {
        $out = self::DEFAULTS;
        $rows = ControlPlaneSetting::query()->whereIn('key', array_map(fn ($k) => self::PREFIX.$k, array_keys(self::DEFAULTS)))->get();
        foreach ($rows as $row) {
            $key = substr((string) $row->key, strlen(self::PREFIX));
            if (is_array($row->value) && array_key_exists('value', $row->value)) {
                $out[$key] = $row->value['value'];
            }
        }

        return $out;
    }

    /**
     * @param  array<string,mixed>  $values  validated values
     * @return array{before:array<string,mixed>,after:array<string,mixed>} only the keys that changed
     */
    public function set(array $values): array
    {
        $current = $this->all();
        $before = [];
        $after = [];
        foreach ($values as $key => $value) {
            if (! array_key_exists($key, self::DEFAULTS) || $current[$key] === $value) {
                continue;
            }
            $before[$key] = $current[$key];
            $after[$key] = $value;
            ControlPlaneSetting::query()->updateOrCreate(['key' => self::PREFIX.$key], ['value' => ['value' => $value]]);
        }

        return ['before' => $before, 'after' => $after];
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function validate(array $input): array
    {
        $data = Validator::make($input, [
            'mode' => ['required', 'in:'.implode(',', self::MODES)],
            'interval_minutes' => ['required', 'integer', 'min:5', 'max:1440'],
            'max_sync_age_hours' => ['required', 'integer', 'min:1', 'max:168'],
            'quarantine_ou' => ['nullable', 'string', 'max:500', 'regex:/^OU=[^,]+(,(OU|DC)=[^,]+)+$/i'],
            'orphan_action' => ['required', 'in:report,disable'],
            'orphan_grace_hours' => ['required', 'integer', 'min:1', 'max:720'],
            'delete_after_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'max_changes_per_run' => ['required', 'integer', 'min:1', 'max:100000'],
            'max_percent_per_run' => ['required', 'integer', 'min:1', 'max:100'],
        ], [
            'quarantine_ou.regex' => 'The quarantine OU must be an OU DN, for example OU=Disabled,OU=DMS Managed Users,DC=example,DC=org.',
        ])->validate();

        return [
            'mode' => (string) $data['mode'],
            'interval_minutes' => (int) $data['interval_minutes'],
            'max_sync_age_hours' => (int) $data['max_sync_age_hours'],
            'reenable' => filter_var($input['reenable'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'move_disabled' => filter_var($input['move_disabled'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'quarantine_ou' => trim((string) ($data['quarantine_ou'] ?? '')),
            'orphan_action' => (string) $data['orphan_action'],
            'orphan_grace_hours' => (int) $data['orphan_grace_hours'],
            'delete_after_days' => (int) $data['delete_after_days'],
            'max_changes_per_run' => (int) $data['max_changes_per_run'],
            'max_percent_per_run' => (int) $data['max_percent_per_run'],
            'logoff_sessions' => filter_var($input['logoff_sessions'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }
}
