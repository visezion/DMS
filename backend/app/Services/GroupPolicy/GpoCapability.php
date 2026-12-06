<?php

namespace App\Services\GroupPolicy;

/** Whether this DMS server can change Group Policy, and if not, why (shown as a banner; write actions are refused). */
final class GpoCapability
{
    public const WINDOWS_SERVER = 'windows_server';
    public const CREDENTIALS_MISSING = 'credentials_missing';
    public const CONFIG_INVALID = 'config_invalid';
    public const SAMBA_TOOL_MISSING = 'samba_tool_missing';
    public const SSH_INCOMPLETE = 'ssh_incomplete';
    public const SSH_FAILED = 'ssh_failed';
    public const MODULE_OFF = 'module_off';
    public const LOCKED = 'locked';

    private const MESSAGES = [
        self::WINDOWS_SERVER => 'Changes to Group Policy run the Samba tools on the DMS server, which needs a Linux (Docker) DMS server. You can view Group Policy and PC reports here.',
        self::CREDENTIALS_MISSING => 'Add a Group Policy admin account to the Samba AD connection to make changes. You can view Group Policy and PC reports meanwhile.',
        self::CONFIG_INVALID => 'The Samba AD connection has an invalid realm, NetBIOS domain or domain controller name, so changes are off.',
        self::SAMBA_TOOL_MISSING => 'samba-tool was not found where the Samba AD connection runs it. Install the Samba tools (or rebuild the DMS Docker image) to make changes.',
        self::SSH_INCOMPLETE => 'The Samba AD connection runs samba-tool over SSH, but the SSH user and key/password are missing, or the host key is not trusted yet (Domain connection tab).',
        self::SSH_FAILED => 'DMS could not run samba-tool over SSH.',
        self::MODULE_OFF => 'Group Policy needs an enabled Samba AD connection.',
        self::LOCKED => 'Changes are locked: the Administrator password is not stored. Unlock with it to make changes; it is kept in your session only, for a few minutes.',
    ];

    private function __construct(public readonly bool $available, public readonly ?string $reason, public readonly string $message)
    {
    }

    public static function available(): self
    {
        return new self(true, null, 'Changes go to the domain controller with samba-tool.');
    }

    public static function unavailable(string $reason, ?string $detail = null): self
    {
        $message = self::MESSAGES[$reason] ?? self::MESSAGES[self::MODULE_OFF];

        return new self(false, $reason, $detail !== null && $detail !== '' ? $message.' '.$detail : $message);
    }
}
