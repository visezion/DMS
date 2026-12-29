<?php

namespace App\Services\Policies;

use App\Models\Policy;
use App\Models\User;
use App\Support\Admin\ReadsControlPlaneSettings;
use Illuminate\Support\Facades\Cache;

class PolicyCatalogService
{
    use ReadsControlPlaneSettings;

    /**
     * The presets DMS ships, exactly as shipped (no stored overrides, no custom presets). The command classifier
     * takes its "vetted" command texts from here, so editing a preset in the settings never makes new text vetted.
     *
     * @return array<int,array<string,mixed>>
     */
    public function shippedDefaults(): array
    {
        return [
            ['key' => 'block_usb_storage', 'label' => 'Block USB Storage', 'name' => 'Block USB Storage', 'slug' => 'security-usb-storage-block', 'category' => 'security/device_control', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SYSTEM\\CurrentControlSet\\Services\\USBSTOR', 'name' => 'Start', 'type' => 'DWORD', 'value' => 4], 'source' => 'default'],
            ['key' => 'allow_usb_storage', 'label' => 'Allow USB Storage', 'name' => 'Allow USB Storage', 'slug' => 'security-usb-storage-allow', 'category' => 'security/device_control', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SYSTEM\\CurrentControlSet\\Services\\USBSTOR', 'name' => 'Start', 'type' => 'DWORD', 'value' => 3], 'source' => 'default'],
            ['key' => 'enforce_firewall', 'label' => 'Enforce Firewall', 'name' => 'Enforce Firewall', 'slug' => 'security-firewall-enforce', 'category' => 'security/network', 'rule_type' => 'firewall', 'rule_json' => ['enabled' => true, 'profiles' => ['domain', 'private', 'public']], 'remove_mode' => 'json', 'remove_rules' => [['type' => 'firewall', 'config' => ['enabled' => false], 'enforce' => true]], 'source' => 'default'],
            ['key' => 'dns_static_servers', 'label' => 'DNS: Static Servers (edit first)', 'name' => 'DNS Static Servers', 'slug' => 'network-dns-static-servers', 'category' => 'security/network', 'rule_type' => 'dns', 'rule_json' => ['interface_alias' => 'Ethernet', 'mode' => 'static', 'servers' => ['10.0.0.10', '10.0.0.11']], 'remove_mode' => 'auto', 'remove_rules' => [['type' => 'dns', 'config' => ['interface_alias' => 'Ethernet', 'mode' => 'automatic'], 'enforce' => true]], 'source' => 'default'],
            ['key' => 'ipv4_static_address', 'label' => 'IPv4: Static Address (edit first)', 'name' => 'IPv4 Static Address', 'slug' => 'network-ipv4-static-address', 'category' => 'security/network', 'rule_type' => 'network_adapter', 'rule_json' => ['interface_alias' => 'Ethernet', 'ipv4_mode' => 'static', 'address' => '10.0.0.25', 'prefix_length' => 24, 'gateway' => '10.0.0.1'], 'remove_mode' => 'auto', 'remove_rules' => [['type' => 'network_adapter', 'config' => ['interface_alias' => 'Ethernet', 'ipv4_mode' => 'dhcp'], 'enforce' => true]], 'source' => 'default'],
            ['key' => 'require_bitlocker', 'label' => 'Require BitLocker', 'name' => 'Require BitLocker', 'slug' => 'security-bitlocker-required', 'category' => 'security/encryption', 'rule_type' => 'bitlocker', 'rule_json' => ['drive' => 'C:', 'required' => true], 'remove_mode' => 'command', 'remove_rules' => [['type' => 'command', 'config' => ['command' => 'powershell.exe -NoProfile -Command "Write-Output BitLocker baseline removed from DMS policy profile"'], 'enforce' => true]], 'source' => 'default'],
            ['key' => 'local_admins_baseline', 'label' => 'Local Admin Baseline', 'name' => 'Local Admin Group Baseline', 'slug' => 'security-local-admins-baseline', 'category' => 'security/local_accounts', 'rule_type' => 'local_group', 'rule_json' => ['group' => 'Administrators', 'allowed_members' => ['Administrator', 'CHANGE-ME\\IT-Admins']], 'source' => 'default'],
            ['key' => 'windows_update_business', 'label' => 'Windows Update Hours', 'name' => 'Windows Update Active Hours', 'slug' => 'update-active-hours', 'category' => 'update/windows_update', 'rule_type' => 'windows_update', 'rule_json' => ['active_hours_start' => 8, 'active_hours_end' => 17], 'remove_mode' => 'json', 'remove_rules' => [['type' => 'windows_update', 'config' => ['active_hours_start' => 8, 'active_hours_end' => 17], 'enforce' => true]], 'source' => 'default'],
            ['key' => 'time_sync_baseline', 'label' => 'Time Sync: Domain or Internet Time', 'name' => 'Time Sync Baseline', 'slug' => 'ops-time-sync-baseline', 'category' => 'operations/time', 'rule_type' => 'time', 'rule_json' => ['sync_mode' => 'all', 'resync' => true], 'remove_mode' => 'json', 'remove_rules' => [['type' => 'time', 'config' => ['sync_mode' => 'all'], 'enforce' => true]], 'source' => 'default'],
            ['key' => 'baseline_lab_core', 'label' => 'Baseline: Lab Core Integrity', 'name' => 'Lab Core Integrity Baseline', 'slug' => 'baseline-lab-core-integrity', 'category' => 'operations/baseline', 'rule_type' => 'baseline_profile', 'rule_json' => ['critical_files' => [['path' => 'C:\\Windows\\System32\\notepad.exe', 'exists' => true]], 'registry_values' => [['path' => 'HKLM\\SYSTEM\\CurrentControlSet\\Services\\USBSTOR', 'name' => 'Start', 'type' => 'DWORD', 'value' => 4]], 'services' => [['name' => 'wuauserv', 'status' => 'running', 'ensure' => 'present']], 'installed_packages' => [['name' => 'Microsoft Edge', 'ensure' => 'present', 'match' => 'contains']], 'auto_remediate' => false, 'remediation_rules' => [['type' => 'registry', 'config' => ['path' => 'HKLM\\SYSTEM\\CurrentControlSet\\Services\\USBSTOR', 'name' => 'Start', 'type' => 'DWORD', 'value' => 4], 'enforce' => true]]], 'source' => 'default'],
            [
                'key' => 'fast_reboot_restore_mode',
                'label' => 'Fast Reboot Restore Mode',
                'name' => 'Fast Reboot Restore Mode',
                'slug' => 'ops-fast-reboot-restore-mode',
                'category' => 'operations/restore',
                'rule_type' => 'reboot_restore_mode',
                'rule_json' => [
                    'enabled' => true,
                    'persistent' => true,
                    'profile' => 'lab_fast',
                    'clean_downloads' => true,
                    'clean_user_temp' => true,
                    'clean_windows_temp' => true,
                    'clean_dms_staging' => true,
                    'clean_desktop' => false,
                    'clean_documents' => false,
                    'clean_recycle_bin' => false,
                    'reboot_now' => false,
                ],
                'remove_mode' => 'auto',
                'remove_rules' => [[
                    'type' => 'reboot_restore_mode',
                    'config' => ['ensure' => 'absent', 'enabled' => false, 'persistent' => false, 'remove_pending' => true],
                    'enforce' => true,
                ]],
                'source' => 'default',
            ],
            ['key' => 'disable_cmd', 'label' => 'Disable CMD', 'name' => 'Disable Command Prompt', 'slug' => 'security-disable-cmd', 'category' => 'security/endpoint_hardening', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows\\System', 'name' => 'DisableCMD', 'type' => 'DWORD', 'value' => 1], 'source' => 'default'],
            ['key' => 'disable_control_panel', 'label' => 'Disable Control Panel', 'name' => 'Disable Control Panel', 'slug' => 'security-disable-control-panel', 'category' => 'security/endpoint_hardening', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\Explorer', 'name' => 'NoControlPanel', 'type' => 'DWORD', 'value' => 1], 'source' => 'default'],
            ['key' => 'kiosk_applocker_service_enforced', 'label' => 'Kiosk: Enforce AppLocker Service', 'name' => 'Kiosk - Enforce AppLocker Service', 'slug' => 'kiosk-enforce-applocker-service', 'category' => 'education/application_control', 'rule_type' => 'command', 'rule_json' => ['command' => 'powershell.exe -NoProfile -Command "sc.exe config AppIDSvc start= auto | Out-Null; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }; Start-Service AppIDSvc -ErrorAction SilentlyContinue"'], 'remove_mode' => 'json', 'remove_rules' => [['type' => 'registry', 'config' => ['path' => 'HKLM\\SYSTEM\\CurrentControlSet\\Services\\AppIDSvc', 'name' => 'Start', 'type' => 'DWORD', 'value' => 3], 'enforce' => true]], 'source' => 'default'],
            ['key' => 'kiosk_shell_explorer_only', 'label' => 'Kiosk: Lock Shell to Explorer', 'name' => 'Kiosk - Shell Lock (Explorer)', 'slug' => 'kiosk-shell-lock-explorer', 'category' => 'education/lab_lockdown', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows NT\\CurrentVersion\\Winlogon', 'name' => 'Shell', 'type' => 'STRING', 'value' => 'explorer.exe'], 'source' => 'default'],
            ['key' => 'disable_rdp', 'label' => 'Disable RDP', 'name' => 'Disable Remote Desktop', 'slug' => 'security-disable-rdp', 'category' => 'security/remote_access', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SYSTEM\\CurrentControlSet\\Control\\Terminal Server', 'name' => 'fDenyTSConnections', 'type' => 'DWORD', 'value' => 1], 'source' => 'default'],
            ['key' => 'enable_rdp', 'label' => 'Enable RDP', 'name' => 'Enable Remote Desktop', 'slug' => 'security-enable-rdp', 'category' => 'security/remote_access', 'rule_type' => 'remote_desktop', 'rule_json' => ['enabled' => true, 'allow_from' => ['localsubnet']], 'source' => 'default'],
            ['key' => 'disable_autoplay', 'label' => 'Disable AutoPlay', 'name' => 'Disable AutoPlay', 'slug' => 'security-disable-autoplay', 'category' => 'security/device_control', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\Explorer', 'name' => 'NoDriveTypeAutoRun', 'type' => 'DWORD', 'value' => 255], 'source' => 'default'],
            ['key' => 'disable_guest_account', 'label' => 'Disable Guest Account', 'name' => 'Disable Local Guest Account', 'slug' => 'security-disable-guest-account', 'category' => 'security/local_accounts', 'rule_type' => 'command', 'rule_json' => ['command' => 'powershell.exe -NoProfile -Command "Get-LocalUser | Where-Object { $_.SID.Value -like \'*-501\' } | Disable-LocalUser"'], 'source' => 'default'],
            ['key' => 'enforce_uac', 'label' => 'Enforce UAC', 'name' => 'Enforce UAC Prompting', 'slug' => 'security-enforce-uac', 'category' => 'security/endpoint_hardening', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\System', 'name' => 'EnableLUA', 'type' => 'DWORD', 'value' => 1], 'source' => 'default'],
            ['key' => 'disable_powershell_v2', 'label' => 'Disable PowerShell v2', 'name' => 'Disable PowerShell v2 Engine', 'slug' => 'security-disable-powershell-v2', 'category' => 'security/endpoint_hardening', 'rule_type' => 'command', 'rule_json' => ['command' => 'powershell.exe -NoProfile -Command "try { $f = Get-WindowsOptionalFeature -Online -FeatureName MicrosoftWindowsPowerShellV2Root -ErrorAction Stop } catch { $f = $null }; if ($f -and $f.State -ne \'Disabled\') { Disable-WindowsOptionalFeature -Online -FeatureName MicrosoftWindowsPowerShellV2Root -NoRestart | Out-Null }"'], 'source' => 'default'],
            ['key' => 'defender_realtime_on', 'label' => 'Defender Realtime On', 'name' => 'Enable Defender Realtime Protection', 'slug' => 'security-defender-realtime-on', 'category' => 'security/antimalware', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows Defender\\Real-Time Protection', 'name' => 'DisableRealtimeMonitoring', 'type' => 'DWORD', 'value' => 0], 'source' => 'default'],
            ['key' => 'defender_cloud_on', 'label' => 'Defender Cloud Protection', 'name' => 'Enable Defender Cloud Protection', 'slug' => 'security-defender-cloud-protection', 'category' => 'security/antimalware', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows Defender\\Spynet', 'name' => 'SpynetReporting', 'type' => 'DWORD', 'value' => 2], 'source' => 'default'],
            ['key' => 'disable_smbv1', 'label' => 'Disable SMBv1', 'name' => 'Disable SMBv1 Protocol', 'slug' => 'security-disable-smbv1', 'category' => 'security/network', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SYSTEM\\CurrentControlSet\\Services\\LanmanServer\\Parameters', 'name' => 'SMB1', 'type' => 'DWORD', 'value' => 0], 'source' => 'default'],
            ['key' => 'lock_screen_timeout', 'label' => 'Lock Screen Timeout', 'name' => 'Set Lock Screen Timeout', 'slug' => 'security-lock-screen-timeout', 'category' => 'security/endpoint_hardening', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\System', 'name' => 'InactivityTimeoutSecs', 'type' => 'DWORD', 'value' => 900], 'source' => 'default'],
            ['key' => 'disable_telemetry', 'label' => 'Limit Telemetry', 'name' => 'Set Windows Telemetry to Security', 'slug' => 'security-limit-telemetry', 'category' => 'security/privacy', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows\\DataCollection', 'name' => 'AllowTelemetry', 'type' => 'DWORD', 'value' => 0], 'source' => 'default'],
            ['key' => 'recurring_power_schedule', 'label' => 'Recurring Power Schedule (Daily Shutdown)', 'name' => 'Recurring Power Schedule', 'slug' => 'ops-recurring-power-schedule', 'category' => 'operations/maintenance', 'rule_type' => 'scheduled_task', 'rule_json' => ['task_name' => 'DmsRecurringPowerSchedule', 'ensure' => 'present', 'schedule' => 'daily', 'time' => '23:00', 'command' => 'shutdown.exe /s /t 60 /f /c "Scheduled power off"'], 'source' => 'default'],
            ['key' => 'weekly_reboot_task', 'label' => 'Weekly Reboot Task', 'name' => 'Weekly Maintenance Reboot', 'slug' => 'ops-weekly-reboot-task', 'category' => 'operations/maintenance', 'rule_type' => 'scheduled_task', 'rule_json' => ['task_name' => 'WeeklyMaintenanceReboot', 'ensure' => 'present', 'schedule' => 'weekly', 'time' => '04:00', 'command' => 'shutdown.exe /r /t 60 /c "Scheduled maintenance reboot"'], 'source' => 'default'],
            ['key' => 'daily_disk_cleanup', 'label' => 'Daily Disk Cleanup', 'name' => 'Daily Temp Cleanup Task', 'slug' => 'ops-daily-temp-cleanup', 'category' => 'operations/maintenance', 'rule_type' => 'scheduled_task', 'rule_json' => ['task_name' => 'DailyTempCleanup', 'ensure' => 'present', 'schedule' => 'daily', 'time' => '02:30', 'command' => 'powershell.exe -NoProfile -Command "Get-ChildItem $env:TEMP -Recurse -ErrorAction SilentlyContinue | Remove-Item -Force -Recurse -ErrorAction SilentlyContinue"'], 'source' => 'default'],
            ['key' => 'lab_exam_mode_cmd_off', 'label' => 'Lab Strict Mode: Disable CMD', 'name' => 'Lab Strict Mode - Disable CMD', 'slug' => 'lab-exam-disable-cmd', 'category' => 'education/lab_lockdown', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows\\System', 'name' => 'DisableCMD', 'type' => 'DWORD', 'value' => 1], 'source' => 'default'],
            ['key' => 'lab_exam_mode_taskmgr_off', 'label' => 'Lab Strict Mode: Disable Task Manager', 'name' => 'Lab Strict Mode - Disable Task Manager', 'slug' => 'lab-exam-disable-taskmgr', 'category' => 'education/lab_lockdown', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\System', 'name' => 'DisableTaskMgr', 'type' => 'DWORD', 'value' => 1], 'source' => 'default'],
            ['key' => 'lab_exam_mode_regedit_off', 'label' => 'Lab Strict Mode: Disable Registry Editor', 'name' => 'Lab Strict Mode - Disable Regedit', 'slug' => 'lab-exam-disable-regedit', 'category' => 'education/lab_lockdown', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\System', 'name' => 'DisableRegistryTools', 'type' => 'DWORD', 'value' => 1], 'source' => 'default'],
            ['key' => 'lab_exam_mode_cp_off', 'label' => 'Lab Strict Mode: Disable Control Panel', 'name' => 'Lab Strict Mode - Disable Control Panel', 'slug' => 'lab-exam-disable-control-panel', 'category' => 'education/lab_lockdown', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\Explorer', 'name' => 'NoControlPanel', 'type' => 'DWORD', 'value' => 1], 'source' => 'default'],
            ['key' => 'lab_hide_drives', 'label' => 'Lab: Hide Local Drives', 'name' => 'Lab - Hide Local Drives in Explorer', 'slug' => 'lab-hide-local-drives', 'category' => 'education/lab_lockdown', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\Explorer', 'name' => 'NoDrives', 'type' => 'DWORD', 'value' => 67108863], 'source' => 'default'],
            ['key' => 'lab_disable_store', 'label' => 'Lab: Disable Microsoft Store', 'name' => 'Lab - Disable Microsoft Store', 'slug' => 'lab-disable-microsoft-store', 'category' => 'education/application_control', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Policies\\Microsoft\\WindowsStore', 'name' => 'RemoveWindowsStore', 'type' => 'DWORD', 'value' => 1], 'source' => 'default'],
            ['key' => 'lab_disable_consumer_features', 'label' => 'Lab: Disable Consumer Features', 'name' => 'Lab - Disable Consumer Experience', 'slug' => 'lab-disable-consumer-features', 'category' => 'education/application_control', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Policies\\Microsoft\\Windows\\CloudContent', 'name' => 'DisableWindowsConsumerFeatures', 'type' => 'DWORD', 'value' => 1], 'source' => 'default'],
            ['key' => 'lab_clear_temp_on_boot', 'label' => 'Lab: Cleanup Temp on Startup', 'name' => 'Lab - Startup Temp Cleanup', 'slug' => 'lab-startup-temp-cleanup', 'category' => 'education/shared_device', 'rule_type' => 'scheduled_task', 'rule_json' => ['task_name' => 'LabStartupTempCleanup', 'ensure' => 'present', 'schedule' => 'onstart', 'command' => 'powershell.exe -NoProfile -Command "Get-ChildItem C:\\Windows\\Temp -Recurse -ErrorAction SilentlyContinue | Remove-Item -Force -Recurse -ErrorAction SilentlyContinue"'], 'source' => 'default'],
            ['key' => 'lab_daily_user_profile_cleanup', 'label' => 'Lab: Daily Profile Cleanup', 'name' => 'Lab - Daily Profile Cache Cleanup', 'slug' => 'lab-daily-profile-cleanup', 'category' => 'education/shared_device', 'rule_type' => 'scheduled_task', 'rule_json' => ['task_name' => 'LabDailyProfileCleanup', 'ensure' => 'present', 'schedule' => 'daily', 'time' => '01:30', 'command' => 'powershell.exe -NoProfile -Command "Get-ChildItem C:\\Users -Directory | Where-Object Name -notmatch \'^(Public|Default.*|Administrator)$\' | ForEach-Object { Remove-Item (Join-Path $_.FullName \'AppData\\Local\\Temp\\*\') -Recurse -Force -ErrorAction Ignore }"'], 'source' => 'default'],
            ['key' => 'lab_maintenance_window_updates', 'label' => 'Lab: No Update Restarts in Session Hours', 'name' => 'Lab - Update Restarts Outside 07:00-18:00', 'slug' => 'lab-overnight-update-window', 'category' => 'education/maintenance', 'rule_type' => 'windows_update', 'rule_json' => ['active_hours_start' => 7, 'active_hours_end' => 18], 'remove_mode' => 'json', 'remove_rules' => [['type' => 'windows_update', 'config' => ['active_hours_start' => 8, 'active_hours_end' => 17], 'enforce' => true]], 'source' => 'default'],
            ['key' => 'lab_firewall_strict', 'label' => 'Lab: Strict Firewall', 'name' => 'Lab - Strict Firewall Baseline', 'slug' => 'lab-firewall-strict-baseline', 'category' => 'education/network_security', 'rule_type' => 'firewall', 'rule_json' => ['enabled' => true, 'profiles' => ['domain', 'private', 'public']], 'remove_mode' => 'json', 'remove_rules' => [['type' => 'firewall', 'config' => ['enabled' => false], 'enforce' => true]], 'source' => 'default'],
            ['key' => 'lab_local_admin_restriction', 'label' => 'Lab: Restrict Local Admins', 'name' => 'Lab - Local Admin Restriction', 'slug' => 'lab-restrict-local-admins', 'category' => 'education/local_accounts', 'rule_type' => 'local_group', 'rule_json' => ['group' => 'Administrators', 'allowed_members' => ['Administrator', 'CHANGE-ME\\Lab-IT-Admins']], 'remove_mode' => 'json', 'remove_rules' => [['type' => 'local_group', 'config' => ['group' => 'Administrators', 'ensure' => 'absent', 'restore_previous' => true, 'strict_restore' => true], 'enforce' => true]], 'source' => 'default'],
            ['key' => 'lab_non_persistent_uwf_enable', 'label' => 'Older UWF setup (agent only)','name' => 'Non-Persistent Lab - Enable UWF Protection', 'slug' => 'lab-non-persistent-enable-uwf', 'category' => 'education/non_persistent', 'rule_type' => 'uwf', 'rule_json' => ['ensure' => 'present', 'enable_feature' => true, 'enable_filter' => true, 'protect_volume' => true, 'volume' => 'C:', 'reboot_now' => true, 'reboot_if_pending' => true, 'max_reboot_attempts' => 2, 'reboot_cooldown_minutes' => 30, 'reboot_command' => 'shutdown.exe /r /t 30 /c "Enabling UWF protection"', 'file_exclusions' => ['C:\\ProgramData\\DMS\\State', 'C:\\ProgramData\\DMS\\Logs', 'C:\\ProgramData\\DMS\\Uwf', 'C:\\ProgramData\\DMS\\Agent\\state'], 'registry_exclusions' => ['HKLM\\SOFTWARE\\DMS'], 'fail_on_unsupported_edition' => false], 'source' => 'default'],
            ['key' => 'workstation_protection_baseline', 'label' => 'Microsoft UWF: Freeze C:', 'name' => 'Workstation Protection Baseline (Microsoft UWF)', 'slug' => 'workstation-protection-baseline', 'category' => 'education/non_persistent', 'rule_type' => 'workstation_protection', 'rule_json' => ['provider' => 'uwf', 'volumes' => [['volume' => 'C:', 'protect' => true]], 'overlay' => ['type' => 'disk', 'max_size_mb' => 4096, 'warning_threshold_mb' => 3072, 'critical_threshold_mb' => 3584], 'exclusion_presets' => ['dms_agent_state', 'domain_trust'], 'disable_fast_startup' => true, 'initial_mode' => 'frozen'], 'description' => 'Configures Microsoft UWF (restore-on-restart) for C: with a disk overlay, on editions that include UWF (Enterprise, Education, IoT; not Pro). Configuration only: it never changes the current freeze/thaw mode of an initialized engine.', 'applies_to' => 'both', 'source' => 'default'],
            ['key' => 'workstation_protection_vhdx', 'label' => 'DMS Native Protection: freeze C:', 'name' => 'DMS Native Protection (experimental): freeze C:', 'slug' => 'workstation-protection-native-vhdx', 'category' => 'education/non_persistent', 'rule_type' => 'workstation_protection', 'rule_json' => ['provider' => 'vhdx', 'volumes' => [['volume' => 'C:', 'protect' => true]], 'baseline' => ['keep_versions' => 2], 'host_space' => ['warning_free_mb' => 20480, 'critical_free_mb' => 10240, 'reserve_mb' => 4096], 'initial_mode' => 'frozen'], 'description' => 'Experimental, not production-ready: certificate-free protection of C: (Windows boots from a protected VHDX baseline and a disposable differencing child). BitLocker is not available with this provider. Configuration only; applies on devices converted for native boot.', 'applies_to' => 'both', 'source' => 'default'],
            ['key' => 'lab_non_persistent_profile_purge', 'label' => 'Lab Non-Persistent: Purge Profiles', 'name' => 'Non-Persistent Lab - Purge Non-Admin Profiles', 'slug' => 'lab-non-persistent-purge-profiles', 'category' => 'education/non_persistent', 'rule_type' => 'scheduled_task', 'rule_json' => ['task_name' => 'PurgeLabProfilesOnStartup', 'ensure' => 'present', 'schedule' => 'daily', 'time' => '00:15', 'command' => 'powershell.exe -NoProfile -Command "Get-CimInstance Win32_UserProfile | Where-Object { -not $_.Special -and -not $_.Loaded -and $_.LocalPath -notmatch \'Administrator|Public|Default\' } | ForEach-Object { Remove-CimInstance $_ -ErrorAction SilentlyContinue }"'], 'source' => 'default'],
            ['key' => 'lab_non_persistent_downloads_cleanup', 'label' => 'Lab Non-Persistent: Cleanup Downloads', 'name' => 'Non-Persistent Lab - Cleanup Downloads Folder', 'slug' => 'lab-non-persistent-clean-downloads', 'category' => 'education/non_persistent', 'rule_type' => 'scheduled_task', 'rule_json' => ['task_name' => 'CleanupStudentDownloads', 'ensure' => 'present', 'schedule' => 'daily', 'time' => '00:20', 'command' => 'powershell.exe -NoProfile -Command "Get-ChildItem C:\\Users\\*\\Downloads -Recurse -ErrorAction SilentlyContinue | Remove-Item -Recurse -Force -ErrorAction SilentlyContinue"'], 'source' => 'default'],
            ['key' => 'lab_non_persistent_block_removable', 'label' => 'Lab Non-Persistent: Block Removable Storage', 'name' => 'Non-Persistent Lab - Block Removable Storage', 'slug' => 'lab-non-persistent-block-removable', 'category' => 'education/non_persistent', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SYSTEM\\CurrentControlSet\\Services\\USBSTOR', 'name' => 'Start', 'type' => 'DWORD', 'value' => 4], 'source' => 'default'],
            ['key' => 'lab_non_persistent_disable_cached_logons', 'label' => 'Lab Non-Persistent: Disable Cached Logons', 'name' => 'Non-Persistent Lab - Disable Cached Domain Logons', 'slug' => 'lab-non-persistent-disable-cached-logons', 'category' => 'education/non_persistent', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows NT\\CurrentVersion\\Winlogon', 'name' => 'CachedLogonsCount', 'type' => 'STRING', 'value' => '0'], 'source' => 'default'],
            ['key' => 'lab_non_persistent_clear_pagefile', 'label' => 'Lab Non-Persistent: Clear Pagefile', 'name' => 'Non-Persistent Lab - Clear Pagefile on Shutdown', 'slug' => 'lab-non-persistent-clear-pagefile', 'category' => 'education/non_persistent', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SYSTEM\\CurrentControlSet\\Control\\Session Manager\\Memory Management', 'name' => 'ClearPageFileAtShutdown', 'type' => 'DWORD', 'value' => 1], 'source' => 'default'],
            ['key' => 'lab_non_persistent_disable_hibernation', 'label' => 'Lab Non-Persistent: Disable Hibernation', 'name' => 'Non-Persistent Lab - Disable Hibernation', 'slug' => 'lab-non-persistent-disable-hibernation', 'category' => 'education/non_persistent', 'rule_type' => 'scheduled_task', 'rule_json' => ['task_name' => 'DisableHibernationDaily', 'ensure' => 'present', 'schedule' => 'daily', 'time' => '00:25', 'command' => 'powershell.exe -NoProfile -Command "powercfg.exe /h off"'], 'source' => 'default'],
            ['key' => 'lab_non_persistent_daily_reboot', 'label' => 'Lab Non-Persistent: Daily Reboot', 'name' => 'Non-Persistent Lab - Daily Forced Reboot', 'slug' => 'lab-non-persistent-daily-reboot', 'category' => 'education/non_persistent', 'rule_type' => 'scheduled_task', 'rule_json' => ['task_name' => 'LabDailyReboot', 'ensure' => 'present', 'schedule' => 'daily', 'time' => '03:30', 'command' => 'shutdown.exe /r /t 60 /f /c "Daily non-persistent lab reset"'], 'source' => 'default'],
            ['key' => 'lab_non_persistent_short_idle_lock', 'label' => 'Lab Non-Persistent: Short Idle Lock', 'name' => 'Non-Persistent Lab - Short Idle Timeout', 'slug' => 'lab-non-persistent-idle-lock', 'category' => 'education/non_persistent', 'rule_type' => 'registry', 'rule_json' => ['path' => 'HKLM\\SOFTWARE\\Microsoft\\Windows\\CurrentVersion\\Policies\\System', 'name' => 'InactivityTimeoutSecs', 'type' => 'DWORD', 'value' => 300], 'source' => 'default'],
            ...\App\Services\Lockdown\LockdownCatalog::presets(),
        ];
    }

    public function policyCatalog(): array
    {
        $defaults = $this->shippedDefaults();

        $defaultOverrides = collect($this->settingArray('policies.catalog_default_overrides', []))
            ->filter(fn ($item) => is_array($item))
            ->keyBy(fn ($item) => (string) ($item['key'] ?? ''));

        $defaults = collect($defaults)->map(function (array $item) use ($defaultOverrides) {
            $key = (string) ($item['key'] ?? '');
            if ($key !== '' && $defaultOverrides->has($key)) {
                $override = (array) $defaultOverrides->get($key);
                foreach (['label', 'name', 'slug', 'category', 'rule_type', 'rule_json', 'remove_mode', 'remove_rules', 'description', 'applies_to'] as $field) {
                    if (array_key_exists($field, $override)) {
                        $item[$field] = $override[$field];
                    }
                }
            }
            $item['source'] = 'default';
            return $item;
        })->values()->all();

        $custom = collect($this->settingArray('policies.catalog_custom', []))
            ->filter(fn ($item) => is_array($item))
            ->map(function ($item) {
                $required = ['key', 'label', 'name', 'slug', 'category', 'rule_type', 'rule_json'];
                foreach ($required as $key) {
                    if (! array_key_exists($key, $item)) {
                        return null;
                    }
                }
                $item['source'] = 'custom';
                return $item;
            })
            ->filter()
            ->values()
            ->all();

        $items = array_merge($defaults, $custom);
        $metaByKey = [
            'block_usb_storage' => ['description' => 'Blocks USB storage devices by disabling UsbStor service start. Removing the policy sets it back to the Windows default. For finer control (read-only USB) use "Block USB storage" or "Read-only USB storage".', 'applies_to' => 'both'],
            'allow_usb_storage' => ['description' => 'Re-enables USB storage access on managed endpoints.', 'applies_to' => 'both'],
            'enforce_firewall' => ['description' => 'Forces Windows Firewall enabled for all network profiles.', 'applies_to' => 'both'],
            'enable_rdp' => ['description' => 'Turns Remote Desktop on and lets it through Windows Firewall on every network type, but only from the PC\'s own subnet. To allow your admin network instead, change allow_from, for example to ["10.20.0.0/16"]. Removing the policy turns Remote Desktop off and deletes the firewall rule. A PC with an older agent reports the rule as not supported and changes nothing.', 'applies_to' => 'both'],
            'dns_static_servers' => ['description' => 'Sets explicit IPv4 DNS resolvers on a selected network interface. The addresses and interface name are examples: change them before assigning, or the PC loses name resolution and domain sign-in.', 'applies_to' => 'device'],
            'ipv4_static_address' => ['description' => 'Pins a selected interface to a static IPv4 address and optional default gateway. The address, gateway and interface name are examples: change them before assigning, or the PC drops off the network.', 'applies_to' => 'device'],
            'require_bitlocker' => ['description' => 'Checks that BitLocker protects drive C: and reports the PC as non-compliant when it does not. It never starts encryption. Not usable together with DMS Native Protection.', 'applies_to' => 'device'],
            'local_admins_baseline' => ['description' => 'Removes every member of the local Administrators group that is not in the list. Replace CHANGE-ME\\IT-Admins with a real group first and keep one account you can sign in with (the built-in Administrator is disabled on Windows 10/11). Removing the policy puts the previous members back.', 'applies_to' => 'both'],
            'windows_update_business' => ['description' => 'Windows does not restart for updates between 08:00 and 17:00 (active hours).', 'applies_to' => 'both'],
            'time_sync_baseline' => ['description' => 'Domain PCs take their time from the domain controller (needed for sign-in), other PCs from internet time servers. The time zone is left as it is.', 'applies_to' => 'device'],
            'fast_reboot_restore_mode' => ['description' => 'Applies a persistent startup restore manifest at every boot for non-persistent shared-PC behavior.', 'applies_to' => 'both'],
            'kiosk_applocker_service_enforced' => ['description' => 'Starts the Application Identity service automatically, which AppLocker needs. It blocks nothing by itself; for application allow-lists use App Control.', 'applies_to' => 'both'],
            'kiosk_shell_explorer_only' => ['description' => 'Pins Winlogon shell to explorer.exe to prevent alternate shell persistence. Removing the policy leaves explorer.exe in place.', 'applies_to' => 'both'],
            'disable_guest_account' => ['description' => 'Turns off the built-in Guest account (found by its well-known ID, so it works in any Windows language). Removing the policy leaves it off.', 'applies_to' => 'both'],
            'disable_powershell_v2' => ['description' => 'Removes the old PowerShell 2.0 engine (a Windows feature). Newer Windows builds no longer include it; the rule then has nothing to do. Removing the policy does not add it back.', 'applies_to' => 'both'],
            'disable_cmd' => ['description' => 'Blocks the Command Prompt and batch files. Windows defines this as a per-user setting and DMS writes it for the whole PC: check on one test PC that it takes effect before relying on it.', 'applies_to' => 'both'],
            'disable_telemetry' => ['description' => 'Sets diagnostic data to the lowest level. Windows Pro does not have the lowest level and uses "Required" instead; Enterprise and Education honour it.', 'applies_to' => 'both'],
            'lock_screen_timeout' => ['description' => 'Locks the PC after 15 minutes without input. Uses the same Windows setting as "Short Idle Lock": assign only one of them.', 'applies_to' => 'both'],
            'recurring_power_schedule' => ['description' => 'Shuts the PC down every day at 23:00 (unsaved work is lost). Updates and maintenance planned for the night do not run on a PC that is off.', 'applies_to' => 'both'],
            'lab_exam_mode_cmd_off' => ['description' => 'Blocks the Command Prompt in strict mode. Windows defines this as a per-user setting and DMS writes it for the whole PC: check on one test PC that it takes effect before relying on it.', 'applies_to' => 'both'],
            'lab_exam_mode_taskmgr_off' => ['description' => 'Blocks Task Manager in strict mode, for every user including administrators. Check on one test PC before relying on it.', 'applies_to' => 'both'],
            'lab_exam_mode_regedit_off' => ['description' => 'Blocks the Registry Editor in strict mode, for every user including administrators. Check on one test PC before relying on it.', 'applies_to' => 'both'],
            'lab_disable_store' => ['description' => 'Turns off the Microsoft Store. Only Windows Enterprise and Education honour this setting; Windows Pro ignores it.', 'applies_to' => 'both'],
            'lab_disable_consumer_features' => ['description' => 'Stops Windows installing suggested consumer apps. Only Windows Enterprise and Education honour this setting; Windows Pro ignores it.', 'applies_to' => 'both'],
            'lab_clear_temp_on_boot' => ['description' => 'Empties C:\\Windows\\Temp every time the PC starts.', 'applies_to' => 'both'],
            'lab_daily_user_profile_cleanup' => ['description' => 'Empties every user\'s temporary folder at 01:30 (Public, Default and Administrator are skipped).', 'applies_to' => 'both'],
            'lab_maintenance_window_updates' => ['description' => 'Windows does not restart for updates between 07:00 and 18:00 (active hours), so update restarts happen outside session time.', 'applies_to' => 'both'],
            'lab_firewall_strict' => ['description' => 'Same as "Enforce Firewall": turns Windows Firewall on for all network profiles.', 'applies_to' => 'both'],
            'lab_local_admin_restriction' => ['description' => 'Removes every member of the local Administrators group that is not in the list. Replace CHANGE-ME\\Lab-IT-Admins with a real group first and keep one account you can sign in with. Removing the policy puts the previous members back.', 'applies_to' => 'both'],
            'lab_non_persistent_uwf_enable' => ['description' => 'Older setup: the agent turns on Unified Write Filter itself and restarts the PC at once, without the protection engine. Use "Microsoft UWF: Freeze C:" instead, and never assign both to one PC.','applies_to' => 'group'],
            'lab_non_persistent_profile_purge' => ['description' => 'Removes non-admin local user profiles on schedule.', 'applies_to' => 'group'],
            'lab_non_persistent_downloads_cleanup' => ['description' => 'Deletes user Downloads content to reduce retained data.', 'applies_to' => 'group'],
            'lab_non_persistent_block_removable' => ['description' => 'Prevents removable USB storage usage in shared labs (same setting as "Block USB Storage").', 'applies_to' => 'both'],
            'lab_non_persistent_disable_cached_logons' => ['description' => 'Disables cached domain credentials on endpoint.', 'applies_to' => 'both'],
            'lab_non_persistent_clear_pagefile' => ['description' => 'Clears pagefile at shutdown for privacy hardening.', 'applies_to' => 'both'],
            'lab_non_persistent_disable_hibernation' => ['description' => 'Disables hibernation to avoid persistence via hiberfil.', 'applies_to' => 'both'],
            'lab_non_persistent_daily_reboot' => ['description' => 'Schedules forced daily reboot to return lab to baseline.', 'applies_to' => 'group'],
            'lab_non_persistent_short_idle_lock' => ['description' => 'Locks the PC after 5 minutes without input. Uses the same Windows setting as "Lock Screen Timeout": assign only one of them.', 'applies_to' => 'both'],
        ];

        return collect($items)
            ->map(function ($item) use ($metaByKey) {
                if (! is_array($item)) {
                    return $item;
                }
                $key = (string) ($item['key'] ?? '');
                $meta = $metaByKey[$key] ?? null;
                $description = trim((string) ($item['description'] ?? ''));
                $appliesTo = trim((string) ($item['applies_to'] ?? ''));

                if ($description === '') {
                    $description = (string) ($meta['description'] ?? ('Preset for '.((string) ($item['category'] ?? 'general')).' using '.((string) ($item['rule_type'] ?? 'rule')).'.'));
                }
                if ($appliesTo === '') {
                    $appliesTo = (string) ($meta['applies_to'] ?? 'both');
                }
                $removeMode = strtolower(trim((string) ($item['remove_mode'] ?? 'auto')));
                if (! in_array($removeMode, ['auto', 'json', 'command'], true)) {
                    $removeMode = 'auto';
                }
                $removeRules = is_array($item['remove_rules'] ?? null) ? $item['remove_rules'] : [];
                if ($removeRules === []) {
                    $removeRules = app(PolicyRemovalRuleBuilder::class)->buildRemovalRulesForPolicyRule(
                        (string) ($item['rule_type'] ?? ''),
                        is_array($item['rule_json'] ?? null) ? $item['rule_json'] : []
                    );
                }

                $item['description'] = $description;
                $item['applies_to'] = in_array($appliesTo, ['device', 'group', 'both'], true) ? $appliesTo : 'both';
                $item['remove_mode'] = $removeMode;
                $item['remove_rules'] = array_values(array_filter($removeRules, fn ($rule) => is_array($rule)));
                return $item;
            })
            ->values()
            ->all();
    }

    public function policyCategories(): array
    {
        $defaults = collect($this->policyCatalog())
            ->pluck('category')
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')
            ->map(fn ($v) => trim((string) $v));

        $fromPolicies = Policy::query()
            ->whereNotNull('category')
            ->distinct()
            ->pluck('category')
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')
            ->map(fn ($v) => trim((string) $v));

        $custom = collect($this->settingArray('policies.categories', []))
            ->filter(fn ($v) => is_string($v) && trim($v) !== '')
            ->map(fn ($v) => trim((string) $v));

        return $defaults
            ->merge($fromPolicies)
            ->merge($custom)
            ->unique(fn ($v) => strtolower($v))
            ->values()
            ->all();
    }
}
