<?php

namespace App\Services\GroupPolicy;

use App\Models\GroupPolicy\GpoCatalogEntry;

/**
 * Common Administrative Template settings with friendly labels, for the GPO editor. Keys and value names are the ones the
 * Windows ADMX templates write (Registry.pol); USER settings apply to whoever signs in, MACHINE settings to the computer.
 * Anything not listed here can still be set as an advanced registry setting.
 */
final class GpoSettingsCatalog
{
    private const SYSTEM = 'Software\\Microsoft\\Windows\\CurrentVersion\\Policies\\System';
    private const EXPLORER = 'Software\\Microsoft\\Windows\\CurrentVersion\\Policies\\Explorer';
    private const REMOVABLE = 'Software\\Policies\\Microsoft\\Windows\\RemovableStorageDevices';
    private const WU = 'Software\\Policies\\Microsoft\\Windows\\WindowsUpdate\\AU';
    private const SCREENSAVER = 'Software\\Policies\\Microsoft\\Windows\\Control Panel\\Desktop';

    public const CATEGORIES = [
        'tools' => 'Command prompt, tools and Control Panel',
        'desktop' => 'Desktop and Start menu',
        'drives' => 'Drives, USB and AutoPlay',
        'lock' => 'Lock screen and sign-in',
        'updates' => 'Windows Update',
        'security' => 'Security and remote access',
        'network' => 'Network and printers',
        'browsers' => 'Web browsers (Edge, Chrome)',
        'privacy' => 'Privacy and built-in apps',
        'admx' => 'Imported Administrative Templates (ADMX)',
        'custom' => 'Your own settings',
    ];

    private const WINDOWS_SYSTEM = 'Software\\Policies\\Microsoft\\Windows\\System';
    private const WU_ROOT = 'Software\\Policies\\Microsoft\\Windows\\WindowsUpdate';
    private const TS = 'Software\\Policies\\Microsoft\\Windows NT\\Terminal Services';
    private const DEFENDER = 'Software\\Policies\\Microsoft\\Windows Defender';
    private const EDGE = 'Software\\Policies\\Microsoft\\Edge';
    private const CHROME = 'Software\\Policies\\Google\\Chrome';
    private const FIREWALL = 'Software\\Policies\\Microsoft\\WindowsFirewall';

    /** @return list<array<string,mixed>> */
    public static function all(): array
    {
        $on = [1 => 'On'];

        return [
            self::e('user_disable_cmd', 'Prevent access to the command prompt', 'tools', 'USER', 'Software\\Policies\\Microsoft\\Windows\\System', 'DisableCMD', 'REG_DWORD', [1 => 'Block the command prompt and batch scripts', 2 => 'Block the command prompt, allow scripts (logon scripts keep working)'], 'Per user. Choose "allow scripts" if logon scripts must run.'),
            self::e('user_disable_taskmgr', 'Remove Task Manager', 'tools', 'USER', self::SYSTEM, 'DisableTaskMgr', 'REG_DWORD', $on),
            self::e('user_disable_regedit', 'Prevent access to registry editing tools', 'tools', 'USER', self::SYSTEM, 'DisableRegistryTools', 'REG_DWORD', [1 => 'Block the Registry Editor, also silent imports', 2 => 'Block the Registry Editor, allow silent imports']),
            self::e('user_no_control_panel', 'Prohibit access to Control Panel and Settings', 'tools', 'USER', self::EXPLORER, 'NoControlPanel', 'REG_DWORD', $on),
            self::e('user_no_run', 'Remove Run from the Start menu', 'desktop', 'USER', self::EXPLORER, 'NoRun', 'REG_DWORD', $on),
            self::e('user_no_close', 'Remove Shut down, Restart, Sleep and Hibernate', 'desktop', 'USER', self::EXPLORER, 'NoClose', 'REG_DWORD', $on, 'Users can still sign out; the PC can still be restarted by DMS.'),
            self::e('user_no_changing_wallpaper', 'Prevent changing the desktop background', 'desktop', 'USER', 'Software\\Microsoft\\Windows\\CurrentVersion\\Policies\\ActiveDesktop', 'NoChangingWallPaper', 'REG_DWORD', $on),
            self::e('user_wallpaper', 'Desktop wallpaper (file path)', 'desktop', 'USER', self::SYSTEM, 'Wallpaper', 'REG_SZ', null, 'A path every PC can read, for example \\\\server\\share\\wallpaper.jpg or C:\\Windows\\Web\\Wallpaper\\Windows\\img0.jpg.', 260),
            self::e('user_wallpaper_style', 'Desktop wallpaper style', 'desktop', 'USER', self::SYSTEM, 'WallpaperStyle', 'REG_SZ', ['0' => 'Centre', '1' => 'Tile', '2' => 'Stretch', '3' => 'Fit', '4' => 'Fill', '5' => 'Span']),
            self::e('user_hide_drives', 'Hide drives in File Explorer', 'drives', 'USER', self::EXPLORER, 'NoDrives', 'REG_DWORD', [4 => 'Hide C:', 8 => 'Hide D:', 12 => 'Hide C: and D:', 67108863 => 'Hide all drives'], 'Only hides the drive letters; programs can still open files there.'),
            self::e('user_block_drives', 'Prevent access to drives from File Explorer', 'drives', 'USER', self::EXPLORER, 'NoViewOnDrive', 'REG_DWORD', [4 => 'Block C:', 8 => 'Block D:', 12 => 'Block C: and D:', 67108863 => 'Block all drives']),
            self::e('user_removable_deny_all', 'Deny all removable storage (this user)', 'drives', 'USER', self::REMOVABLE, 'Deny_All', 'REG_DWORD', $on),
            self::e('user_screensaver_active', 'Turn on the screen saver', 'lock', 'USER', self::SCREENSAVER, 'ScreenSaveActive', 'REG_SZ', ['1' => 'On', '0' => 'Off']),
            self::e('user_screensaver_secure', 'Password protect the screen saver', 'lock', 'USER', self::SCREENSAVER, 'ScreenSaverIsSecure', 'REG_SZ', ['1' => 'On (lock the PC)', '0' => 'Off']),
            self::e('user_screensaver_timeout', 'Screen saver timeout (seconds)', 'lock', 'USER', self::SCREENSAVER, 'ScreenSaveTimeOut', 'REG_SZ', null, 'For example 600 for 10 minutes. Needs the screen saver turned on.', 6, '/^\d{1,6}$/'),
            self::e('user_screensaver_exe', 'Screen saver program', 'lock', 'USER', self::SCREENSAVER, 'SCRNSAVE.EXE', 'REG_SZ', ['scrnsave.scr' => 'Blank screen'], 'The blank screen saver works on every Windows edition.'),

            self::e('machine_inactivity_limit', 'Lock the PC after inactivity (seconds)', 'lock', 'MACHINE', self::SYSTEM, 'InactivityTimeoutSecs', 'REG_DWORD', null, 'Interactive logon: machine inactivity limit. 0 turns it off; at most 599940. Shown as an extra registry setting in GPMC.', null, null, [0, 599940]),
            self::e('machine_dont_display_last_user', 'Do not show the last signed-in user', 'lock', 'MACHINE', self::SYSTEM, 'DontDisplayLastUserName', 'REG_DWORD', $on, 'Shown as an extra registry setting in GPMC.'),
            self::e('machine_legal_notice_caption', 'Sign-in message title', 'lock', 'MACHINE', self::SYSTEM, 'LegalNoticeCaption', 'REG_SZ', null, 'Shown before sign-in together with the message text.', 120),
            self::e('machine_legal_notice_text', 'Sign-in message text', 'lock', 'MACHINE', self::SYSTEM, 'LegalNoticeText', 'REG_SZ', null, null, 2000),
            self::e('machine_removable_deny_all', 'Deny all removable storage (every user)', 'drives', 'MACHINE', self::REMOVABLE, 'Deny_All', 'REG_DWORD', $on),
            self::e('machine_removable_disk_deny_read', 'Removable disks: deny read', 'drives', 'MACHINE', self::REMOVABLE.'\\{53f5630d-b6bf-11d0-94f2-00a0c91efb8b}', 'Deny_Read', 'REG_DWORD', $on),
            self::e('machine_removable_disk_deny_write', 'Removable disks: deny write', 'drives', 'MACHINE', self::REMOVABLE.'\\{53f5630d-b6bf-11d0-94f2-00a0c91efb8b}', 'Deny_Write', 'REG_DWORD', $on, 'USB sticks can be opened but nothing can be copied onto them.'),
            self::e('machine_no_autoplay', 'Turn off AutoPlay on all drives', 'drives', 'MACHINE', self::EXPLORER, 'NoDriveTypeAutoRun', 'REG_DWORD', [255 => 'All drives']),
            self::e('machine_no_autorun', 'Turn off AutoRun commands', 'drives', 'MACHINE', self::EXPLORER, 'NoAutorun', 'REG_DWORD', $on),
            self::e('machine_no_autoplay_nonvolume', 'Turn off AutoPlay for phones and cameras', 'drives', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\Explorer', 'NoAutoplayfornonVolume', 'REG_DWORD', $on),
            self::e('machine_wu_no_auto_update', 'Automatic updates', 'updates', 'MACHINE', self::WU, 'NoAutoUpdate', 'REG_DWORD', [0 => 'On', 1 => 'Off']),
            self::e('machine_wu_au_options', 'How updates are installed', 'updates', 'MACHINE', self::WU, 'AUOptions', 'REG_DWORD', [2 => 'Notify before download', 3 => 'Download automatically, notify to install', 4 => 'Download and install on a schedule', 5 => 'Let local administrators choose', 7 => 'Download automatically, notify to install and restart']),
            self::e('machine_wu_install_day', 'Scheduled install day', 'updates', 'MACHINE', self::WU, 'ScheduledInstallDay', 'REG_DWORD', [0 => 'Every day', 1 => 'Sunday', 2 => 'Monday', 3 => 'Tuesday', 4 => 'Wednesday', 5 => 'Thursday', 6 => 'Friday', 7 => 'Saturday'], 'Used with "Download and install on a schedule".'),
            self::e('machine_wu_install_time', 'Scheduled install hour (0-23)', 'updates', 'MACHINE', self::WU, 'ScheduledInstallTime', 'REG_DWORD', null, 'Used with "Download and install on a schedule".', null, null, [0, 23]),
            self::e('machine_wu_no_reboot_logged_on', 'No automatic restart while someone is signed in', 'updates', 'MACHINE', self::WU, 'NoAutoRebootWithLoggedOnUsers', 'REG_DWORD', $on),
            self::e('machine_defender_realtime', 'Microsoft Defender real-time protection', 'security', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows Defender\\Real-Time Protection', 'DisableRealtimeMonitoring', 'REG_DWORD', [0 => 'On (cannot be turned off by users)', 1 => 'Off'], 'With Tamper Protection on, Windows may ignore this setting.'),
            self::e('machine_defender_spynet', 'Microsoft Defender cloud protection', 'security', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows Defender\\Spynet', 'SpynetReporting', 'REG_DWORD', [0 => 'Off', 1 => 'Basic', 2 => 'Advanced']),
            self::e('machine_defender_samples', 'Send file samples to Microsoft', 'security', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows Defender\\Spynet', 'SubmitSamplesConsent', 'REG_DWORD', [0 => 'Always ask', 1 => 'Send safe samples', 2 => 'Never send', 3 => 'Send all samples']),
            self::e('machine_rdp_deny', 'Remote Desktop connections', 'security', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows NT\\Terminal Services', 'fDenyTSConnections', 'REG_DWORD', [1 => 'Not allowed', 0 => 'Allowed'], 'Allowing also needs the Remote Desktop firewall rule.'),
            self::e('machine_telemetry', 'Diagnostic data', 'privacy', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\DataCollection', 'AllowTelemetry', 'REG_DWORD', [0 => 'Off / Security (Enterprise and Education only; Pro uses Required)', 1 => 'Required', 3 => 'Optional']),
            self::e('machine_onedrive_off', 'Prevent OneDrive file sync', 'privacy', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\OneDrive', 'DisableFileSyncNGSC', 'REG_DWORD', $on),
            self::e('machine_consumer_features_off', 'Turn off suggested consumer apps', 'privacy', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\CloudContent', 'DisableWindowsConsumerFeatures', 'REG_DWORD', $on, 'Only Windows Enterprise and Education honour this.'),
            self::e('machine_store_off', 'Turn off the Microsoft Store', 'privacy', 'MACHINE', 'Software\\Policies\\Microsoft\\WindowsStore', 'RemoveWindowsStore', 'REG_DWORD', $on, 'Only Windows Enterprise and Education honour this.'),

            // More user restrictions.
            self::e('user_no_desktop', 'Hide all desktop icons', 'desktop', 'USER', self::EXPLORER, 'NoDesktop', 'REG_DWORD', $on),
            self::e('user_no_folder_options', 'Remove Folder Options from File Explorer', 'desktop', 'USER', self::EXPLORER, 'NoFolderOptions', 'REG_DWORD', $on),
            self::e('user_no_logoff', 'Remove Sign out from the Start menu', 'desktop', 'USER', self::EXPLORER, 'NoLogoff', 'REG_DWORD', $on),
            self::e('user_no_map_drive', 'Remove "Map network drive" and "Disconnect network drive"', 'drives', 'USER', self::EXPLORER, 'NoNetConnectDisconnect', 'REG_DWORD', $on),
            self::e('user_no_view_context_menu', 'Remove the right-click menu in File Explorer', 'desktop', 'USER', self::EXPLORER, 'NoViewContextMenu', 'REG_DWORD', $on),
            self::e('user_no_tray_context_menu', 'Remove the right-click menu of the taskbar', 'desktop', 'USER', self::EXPLORER, 'NoTrayContextMenu', 'REG_DWORD', $on),
            self::e('user_disable_lock', 'Remove "Lock" (users cannot lock the PC)', 'lock', 'USER', self::SYSTEM, 'DisableLockWorkstation', 'REG_DWORD', $on, 'Useful for shared exam PCs; the inactivity lock still applies.'),
            self::e('user_disable_change_password', 'Remove "Change a password"', 'lock', 'USER', self::SYSTEM, 'DisableChangePassword', 'REG_DWORD', $on, 'Recommended with University sign-in: passwords are changed in OpenLDAP, not on the PC.'),
            self::e('user_copilot_off', 'Turn off Windows Copilot', 'privacy', 'USER', 'Software\\Policies\\Microsoft\\Windows\\WindowsCopilot', 'TurnOffWindowsCopilot', 'REG_DWORD', $on),
            self::e('user_spotlight_off', 'Turn off Windows Spotlight features', 'privacy', 'USER', 'Software\\Policies\\Microsoft\\Windows\\CloudContent', 'DisableWindowsSpotlightFeatures', 'REG_DWORD', $on, 'Only Windows Enterprise and Education honour this.'),

            // Shared and lab PCs: user settings from the PC's GPOs.
            self::e('machine_loopback', 'User settings come from this PC\'s GPOs (loopback processing)', 'lock', 'MACHINE', self::WINDOWS_SYSTEM, 'UserPolicyMode', 'REG_DWORD', [1 => 'Merge (the user\'s own GPOs, then this PC\'s)', 2 => 'Replace (only this PC\'s GPOs)'], 'For lab and shared PCs: the User settings of GPOs linked to the PC\'s OU apply to everyone who signs in on it, whatever OU their account is in.'),

            // Sign-in and lock screen.
            self::e('machine_require_ctrl_alt_del', 'Require Ctrl+Alt+Del before sign-in', 'lock', 'MACHINE', self::SYSTEM, 'DisableCAD', 'REG_DWORD', [0 => 'Required', 1 => 'Not required']),
            self::e('machine_hide_fast_user_switching', 'Hide "Switch user"', 'lock', 'MACHINE', self::SYSTEM, 'HideFastUserSwitching', 'REG_DWORD', $on),
            self::e('machine_shutdown_without_logon', 'Shut down from the sign-in screen', 'lock', 'MACHINE', self::SYSTEM, 'ShutdownWithoutLogon', 'REG_DWORD', [1 => 'Allowed', 0 => 'Not allowed']),
            self::e('machine_no_network_ui_logon', 'Hide the network button on the sign-in screen', 'lock', 'MACHINE', self::WINDOWS_SYSTEM, 'DontDisplayNetworkSelectionUI', 'REG_DWORD', $on),
            self::e('machine_no_lock_notifications', 'No app notifications on the lock screen', 'lock', 'MACHINE', self::WINDOWS_SYSTEM, 'DisableLockScreenAppNotifications', 'REG_DWORD', $on),
            self::e('machine_domain_pin', 'Sign in with a PIN (domain users)', 'lock', 'MACHINE', self::WINDOWS_SYSTEM, 'AllowDomainPINLogon', 'REG_DWORD', [0 => 'Not allowed', 1 => 'Allowed'], 'With University sign-in only, keep this off.'),
            self::e('machine_no_microsoft_accounts', 'Block Microsoft accounts', 'lock', 'MACHINE', self::SYSTEM, 'NoConnectedUser', 'REG_DWORD', [1 => 'Users cannot add Microsoft accounts', 3 => 'Users cannot add or sign in with Microsoft accounts']),
            self::e('machine_no_change_lock_image', 'Prevent changing the lock screen image', 'lock', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\Personalization', 'NoChangingLockScreen', 'REG_DWORD', $on),
            self::e('machine_lock_screen_image', 'Lock screen image (file path)', 'lock', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\Personalization', 'LockScreenImage', 'REG_SZ', null, 'Windows Enterprise and Education only. A path every PC can read.', 260),

            // Windows Update.
            self::e('machine_wu_defer_quality', 'Defer quality updates', 'updates', 'MACHINE', self::WU_ROOT, 'DeferQualityUpdates', 'REG_DWORD', $on, 'Set the number of days below too.'),
            self::e('machine_wu_defer_quality_days', 'Quality update deferral (days, 0-30)', 'updates', 'MACHINE', self::WU_ROOT, 'DeferQualityUpdatesPeriodInDays', 'REG_DWORD', null, null, null, null, [0, 30]),
            self::e('machine_wu_defer_feature', 'Defer feature updates', 'updates', 'MACHINE', self::WU_ROOT, 'DeferFeatureUpdates', 'REG_DWORD', $on, 'Set the number of days below too.'),
            self::e('machine_wu_defer_feature_days', 'Feature update deferral (days, 0-365)', 'updates', 'MACHINE', self::WU_ROOT, 'DeferFeatureUpdatesPeriodInDays', 'REG_DWORD', null, null, null, null, [0, 365]),
            self::e('machine_wu_active_hours_on', 'Use active hours (no restarts during them)', 'updates', 'MACHINE', self::WU_ROOT, 'SetActiveHours', 'REG_DWORD', $on),
            self::e('machine_wu_active_hours_start', 'Active hours start (0-23)', 'updates', 'MACHINE', self::WU_ROOT, 'ActiveHoursStart', 'REG_DWORD', null, null, null, null, [0, 23]),
            self::e('machine_wu_active_hours_end', 'Active hours end (0-23)', 'updates', 'MACHINE', self::WU_ROOT, 'ActiveHoursEnd', 'REG_DWORD', null, null, null, null, [0, 23]),
            self::e('machine_wu_hide_ux', 'Remove access to Windows Update settings for users', 'updates', 'MACHINE', self::WU_ROOT, 'SetDisableUXWUAccess', 'REG_DWORD', $on),
            self::e('machine_wu_server', 'WSUS server address', 'updates', 'MACHINE', self::WU_ROOT, 'WUServer', 'REG_SZ', null, 'For example http://wsus.example.org:8530. Set the same value as the status server, and "Use the WSUS server" on.', 255, '#^https?://[A-Za-z0-9.-]+(:\d+)?/?$#'),
            self::e('machine_wu_status_server', 'WSUS status server address', 'updates', 'MACHINE', self::WU_ROOT, 'WUStatusServer', 'REG_SZ', null, null, 255, '#^https?://[A-Za-z0-9.-]+(:\d+)?/?$#'),
            self::e('machine_wu_use_server', 'Use the WSUS server', 'updates', 'MACHINE', self::WU, 'UseWUServer', 'REG_DWORD', [1 => 'Yes', 0 => 'No']),
            self::e('machine_delivery_optimization', 'Delivery Optimization (sharing updates between PCs)', 'updates', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\DeliveryOptimization', 'DODownloadMode', 'REG_DWORD', [0 => 'Off (download from Microsoft only)', 1 => 'PCs on the same network share', 2 => 'PCs in the same group share', 99 => 'Simple download', 100 => 'Bypass']),

            // Security.
            self::e('machine_defender_behavior', 'Defender behaviour monitoring', 'security', 'MACHINE', self::DEFENDER.'\\Real-Time Protection', 'DisableBehaviorMonitoring', 'REG_DWORD', [0 => 'On', 1 => 'Off']),
            self::e('machine_defender_download_scan', 'Defender scanning of downloads and attachments', 'security', 'MACHINE', self::DEFENDER.'\\Real-Time Protection', 'DisableIOAVProtection', 'REG_DWORD', [0 => 'On', 1 => 'Off']),
            self::e('machine_defender_pua', 'Defender: block potentially unwanted apps', 'security', 'MACHINE', self::DEFENDER, 'PUAProtection', 'REG_DWORD', [1 => 'Block', 2 => 'Audit only', 0 => 'Off']),
            self::e('machine_defender_usb_scan', 'Defender: scan USB drives during full scans', 'security', 'MACHINE', self::DEFENDER.'\\Scan', 'DisableRemovableDriveScanning', 'REG_DWORD', [0 => 'On', 1 => 'Off']),
            self::e('machine_smartscreen', 'Windows SmartScreen for apps and files', 'security', 'MACHINE', self::WINDOWS_SYSTEM, 'EnableSmartScreen', 'REG_DWORD', [1 => 'On', 0 => 'Off'], 'Set the level below too.'),
            self::e('machine_smartscreen_level', 'SmartScreen level', 'security', 'MACHINE', self::WINDOWS_SYSTEM, 'ShellSmartScreenLevel', 'REG_SZ', ['Warn' => 'Warn (users can continue)', 'Block' => 'Warn and prevent bypass']),
            self::e('machine_firewall_domain', 'Windows Firewall: domain network', 'security', 'MACHINE', self::FIREWALL.'\\DomainProfile', 'EnableFirewall', 'REG_DWORD', [1 => 'On', 0 => 'Off']),
            self::e('machine_firewall_private', 'Windows Firewall: private network', 'security', 'MACHINE', self::FIREWALL.'\\StandardProfile', 'EnableFirewall', 'REG_DWORD', [1 => 'On', 0 => 'Off']),
            self::e('machine_firewall_public', 'Windows Firewall: public network', 'security', 'MACHINE', self::FIREWALL.'\\PublicProfile', 'EnableFirewall', 'REG_DWORD', [1 => 'On', 0 => 'Off']),
            self::e('machine_ps_execution_on', 'PowerShell script execution policy', 'security', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\PowerShell', 'EnableScripts', 'REG_DWORD', $on, 'Turns the setting on; choose the policy below.'),
            self::e('machine_ps_execution_policy', 'PowerShell: which scripts may run', 'security', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\PowerShell', 'ExecutionPolicy', 'REG_SZ', ['AllSigned' => 'Only signed scripts', 'RemoteSigned' => 'Local scripts and signed downloaded scripts', 'Unrestricted' => 'All scripts']),
            self::e('machine_ps_script_block_logging', 'PowerShell script block logging', 'security', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\PowerShell\\ScriptBlockLogging', 'EnableScriptBlockLogging', 'REG_DWORD', $on, 'Logs what PowerShell runs (event log), useful for investigations.'),
            self::e('machine_rdp_nla', 'Remote Desktop: require Network Level Authentication', 'security', 'MACHINE', self::TS, 'UserAuthentication', 'REG_DWORD', [1 => 'Required', 0 => 'Not required']),
            self::e('machine_remote_assistance_off', 'Remote Assistance requests', 'security', 'MACHINE', self::TS, 'fAllowToGetHelp', 'REG_DWORD', [0 => 'Not allowed', 1 => 'Allowed']),
            self::e('machine_cd_deny_write', 'CD and DVD: deny write', 'drives', 'MACHINE', self::REMOVABLE.'\\{53f56308-b6bf-11d0-94f2-00a0c91efb8b}', 'Deny_Write', 'REG_DWORD', $on),
            self::e('machine_wpd_deny_read', 'Phones and media players: deny read', 'drives', 'MACHINE', self::REMOVABLE.'\\{6AC27878-A6FA-4155-BA85-F98F491D4F33}', 'Deny_Read', 'REG_DWORD', $on),
            self::e('machine_wpd_deny_write', 'Phones and media players: deny write', 'drives', 'MACHINE', self::REMOVABLE.'\\{6AC27878-A6FA-4155-BA85-F98F491D4F33}', 'Deny_Write', 'REG_DWORD', $on),

            // Network and printers.
            self::e('machine_llmnr_off', 'Turn off multicast name resolution (LLMNR)', 'network', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows NT\\DNSClient', 'EnableMulticast', 'REG_DWORD', [0 => 'Off (recommended)', 1 => 'On']),
            self::e('machine_printer_drivers_admins', 'Only administrators install printer drivers', 'network', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows NT\\Printers\\PointAndPrint', 'RestrictDriverInstallationToAdministrators', 'REG_DWORD', [1 => 'Yes (recommended)'], 'DMS does not offer "No": it would let users install printer drivers without an administrator (PrintNightmare). An existing GPO that still holds No is shown and flagged; choose Yes or Not configured to fix it.'),

            // Browsers.
            self::e('machine_edge_homepage', 'Edge: home page', 'browsers', 'MACHINE', self::EDGE, 'HomepageLocation', 'REG_SZ', null, 'For example https://www.example.edu', 2048, '#^https?://\S+$#'),
            self::e('machine_edge_inprivate', 'Edge: InPrivate browsing', 'browsers', 'MACHINE', self::EDGE, 'InPrivateModeAvailability', 'REG_DWORD', [0 => 'Available', 1 => 'Off', 2 => 'Always InPrivate']),
            self::e('machine_edge_devtools', 'Edge: developer tools', 'browsers', 'MACHINE', self::EDGE, 'DeveloperToolsAvailability', 'REG_DWORD', [1 => 'Allowed', 2 => 'Not allowed', 0 => 'Allowed except on force-installed extensions']),
            self::e('machine_edge_password_manager', 'Edge: save passwords', 'browsers', 'MACHINE', self::EDGE, 'PasswordManagerEnabled', 'REG_DWORD', [0 => 'Off (shared PCs)', 1 => 'On']),
            self::e('machine_edge_signin', 'Edge: browser sign-in', 'browsers', 'MACHINE', self::EDGE, 'BrowserSignin', 'REG_DWORD', [0 => 'Off', 1 => 'Allowed', 2 => 'Required']),
            self::e('machine_chrome_homepage', 'Chrome: home page', 'browsers', 'MACHINE', self::CHROME, 'HomepageLocation', 'REG_SZ', null, 'For example https://www.example.edu', 2048, '#^https?://\S+$#'),
            self::e('machine_chrome_incognito', 'Chrome: Incognito mode', 'browsers', 'MACHINE', self::CHROME, 'IncognitoModeAvailability', 'REG_DWORD', [0 => 'Available', 1 => 'Off', 2 => 'Always Incognito']),
            self::e('machine_chrome_devtools', 'Chrome: developer tools', 'browsers', 'MACHINE', self::CHROME, 'DeveloperToolsAvailability', 'REG_DWORD', [1 => 'Allowed', 2 => 'Not allowed', 0 => 'Allowed except on force-installed extensions']),
            self::e('machine_chrome_password_manager', 'Chrome: save passwords', 'browsers', 'MACHINE', self::CHROME, 'PasswordManagerEnabled', 'REG_DWORD', [0 => 'Off (shared PCs)', 1 => 'On']),

            // Privacy and built-in apps.
            self::e('machine_cortana_off', 'Cortana', 'privacy', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\Windows Search', 'AllowCortana', 'REG_DWORD', [0 => 'Off', 1 => 'On']),
            self::e('machine_web_search_off', 'Web results in Windows search', 'privacy', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\Windows Search', 'ConnectedSearchUseWeb', 'REG_DWORD', [0 => 'Off', 1 => 'On']),
            self::e('machine_widgets_off', 'Widgets (news and interests)', 'privacy', 'MACHINE', 'Software\\Policies\\Microsoft\\Dsh', 'AllowNewsAndInterests', 'REG_DWORD', [0 => 'Off', 1 => 'On']),
            self::e('machine_game_dvr_off', 'Xbox Game Bar recording', 'privacy', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\GameDVR', 'AllowGameDVR', 'REG_DWORD', [0 => 'Off', 1 => 'On']),
            self::e('machine_location_off', 'Location services', 'privacy', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\LocationAndSensors', 'DisableLocation', 'REG_DWORD', [1 => 'Off', 0 => 'On']),
            self::e('machine_camera_off', 'Camera', 'privacy', 'MACHINE', 'Software\\Policies\\Microsoft\\Camera', 'AllowCamera', 'REG_DWORD', [0 => 'Not allowed', 1 => 'Allowed']),
            self::e('machine_advertising_id_off', 'Advertising ID', 'privacy', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\AdvertisingInfo', 'DisabledByGroupPolicy', 'REG_DWORD', [1 => 'Off', 0 => 'Users choose']),
            self::e('machine_activity_history_off', 'Activity history (publish)', 'privacy', 'MACHINE', self::WINDOWS_SYSTEM, 'PublishUserActivities', 'REG_DWORD', [0 => 'Off', 1 => 'On']),
            self::e('machine_tips_off', 'Windows tips and "getting started" pop-ups', 'privacy', 'MACHINE', 'Software\\Policies\\Microsoft\\Windows\\CloudContent', 'DisableSoftLanding', 'REG_DWORD', [1 => 'Off', 0 => 'On']),
        ];
    }

    /**
     * Built-in settings plus the organisation's own (Group Policy > Settings list), which appear under "Your own settings".
     *
     * @return list<array<string,mixed>>
     */
    public static function withCustom(): array
    {
        $custom = [];
        foreach (GpoCatalogEntry::query()->orderBy('label')->get() as $row) {
            $custom[] = self::fromEntry($row);
        }

        return array_merge(self::all(), $custom);
    }

    /** An organisation's own or ADMX-imported setting, in the same shape as a built-in catalog entry. */
    public static function fromEntry(GpoCatalogEntry $row): array
    {
        $options = is_array($row->options) && $row->options !== [] ? $row->options : null;
        $range = $row->range_min !== null && $row->range_max !== null ? [$row->range_min, $row->range_max] : null;
        $imported = str_starts_with((string) $row->source, 'admx:');

        return self::e('custom_'.$row->id, $row->label, $imported ? 'admx' : 'custom', $row->class, $row->keyname, $row->valuename, $row->type, $options, $row->help, in_array($row->type, ['REG_SZ', 'REG_EXPAND_SZ'], true) ? 2048 : null, null, $range, true)
            + ['group' => $imported ? ((string) $row->category ?: substr((string) $row->source, 5)) : null];
    }

    public static function find(string $key, ?array $catalog = null): ?array
    {
        foreach ($catalog ?? self::all() as $entry) {
            if ($entry['key'] === $key) {
                return $entry;
            }
        }

        return null;
    }

    /** The catalog entry for a registry setting, or null when it is not in the catalog. */
    public static function match(string $class, string $keyname, string $valuename, ?array $catalog = null): ?array
    {
        foreach ($catalog ?? self::all() as $entry) {
            if ($entry['class'] === strtoupper($class) && strcasecmp($entry['keyname'], $keyname) === 0 && strcasecmp($entry['valuename'], $valuename) === 0) {
                return $entry;
            }
        }

        return null;
    }

    /** The registry entry for a catalog key and a chosen value (checked against the entry's options or range). */
    public static function entryFor(string $key, mixed $value, ?array $catalog = null): GpoRegistryEntry
    {
        $def = self::find($key, $catalog) ?? throw new \InvalidArgumentException('Unknown setting.');
        $value = is_string($value) ? trim($value) : $value;
        if ($def['class'] === 'MACHINE' && ($refusal = \App\Services\Printing\PointAndPrintGuard::violation('HKLM\\'.$def['keyname'], $def['valuename'], $value)) !== null) {
            throw new \InvalidArgumentException('"'.$def['label'].'": '.$refusal);
        }
        if (is_array($def['options']) && ! in_array((string) $value, array_map('strval', array_keys($def['options'])), true)) {
            throw new \InvalidArgumentException('Choose one of the listed values for "'.$def['label'].'".');
        }
        if (is_array($def['range']) && (! is_numeric($value) || (int) $value < $def['range'][0] || (int) $value > $def['range'][1])) {
            throw new \InvalidArgumentException('"'.$def['label'].'" takes a number from '.$def['range'][0].' to '.$def['range'][1].'.');
        }
        if ($def['pattern'] !== null && preg_match($def['pattern'], (string) $value) !== 1) {
            throw new \InvalidArgumentException('"'.$def['label'].'" has an invalid value.');
        }
        if ($def['max_length'] !== null && mb_strlen((string) $value) > $def['max_length']) {
            throw new \InvalidArgumentException('"'.$def['label'].'" takes at most '.$def['max_length'].' characters.');
        }

        return GpoEntryValidator::validate(['class' => $def['class'], 'keyname' => $def['keyname'], 'valuename' => $def['valuename'], 'type' => $def['type'], 'data' => $value]);
    }

    public static function e(string $key, string $label, string $category, string $class, string $keyname, string $valuename, string $type, ?array $options, ?string $help = null, ?int $maxLength = null, ?string $pattern = null, ?array $range = null, bool $custom = false): array
    {
        return compact('key', 'label', 'category', 'class', 'keyname', 'valuename', 'type', 'options', 'help', 'range', 'pattern', 'custom') + ['max_length' => $maxLength];
    }
}
