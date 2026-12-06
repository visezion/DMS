using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Core.Exclusions;

/// <summary>How a deny rule matches.</summary>
internal enum RuleMode
{
    /// <summary>Only the path itself is denied; anything below it is allowed.</summary>
    Exact,

    /// <summary>The path, everything below it AND every ancestor of it (an ancestor would include it) are denied.</summary>
    Subtree,

    /// <summary>Every entry directly inside the folder is denied (files and folders), deeper paths are not.</summary>
    DirectChildren,
}

/// <summary>One deny rule. <c>*</c> segments match any single segment (drive letter, user name).</summary>
internal sealed record DenyRule(string[] Pattern, RuleMode Mode, string Reason)
{
    public static DenyRule Exact(string pattern, string reason) => new(pattern.Split('\\'), RuleMode.Exact, reason);

    public static DenyRule Subtree(string pattern, string reason) => new(pattern.Split('\\'), RuleMode.Subtree, reason);

    public static DenyRule DirectChildren(string pattern, string reason) => new(pattern.Split('\\'), RuleMode.DirectChildren, reason);

    public string Text => string.Join('\\', Pattern);
}

/// <summary>A file name that is denied in every directory.</summary>
internal sealed record LeafRule(string Name, bool Prefixed, string Reason)
{
    public bool Matches(string leaf) =>
        leaf.Equals(Name, StringComparison.OrdinalIgnoreCase)
        || (Prefixed && leaf.StartsWith(Name + ".", StringComparison.OrdinalIgnoreCase));
}

/// <summary>Result of evaluating a path against the deny-list.</summary>
public sealed record PolicyDecision(bool Allowed, string? Reason, string? Rule)
{
    public static PolicyDecision Allow { get; } = new(true, null, null);
}

/// <summary>
/// The exclusion deny-list (contract section 3). Exclusions let writes bypass the write filter and persist across
/// restores, so anything that would let unauthorised system changes persist is rejected with <c>exclusion_denied</c>:
/// volume roots, the Windows and System32 folders, driver stores, Program Files roots, user profile roots, autorun
/// locations, boot files, registry hives, the Services key, autorun keys and Winlogon, plus the DMS binaries and the
/// DMS tamper-protection data. Matching works on normalised paths (see <see cref="PathNormalizer"/>).
/// </summary>
public sealed class ExclusionPolicy
{
    /// <summary>
    /// The machine account secret. It must never be excluded as a plain registry key (Microsoft: "Don't add exclusions for
    /// HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC"); the UWF provider persists it through the dedicated
    /// <c>PersistDomainSecretKey</c> setting instead. The policy therefore accepts this exact key and nothing below it.
    /// </summary>
    public const string DomainSecretKey = @"HKLM\SECURITY\Policy\Secrets\$MACHINE.ACC";

    private static readonly IReadOnlyList<DenyRule> FileRules =
    [
        // Microsoft "never exclude" list (UWF common exclusions): BOOTSTAT.DAT in these places causes stop 0x7E when excluded.
        // They come first so that the reason names the real hazard rather than the generic "inside System32" one.
        // (The leaf-name rules below catch the same file anywhere else.)
        DenyRule.Exact(@"*\Windows\BOOTSTAT.DAT", BootStatReason),
        DenyRule.Exact(@"*\Windows\System32\BOOTSTAT.DAT", BootStatReason),
        DenyRule.Exact(@"*\Boot\BOOTSTAT.DAT", BootStatReason),
        DenyRule.Exact(@"*\EFI\Microsoft\Boot\BOOTSTAT.DAT", BootStatReason),

        DenyRule.Exact("*", "volume root"),
        DenyRule.Exact(@"*\Windows", "Windows folder"),
        DenyRule.Exact(@"*\Windows\System32", "System32 folder"),
        DenyRule.Exact(@"*\Windows\SysWOW64", "SysWOW64 folder"),
        // New files in the system folders sit on the DLL/EXE search path, so nothing may be excluded directly inside them.
        DenyRule.DirectChildren(@"*\Windows\System32", "entry directly inside System32 (executable search path)"),
        DenyRule.DirectChildren(@"*\Windows\SysWOW64", "entry directly inside SysWOW64 (executable search path)"),
        DenyRule.Subtree(@"*\Windows\System32\WindowsPowerShell", "PowerShell modules and profiles"),
        DenyRule.Subtree(@"*\Windows\SysWOW64\WindowsPowerShell", "PowerShell modules and profiles"),
        DenyRule.Exact(@"*\Program Files", "Program Files root"),
        DenyRule.Exact(@"*\Program Files (x86)", "Program Files (x86) root"),
        DenyRule.Exact(@"*\ProgramData", "ProgramData root"),
        DenyRule.Exact(@"*\Users", "user profiles root"),
        DenyRule.Exact(@"*\Users\*", "user profile root"),

        DenyRule.Subtree(@"*\Windows\System32\config", "registry hive files"),
        DenyRule.Subtree(@"*\Windows\System32\drivers", "driver store"),
        DenyRule.Subtree(@"*\Windows\System32\DriverStore", "driver store"),
        DenyRule.Subtree(@"*\Windows\System32\spool\drivers", "printer driver store"),
        DenyRule.Subtree(@"*\Windows\inf", "driver installation files"),
        DenyRule.Subtree(@"*\Windows\System32\CodeIntegrity", "code integrity policy"),
        DenyRule.Subtree(@"*\Windows\System32\catroot", "signature catalogs"),
        DenyRule.Subtree(@"*\Windows\System32\catroot2", "signature catalogs"),
        DenyRule.Subtree(@"*\Windows\System32\Tasks", "scheduled tasks"),
        DenyRule.Subtree(@"*\Windows\Tasks", "scheduled tasks"),
        DenyRule.Subtree(@"*\Windows\System32\GroupPolicy", "group policy"),
        DenyRule.Subtree(@"*\Windows\System32\GroupPolicyUsers", "group policy"),
        DenyRule.Subtree(@"*\Windows\System32\wbem", "WMI repository and providers"),
        DenyRule.Subtree(@"*\Windows\WinSxS", "component store"),
        DenyRule.Subtree(@"*\Windows\servicing", "servicing stack"),
        DenyRule.Subtree(@"*\Windows\Boot", "boot files"),
        DenyRule.Subtree(@"*\Boot", "boot files"),
        DenyRule.Subtree(@"*\EFI", "boot files"),
        DenyRule.Subtree(@"*\bootmgr", "boot manager"),
        DenyRule.Subtree(@"*\BOOTNXT", "boot manager"),
        DenyRule.Subtree(@"*\Recovery", "recovery environment"),
        DenyRule.Subtree(@"*\System Volume Information", "system volume information"),
        DenyRule.Subtree(@"*\pagefile.sys", "paging file (unsupported by UWF)"),
        DenyRule.Subtree(@"*\swapfile.sys", "paging file (unsupported by UWF)"),
        DenyRule.Subtree(@"*\hiberfil.sys", "hibernation file"),
        DenyRule.Subtree(@"*\ProgramData\Microsoft\Windows\Start Menu\Programs\StartUp", "autorun folder"),
        DenyRule.Subtree(@"*\Users\*\AppData\Roaming\Microsoft\Windows\Start Menu\Programs\Startup", "autorun folder"),
        DenyRule.Subtree(@"*\Users\*\NTUSER.DAT", "user registry hive"),
        DenyRule.Subtree(@"*\Program Files\DMS Freeze", "DMS Freeze binaries"),
        DenyRule.Subtree(@"*\Program Files\DMS Agent", "DMS agent binaries"),
        DenyRule.Subtree(@"*\ProgramData\DMS\Security", "DMS tamper protection data"),
        DenyRule.Subtree(@"*\ProgramData\DMS\agent\agent", "DMS agent binaries"),
        DenyRule.Subtree(@"*\ProgramData\DMS\agent\installer", "DMS agent installer scripts"),
    ];

    private const string BootStatReason = "BOOTSTAT.DAT (excluding it causes stop error 0x7E)";

    /// <summary>
    /// Files that must never be excluded WHEREVER they are (Microsoft's "never exclude" list): user registry hives
    /// (NTUSER.DAT, UsrClass.dat and their transaction logs), BOOTSTAT.DAT and the paging, swap and hibernation files.
    /// Matched on the final path segment, case-insensitively; <c>Prefixed</c> also matches <c>name.LOG1</c> style companions.
    /// </summary>
    private static readonly IReadOnlyList<LeafRule> LeafRules =
    [
        new("NTUSER.DAT", Prefixed: true, "user registry hive (NTUSER.DAT)"),
        new("UsrClass.dat", Prefixed: true, "user classes registry hive (UsrClass.dat)"),
        new("BOOTSTAT.DAT", Prefixed: false, BootStatReason),
        new("pagefile.sys", Prefixed: false, "paging file (unsupported by UWF)"),
        new("swapfile.sys", Prefixed: false, "paging file (unsupported by UWF)"),
        new("hiberfil.sys", Prefixed: false, "hibernation file"),
    ];

    private static readonly IReadOnlyList<DenyRule> RegistryRules =
    [
        DenyRule.Exact("HKLM", "registry root"),

        DenyRule.Subtree(@"HKLM\SAM", "SAM hive"),
        DenyRule.Subtree(@"HKLM\SECURITY", "SECURITY hive"),
        DenyRule.Subtree(@"HKLM\BCD00000000", "boot configuration data"),
        DenyRule.Subtree(@"HKLM\COMPONENTS", "component store hive"),
        DenyRule.Subtree(@"HKLM\HARDWARE", "volatile hardware hive"),

        DenyRule.Subtree(@"HKLM\SYSTEM\CurrentControlSet\Services", "services and drivers"),
        DenyRule.Subtree(@"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager", "session manager (boot execute, file rename operations)"),
        DenyRule.Subtree(@"HKLM\SYSTEM\CurrentControlSet\Control\Lsa", "local security authority"),
        DenyRule.Subtree(@"HKLM\SYSTEM\CurrentControlSet\Control\SecurityProviders", "security providers"),
        DenyRule.Subtree(@"HKLM\SYSTEM\CurrentControlSet\Control\SafeBoot", "safe boot configuration"),
        DenyRule.Subtree(@"HKLM\SYSTEM\CurrentControlSet\Control\Class", "device class and filter drivers"),
        DenyRule.Subtree(@"HKLM\SYSTEM\CurrentControlSet\Control\CI", "code integrity configuration"),
        DenyRule.Subtree(@"HKLM\SYSTEM\CurrentControlSet\Control\Print\Monitors", "print monitors"),
        DenyRule.Subtree(@"HKLM\SYSTEM\CurrentControlSet\Control\NetworkProvider", "network providers"),

        DenyRule.Subtree(@"HKLM\SOFTWARE\Classes", "file associations and shell handlers"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Run", "autorun key"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\RunOnce", "autorun key"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\RunOnceEx", "autorun key"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\RunServices", "autorun key"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\RunServicesOnce", "autorun key"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\Explorer\Run", "autorun key"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Policies\System", "security policy (UAC)"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Explorer\ShellServiceObjectDelayLoad", "autorun key"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Explorer\Browser Helper Objects", "autorun key"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\ShellExecuteHooks", "autorun key"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Authentication", "credential providers"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Winlogon", "Winlogon"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Image File Execution Options", "debugger hijack key"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Windows", "AppInit_DLLs"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\AeDebug", "debugger hijack key"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\SilentProcessExit", "process exit monitor"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Svchost", "service host groups"),
        DenyRule.Subtree(@"HKLM\SOFTWARE\Microsoft\Active Setup\Installed Components", "autorun key"),
    ];

    private static readonly string[] DomainSecretSegments = ["HKLM", "SECURITY", "Policy", "Secrets", "$MACHINE.ACC"];

    private readonly IPlatform _platform;
    private readonly IFileSystem? _fileSystem;

    public ExclusionPolicy(IPlatform platform, IFileSystem? fileSystem = null)
    {
        _platform = platform;
        _fileSystem = fileSystem;
    }

    public NormalizedPath NormalizeFile(string? raw) => PathNormalizer.NormalizeFile(raw, _platform, _fileSystem);

    public NormalizedPath NormalizeRegistry(string? raw) => PathNormalizer.NormalizeRegistry(raw);

    public PolicyDecision EvaluateFile(NormalizedPath path)
    {
        string[] segments = path.Segments.ToArray();
        PolicyDecision byLocation = Evaluate(segments, FileRules);
        if (!byLocation.Allowed)
        {
            return byLocation;
        }

        // Files that must never be excluded wherever they are (user hives, BOOTSTAT.DAT, paging/swap/hibernation files).
        if (segments.Length >= 2)
        {
            string leaf = segments[^1];
            foreach (LeafRule rule in LeafRules)
            {
                if (rule.Matches(leaf))
                {
                    return new PolicyDecision(false, rule.Reason, @"*\" + rule.Name + (rule.Prefixed ? "[.*]" : string.Empty));
                }
            }
        }

        return PolicyDecision.Allow;
    }

    public PolicyDecision EvaluateRegistry(NormalizedPath path)
    {
        string[] segments = PathNormalizer.RegistryComparisonSegments(path);
        if (IsDomainSecret(segments))
        {
            return PolicyDecision.Allow;
        }

        return Evaluate(segments, RegistryRules);
    }

    /// <summary>True when the path is exactly the machine account secret key.</summary>
    public static bool IsDomainSecretKey(NormalizedPath path) => path.IsRegistry && IsDomainSecret(path.Segments.ToArray());

    /// <summary>Normalises and validates a file exclusion; throws <c>exclusion_denied</c> or <c>invalid_request</c>.</summary>
    public ExclusionEntry ValidateFile(string? raw, string source)
    {
        NormalizedPath path = NormalizeFile(raw);
        PolicyDecision decision = EvaluateFile(path);
        if (!decision.Allowed)
        {
            throw Denied("File", path.Text, decision);
        }

        return new ExclusionEntry(ExclusionKind.File, path.Text) { Source = source };
    }

    /// <summary>
    /// Validates an exclusion the ENGINE defines (its own data directories, built-in presets), never one from a configuration. The deny-list
    /// still applies, but the path may cross a junction: providers that keep engine state outside the protected disk (DMS Native Protection)
    /// put junctions on exactly these directories, and the junction check exists to stop user-supplied paths from escaping the deny-list.
    /// </summary>
    public ExclusionEntry ValidateEngineDefinedFile(string? raw, string source)
    {
        NormalizedPath path = PathNormalizer.NormalizeFile(raw, _platform, fileSystem: null);
        PolicyDecision decision = EvaluateFile(path);
        if (!decision.Allowed)
        {
            throw Denied("File", path.Text, decision);
        }

        return new ExclusionEntry(ExclusionKind.File, path.Text) { Source = source };
    }

    /// <summary>Normalises and validates a registry exclusion; throws <c>exclusion_denied</c> or <c>invalid_request</c>.</summary>
    public ExclusionEntry ValidateRegistry(string? raw, string source)
    {
        NormalizedPath path = NormalizeRegistry(raw);
        PolicyDecision decision = EvaluateRegistry(path);
        if (!decision.Allowed)
        {
            throw Denied("Registry", path.Text, decision);
        }

        return new ExclusionEntry(ExclusionKind.Registry, path.Text) { Source = source };
    }

    private static bool IsDomainSecret(string[] segments) =>
        segments.Length == DomainSecretSegments.Length
        && segments.Zip(DomainSecretSegments).All(pair => string.Equals(pair.First, pair.Second, StringComparison.OrdinalIgnoreCase));

    private static PolicyDecision Evaluate(string[] candidate, IReadOnlyList<DenyRule> rules)
    {
        foreach (DenyRule rule in rules)
        {
            string[] pattern = rule.Pattern;
            switch (rule.Mode)
            {
                case RuleMode.Exact:
                    if (pattern.Length == candidate.Length && PrefixMatches(pattern, candidate, pattern.Length))
                    {
                        return new PolicyDecision(false, rule.Reason, rule.Text);
                    }

                    break;

                case RuleMode.DirectChildren:
                    if (candidate.Length == pattern.Length + 1 && PrefixMatches(pattern, candidate, pattern.Length))
                    {
                        return new PolicyDecision(false, rule.Reason, rule.Text + @"\*");
                    }

                    break;

                case RuleMode.Subtree:
                    if (candidate.Length >= pattern.Length && PrefixMatches(pattern, candidate, pattern.Length))
                    {
                        return new PolicyDecision(false, $"{rule.Reason} (protected location)", rule.Text);
                    }

                    if (candidate.Length < pattern.Length && PrefixMatches(pattern, candidate, candidate.Length))
                    {
                        return new PolicyDecision(false, $"would include a protected location: {rule.Reason}", rule.Text);
                    }

                    break;
            }
        }

        return PolicyDecision.Allow;
    }

    private static bool PrefixMatches(string[] pattern, string[] candidate, int length)
    {
        for (int i = 0; i < length; i++)
        {
            if (pattern[i] != "*" && !string.Equals(pattern[i], candidate[i], StringComparison.OrdinalIgnoreCase))
            {
                return false;
            }
        }

        return true;
    }

    private static FreezeException Denied(string kind, string path, PolicyDecision decision) =>
        new(ErrorCodes.ExclusionDenied,
            $"{kind} exclusion '{path}' is not allowed: {decision.Reason}.",
            new Dictionary<string, object?> { ["path"] = path, ["rule"] = decision.Rule, ["reason"] = decision.Reason });
}
