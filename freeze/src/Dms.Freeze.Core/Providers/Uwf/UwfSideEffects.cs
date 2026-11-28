using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Providers.Uwf;

/// <summary>One documented side effect and, when it could be probed, whether the feature is currently on.</summary>
public sealed record SideEffectState(string Id, string Description, bool? Enabled, string Detail);

/// <summary>
/// The system changes Microsoft documents for the Unified Write Filter (Microsoft Learn, "Unified Write Filter (UWF) feature",
/// section "Turn on UWF"). The first time UWF is enabled it turns OFF paging files, System Restore, SuperFetch (the SysMain
/// service), file indexing, fast boot and the defragmentation service and sets the BCD <c>bootstatuspolicy</c> to
/// <c>ignoreallfailures</c>; "if you disable it after enabling, the features above will not be turned on automatically".
/// While UWF is enabled, outside servicing mode, Windows Update, Microsoft Store updates, registry reorganization and the
/// maintenance hour are blocked through policy values (they return when the filter is disabled and the device enters servicing mode).
/// </summary>
public static class UwfSideEffects
{
    public const string Source = "Microsoft Learn: Unified Write Filter (UWF) feature, 'Turn on UWF'";

    /// <summary>Changes made when the filter is first enabled and NOT undone when it is disabled.</summary>
    public static readonly IReadOnlyList<(string Id, string Description)> FirstEnableChanges =
    [
        ("paging_files", "paging files are disabled"),
        ("system_restore", "System Restore is disabled"),
        ("sysmain", "SuperFetch (the SysMain service) is disabled"),
        ("search_indexing", "file indexing (the Windows Search service) is turned off"),
        ("fast_boot", "fast startup (fast boot) is disabled"),
        ("defrag", "the defragmentation service (Optimize drives) is turned off"),
        ("bootstatuspolicy", "the BCD setting bootstatuspolicy is set to ignoreallfailures"),
    ];

    /// <summary>Blocked while the filter is on, outside servicing mode (restored when the filter is disabled and servicing mode is entered).</summary>
    public static readonly IReadOnlyList<(string Id, string Description)> BlockedOutsideServicing =
    [
        ("windows_update", "Windows Update (policy NoAutoUpdate)"),
        ("store_update", "Microsoft Store app updates (policy AutoDownload)"),
        ("registry_reorganization", "registry reorganization (RegistryReorganizationLimitDays)"),
        ("maintenance_hour", "the automatic maintenance hour (MaintenanceDisabled)"),
    ];

    private const string MemoryManagement = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Memory Management";
    private const string SessionPower = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Power";
    private const string FastStartupPolicy = @"HKLM\SOFTWARE\Policies\Microsoft\Windows\System";
    private const string SystemRestore = @"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\SystemRestore";
    private const string SystemRestorePolicy = @"HKLM\SOFTWARE\Policies\Microsoft\Windows NT\SystemRestore";

    /// <summary>The documented side effects as a structure for the provider's <c>details</c> (plus the current state when a registry is given).</summary>
    public static Dictionary<string, object?> Describe(IRegistryAccess? registry)
    {
        var details = new Dictionary<string, object?>
        {
            ["source"] = Source,
            ["changed_when_the_filter_is_first_enabled"] = FirstEnableChanges
                .Select(c => new Dictionary<string, object?>
                {
                    ["id"] = c.Id,
                    ["description"] = c.Description,
                    ["restored_when_the_filter_is_disabled"] = false,
                })
                .ToList(),
            ["blocked_outside_servicing_mode"] = BlockedOutsideServicing
                .Select(c => new Dictionary<string, object?> { ["id"] = c.Id, ["description"] = c.Description })
                .ToList(),
            ["note"] = "the first group is NOT undone when the filter is disabled; the second group returns when the filter is disabled and the device enters servicing mode",
        };

        if (registry is not null)
        {
            IReadOnlyList<SideEffectState> probes = Probe(registry);
            details["currently_enabled"] = probes.Where(p => p.Enabled == true).Select(p => p.Id).ToList();
            details["currently_disabled"] = probes.Where(p => p.Enabled == false).Select(p => p.Id).ToList();
            details["currently_unknown"] = probes.Where(p => p.Enabled is null).Select(p => p.Id).ToList();
        }

        return details;
    }

    /// <summary>
    /// Reads, from the registry only, whether each feature that enabling the filter turns off is currently on. Best effort:
    /// a value that cannot be read yields <c>null</c> (unknown). <c>bootstatuspolicy</c> lives in the BCD store and is not probed.
    /// </summary>
    public static IReadOnlyList<SideEffectState> Probe(IRegistryAccess registry)
    {
        var list = new List<SideEffectState>
        {
            PagingFiles(registry),
            RestorePoints(registry),
            ServiceStart(registry, "sysmain", "SysMain", "SuperFetch (SysMain service)"),
            ServiceStart(registry, "search_indexing", "WSearch", "Windows Search (file indexing) service"),
            FastBoot(registry),
            ServiceStart(registry, "defrag", "defragsvc", "Optimize drives (defragmentation) service"),
        };

        return list;
    }

    private static SideEffectState PagingFiles(IRegistryAccess registry)
    {
        object? value = registry.GetValue(MemoryManagement, "PagingFiles");
        string[]? entries = value switch
        {
            string[] many => many,
            string one => [one],
            _ => null,
        };

        if (entries is null)
        {
            return new SideEffectState("paging_files", "paging files", null, "PagingFiles is not readable");
        }

        bool any = entries.Any(e => !string.IsNullOrWhiteSpace(e));
        return new SideEffectState("paging_files", "paging files", any, any ? "a paging file is configured" : "no paging file is configured");
    }

    private static SideEffectState RestorePoints(IRegistryAccess registry)
    {
        int? policy = registry.GetDword(SystemRestorePolicy, "DisableSR");
        if (policy == 1)
        {
            return new SideEffectState("system_restore", "System Restore", false, "disabled by policy (DisableSR=1)");
        }

        int? interval = registry.GetDword(SystemRestore, "RPSessionInterval");
        return interval switch
        {
            0 => new SideEffectState("system_restore", "System Restore", false, "RPSessionInterval=0"),
            1 or 2 => new SideEffectState("system_restore", "System Restore", true, $"RPSessionInterval={interval}"),
            _ => new SideEffectState("system_restore", "System Restore", null, "RPSessionInterval is not readable"),
        };
    }

    private static SideEffectState ServiceStart(IRegistryAccess registry, string id, string service, string description)
    {
        int? start = registry.GetDword($@"HKLM\SYSTEM\CurrentControlSet\Services\{service}", "Start");
        return start switch
        {
            4 => new SideEffectState(id, description, false, "start type is Disabled"),
            0 or 1 or 2 or 3 => new SideEffectState(id, description, true, $"start type is {start} (not Disabled)"),
            _ => new SideEffectState(id, description, null, "the service start type is not readable"),
        };
    }

    private static SideEffectState FastBoot(IRegistryAccess registry)
    {
        int? setting = registry.GetDword(FastStartupPolicy, "HiberbootEnabled") ?? registry.GetDword(SessionPower, "HiberbootEnabled");
        return setting switch
        {
            0 => new SideEffectState("fast_boot", "fast startup", false, "HiberbootEnabled=0"),
            null => new SideEffectState("fast_boot", "fast startup", null, "HiberbootEnabled is not readable"),
            _ => new SideEffectState("fast_boot", "fast startup", true, $"HiberbootEnabled={setting}"),
        };
    }
}
