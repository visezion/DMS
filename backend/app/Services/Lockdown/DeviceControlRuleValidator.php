<?php

namespace App\Services\Lockdown;

/**
 * Validates the `config` of a `device_control` rule (USB / removable storage and device installation), mirroring the
 * agent (docs/strategy/APP_CONTROL_LOCKDOWN.md section 8).
 */
class DeviceControlRuleValidator
{
    public const RULE_TYPE = 'device_control';

    public const STORAGE_CLASSES = ['removable_disks', 'cd_dvd', 'floppy', 'tape', 'wpd'];
    public const STORAGE_MODES = ['allow', 'read_only', 'deny'];
    public const LISTS = ['deny_device_classes', 'deny_device_ids', 'deny_instance_ids', 'allow_device_classes', 'allow_device_ids', 'allow_instance_ids'];
    public const MAX_ITEMS = 200;

    /** Classes that can be allow-listed but never denied: the PC would lose input, display, disks, network or USB. */
    public const PROTECTED_CLASSES = [
        '{745a17a0-74d3-11d0-b6fe-00a0c90f57da}' => 'HIDClass',
        '{4d36e96b-e325-11ce-bfc1-08002be10318}' => 'Keyboard',
        '{4d36e96f-e325-11ce-bfc1-08002be10318}' => 'Mouse',
        '{36fc9e60-c465-11cf-8056-444553540000}' => 'USB (controllers and hubs)',
        '{4d36e967-e325-11ce-bfc1-08002be10318}' => 'DiskDrive',
        '{4d36e97b-e325-11ce-bfc1-08002be10318}' => 'SCSIAdapter',
        '{4d36e96a-e325-11ce-bfc1-08002be10318}' => 'hdc (disk controllers)',
        '{71a27cdd-812a-11d0-bec7-08002be2092f}' => 'Volume',
        '{4d36e97d-e325-11ce-bfc1-08002be10318}' => 'System',
        '{4d36e972-e325-11ce-bfc1-08002be10318}' => 'Net',
        '{4d36e968-e325-11ce-bfc1-08002be10318}' => 'Display',
        '{4d36e96e-e325-11ce-bfc1-08002be10318}' => 'Monitor',
    ];

    /**
     * @return array{valid:bool,errors:list<array{path:string,code:string,message:string}>}
     */
    public function validate(mixed $config): array
    {
        $errors = [];
        if (! is_array($config) || ($config !== [] && array_is_list($config))) {
            return ['valid' => false, 'errors' => [$this->error('config', 'invalid_type', 'Device control config must be a JSON object.')]];
        }
        foreach (array_keys($config) as $key) {
            if (! in_array($key, ['removable_storage', 'device_install'], true)) {
                $errors[] = $this->error((string) $key, 'unknown_key', sprintf('Unknown device_control setting "%s".', $key));
            }
        }

        $configured = 0;
        if (array_key_exists('removable_storage', $config)) {
            $storage = $config['removable_storage'];
            if (! is_array($storage) || ($storage !== [] && array_is_list($storage))) {
                $errors[] = $this->error('removable_storage', 'invalid_type', 'removable_storage must be an object.');
            } else {
                foreach ($storage as $key => $value) {
                    if ($key === 'deny_all') {
                        if (! is_bool($value)) {
                            $errors[] = $this->error('removable_storage.deny_all', 'invalid_type', 'deny_all must be true or false.');
                        }
                        $configured++;
                    } elseif (in_array($key, self::STORAGE_CLASSES, true)) {
                        if (! is_string($value) || ! in_array(strtolower($value), self::STORAGE_MODES, true)) {
                            $errors[] = $this->error("removable_storage.$key", 'invalid_value', "$key must be allow, read_only or deny.");
                        }
                        $configured++;
                    } else {
                        $errors[] = $this->error("removable_storage.$key", 'unknown_key', sprintf('Unknown removable_storage setting "%s".', $key));
                    }
                }
            }
        }

        if (array_key_exists('device_install', $config)) {
            $install = $config['device_install'];
            if (! is_array($install) || ($install !== [] && array_is_list($install))) {
                $errors[] = $this->error('device_install', 'invalid_type', 'device_install must be an object.');
            } else {
                foreach ($install as $key => $value) {
                    if (in_array($key, ['layered', 'retroactive'], true)) {
                        if (! is_bool($value)) {
                            $errors[] = $this->error("device_install.$key", 'invalid_type', "$key must be true or false.");
                        }
                        $configured++;
                    } elseif (in_array($key, self::LISTS, true)) {
                        $this->list($key, $value, $errors);
                        $configured++;
                    } else {
                        $errors[] = $this->error("device_install.$key", 'unknown_key', sprintf('Unknown device_install setting "%s".', $key));
                    }
                }
            }
        }

        if ($errors === [] && $configured === 0) {
            $errors[] = $this->error('config', 'empty', 'Nothing to configure: set removable_storage and/or device_install.');
        }

        return ['valid' => $errors === [], 'errors' => $errors];
    }

    public function firstError(mixed $config): ?string
    {
        $result = $this->validate($config);

        return $result['valid'] ? null : $result['errors'][0]['message'];
    }

    /**
     * @param  list<array{path:string,code:string,message:string}>  $errors
     */
    private function list(string $key, mixed $value, array &$errors): void
    {
        $path = "device_install.$key";
        if (! is_array($value) || ($value !== [] && ! array_is_list($value))) {
            $errors[] = $this->error($path, 'invalid_type', "$key must be a list.");

            return;
        }
        if (count($value) > self::MAX_ITEMS) {
            $errors[] = $this->error($path, 'too_many', "$key: at most ".self::MAX_ITEMS.' entries.');

            return;
        }
        foreach ($value as $i => $item) {
            $text = is_string($item) ? trim($item) : '';
            if ($text === '' || strlen($text) > 200 || preg_match('/[\x00-\x1f]/', $text) === 1) {
                $errors[] = $this->error("$path.$i", 'invalid_value', "$key: empty, too long or contains control characters.");
            } elseif (str_ends_with($key, '_classes')) {
                if (preg_match('/^\{[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}\}$/', $text) !== 1) {
                    $errors[] = $this->error("$path.$i", 'invalid_value', "\"$text\" is not a class GUID in braces.");
                } elseif (str_starts_with($key, 'deny_') && isset(self::PROTECTED_CLASSES[strtolower($text)])) {
                    $errors[] = $this->error("$path.$i", 'protected_class', 'Class '.self::PROTECTED_CLASSES[strtolower($text)].' cannot be denied: the PC would lose input, display, disks, network or USB.');
                }
            } elseif (str_contains($text, '*') || str_contains($text, '?')) {
                $errors[] = $this->error("$path.$i", 'invalid_value', 'Wildcards are not supported by Windows device installation restrictions.');
            }
        }
    }

    /**
     * @return array{path:string,code:string,message:string}
     */
    private function error(string $path, string $code, string $message): array
    {
        return ['path' => $path, 'code' => $code, 'message' => $message];
    }
}
