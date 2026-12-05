using Microsoft.Win32;

namespace Dms.Agent.Core.Patch;

/// <summary>The Windows Update for Business settings DMS can set. Null/absent means "not managed: remove our value".</summary>
public sealed class WuPolicy
{
    public int? QualityDeferralDays { get; init; }
    public int? FeatureDeferralDays { get; init; }
    public bool PauseUpdates { get; init; }
    public string? TargetProductVersion { get; init; }
    public string? TargetReleaseVersion { get; init; }
    public int? ActiveHoursStart { get; init; }
    public int? ActiveHoursEnd { get; init; }
    public int? AutoUpdateOption { get; init; }
    public bool NoAutoUpdate { get; init; }
    public int? ScheduledInstallDay { get; init; }
    public int? ScheduledInstallTime { get; init; }
    public bool NoAutoRebootWithLoggedOnUsers { get; init; }
    public bool ExcludeDrivers { get; init; }
    public string? WsusServer { get; init; }
    public string? WsusStatusServer { get; init; }
}

public sealed record WuPolicyOp(string SubKey, string Name, string Kind, object? Value)
{
    public bool IsDelete => Kind == "delete";
}

public sealed record WuPolicyChange(string Path, object? Before, object? After);

/// <summary>
/// Turns a <see cref="WuPolicy"/> into registry operations and applies them through <see cref="IWuPolicyStore"/>. All values live under
/// <c>HKLM\SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate</c> (and its <c>AU</c> subkey): the keys the "Windows Update" Group Policy
/// templates write, honoured on Windows 10/11 Pro (policy is a local-policy registry value, not a Group Policy Object, so no domain is needed).
/// <list type="bullet">
/// <item>DeferQualityUpdates / DeferQualityUpdatesPeriodInDays (0-30): "Select when Quality Updates are received". Win10 1607+, Pro/Enterprise/Education.
/// https://learn.microsoft.com/windows/deployment/update/waas-wufb-group-policy and policy CSP Update/DeferQualityUpdatesPeriodInDays.</item>
/// <item>DeferFeatureUpdates / DeferFeatureUpdatesPeriodInDays (0-365): "Select when Preview Builds and Feature Updates are received". Win10 1607+.</item>
/// <item>PauseQualityUpdatesStartTime / PauseFeatureUpdatesStartTime (REG_SZ yyyy-MM-dd; pause lasts 35 days from that date): policy CSP
/// Update/PauseQualityUpdatesStartTime and PauseFeatureUpdatesStartTime. Registry value names follow the CSP/ADMX mapping; confirm in the lab.</item>
/// <item>TargetReleaseVersion=1, TargetReleaseVersionInfo ("23H2"), ProductVersion ("Windows 11"): "Select the target Feature Update version".
/// Win10 1803+ (ProductVersion from 21H2/Win11 builds). Policy CSP Update/TargetReleaseVersion, ProductVersion.</item>
/// <item>SetActiveHours=1, ActiveHoursStart/ActiveHoursEnd (0-23, max range 18 h): "Turn off auto-restart for updates during active hours".
/// Policy CSP Update/ActiveHoursStart, ActiveHoursEnd, SetActiveHours (Win10 1607+, Pro).</item>
/// <item>AU\NoAutoUpdate, AU\AUOptions (2 notify download, 3 auto download and notify install, 4 auto download and schedule the install, 5 local admin
/// chooses), AU\ScheduledInstallDay (0 every day, 1-7), AU\ScheduledInstallTime (0-23), AU\NoAutoRebootWithLoggedOnUsers:
/// "Configure Automatic Updates" / "No auto-restart with logged on users for scheduled automatic updates installations".
/// https://learn.microsoft.com/windows/deployment/update/waas-wu-settings (Manage additional Windows Update settings).</item>
/// <item>ExcludeWUDriversInQualityUpdate=1: "Do not include drivers with Windows Updates". Policy CSP Update/ExcludeWUDriversInQualityUpdate.</item>
/// <item>WUServer / WUStatusServer / AU\UseWUServer=1: optional WSUS integration only (WSUS itself needs a Windows Server licence).</item>
/// </list>
/// Note: Windows 10/11 Pro honours these as local policy values; "Select when Quality Updates are received" ignores them on Home. Anything that
/// is only documented through the MDM CSP is listed as such and must be confirmed on the lab VM before being relied on.
/// </summary>
public static class WuPolicyPlanner
{
    public const string AuKey = "AU";
    public const string Root = "";

    /// <summary>Every value DMS may write (so that a value dropped from the policy is removed again).</summary>
    public static readonly IReadOnlyList<(string SubKey, string Name)> Managed =
    [
        (Root, "DeferQualityUpdates"), (Root, "DeferQualityUpdatesPeriodInDays"),
        (Root, "DeferFeatureUpdates"), (Root, "DeferFeatureUpdatesPeriodInDays"),
        (Root, "PauseQualityUpdatesStartTime"), (Root, "PauseFeatureUpdatesStartTime"),
        (Root, "TargetReleaseVersion"), (Root, "TargetReleaseVersionInfo"), (Root, "ProductVersion"),
        (Root, "SetActiveHours"), (Root, "ActiveHoursStart"), (Root, "ActiveHoursEnd"),
        (Root, "ExcludeWUDriversInQualityUpdate"),
        (Root, "WUServer"), (Root, "WUStatusServer"),
        (AuKey, "NoAutoUpdate"), (AuKey, "AUOptions"), (AuKey, "ScheduledInstallDay"), (AuKey, "ScheduledInstallTime"),
        (AuKey, "NoAutoRebootWithLoggedOnUsers"), (AuKey, "UseWUServer"),
    ];

    /// <summary>Validates and converts the policy. Throws <see cref="ArgumentException"/> with a plain-language message.</summary>
    public static List<WuPolicyOp> Plan(WuPolicy policy, DateTimeOffset now)
    {
        Validate(policy);
        var set = new Dictionary<(string, string), WuPolicyOp>();
        void Dword(string sub, string name, int value) => set[(sub, name)] = new WuPolicyOp(sub, name, "dword", value);
        void Str(string sub, string name, string value) => set[(sub, name)] = new WuPolicyOp(sub, name, "string", value);

        if (policy.QualityDeferralDays is { } q)
        {
            Dword(Root, "DeferQualityUpdates", 1);
            Dword(Root, "DeferQualityUpdatesPeriodInDays", q);
        }

        if (policy.FeatureDeferralDays is { } f)
        {
            Dword(Root, "DeferFeatureUpdates", 1);
            Dword(Root, "DeferFeatureUpdatesPeriodInDays", f);
        }

        if (policy.PauseUpdates)
        {
            string date = now.UtcDateTime.ToString("yyyy-MM-dd", System.Globalization.CultureInfo.InvariantCulture);
            Str(Root, "PauseQualityUpdatesStartTime", date);
            Str(Root, "PauseFeatureUpdatesStartTime", date);
        }

        if (!string.IsNullOrWhiteSpace(policy.TargetReleaseVersion))
        {
            Dword(Root, "TargetReleaseVersion", 1);
            Str(Root, "TargetReleaseVersionInfo", policy.TargetReleaseVersion!.Trim());
            Str(Root, "ProductVersion", string.IsNullOrWhiteSpace(policy.TargetProductVersion) ? "Windows 11" : policy.TargetProductVersion!.Trim());
        }

        if (policy.ActiveHoursStart is { } s && policy.ActiveHoursEnd is { } e)
        {
            Dword(Root, "SetActiveHours", 1);
            Dword(Root, "ActiveHoursStart", s);
            Dword(Root, "ActiveHoursEnd", e);
        }

        if (policy.ExcludeDrivers)
        {
            Dword(Root, "ExcludeWUDriversInQualityUpdate", 1);
        }

        if (policy.NoAutoUpdate)
        {
            Dword(AuKey, "NoAutoUpdate", 1);
        }
        else if (policy.AutoUpdateOption is { } au)
        {
            Dword(AuKey, "NoAutoUpdate", 0);
            Dword(AuKey, "AUOptions", au);
            if (au == 4)
            {
                Dword(AuKey, "ScheduledInstallDay", policy.ScheduledInstallDay ?? 0);
                Dword(AuKey, "ScheduledInstallTime", policy.ScheduledInstallTime ?? 3);
            }
        }

        if (policy.NoAutoRebootWithLoggedOnUsers)
        {
            Dword(AuKey, "NoAutoRebootWithLoggedOnUsers", 1);
        }

        if (!string.IsNullOrWhiteSpace(policy.WsusServer))
        {
            Str(Root, "WUServer", policy.WsusServer!.Trim());
            Str(Root, "WUStatusServer", string.IsNullOrWhiteSpace(policy.WsusStatusServer) ? policy.WsusServer!.Trim() : policy.WsusStatusServer!.Trim());
            Dword(AuKey, "UseWUServer", 1);
        }

        var ops = new List<WuPolicyOp>();
        foreach ((string sub, string name) in Managed)
        {
            ops.Add(set.TryGetValue((sub, name), out WuPolicyOp? op) ? op : new WuPolicyOp(sub, name, "delete", null));
        }

        return ops;
    }

    public static List<WuPolicyOp> PlanRemoveAll() => Managed.Select(m => new WuPolicyOp(m.SubKey, m.Name, "delete", null)).ToList();

    public static void Validate(WuPolicy p)
    {
        static void Range(int? v, int lo, int hi, string what)
        {
            if (v is { } x && (x < lo || x > hi))
            {
                throw new ArgumentException($"{what} must be between {lo} and {hi}.");
            }
        }

        Range(p.QualityDeferralDays, 0, 30, "Quality update deferral (days)");
        Range(p.FeatureDeferralDays, 0, 365, "Feature update deferral (days)");
        Range(p.ActiveHoursStart, 0, 23, "Active hours start");
        Range(p.ActiveHoursEnd, 0, 23, "Active hours end");
        Range(p.ScheduledInstallDay, 0, 7, "Scheduled install day");
        Range(p.ScheduledInstallTime, 0, 23, "Scheduled install hour");
        if ((p.ActiveHoursStart is null) != (p.ActiveHoursEnd is null))
        {
            throw new ArgumentException("Active hours need both a start and an end.");
        }

        if (p.ActiveHoursStart is { } s && p.ActiveHoursEnd is { } e && ((e - s + 24) % 24) > 18)
        {
            throw new ArgumentException("Active hours can span at most 18 hours.");
        }

        if (p.AutoUpdateOption is { } au && au is < 2 or > 5)
        {
            throw new ArgumentException("Auto-update behaviour must be 2, 3, 4 or 5.");
        }

        if (!string.IsNullOrWhiteSpace(p.TargetReleaseVersion) && !System.Text.RegularExpressions.Regex.IsMatch(p.TargetReleaseVersion!.Trim(), "^[0-9]{2}H[12]$"))
        {
            throw new ArgumentException("Target release version looks like 23H2 or 24H2.");
        }

        foreach (string? url in new[] { p.WsusServer, p.WsusStatusServer })
        {
            if (!string.IsNullOrWhiteSpace(url) && !(Uri.TryCreate(url, UriKind.Absolute, out Uri? u) && (u.Scheme == Uri.UriSchemeHttp || u.Scheme == Uri.UriSchemeHttps)))
            {
                throw new ArgumentException("A WSUS address must be an http(s) URL.");
            }
        }
    }

    /// <summary>Applies the operations; returns only what actually changed (before/after).</summary>
    public static List<WuPolicyChange> Apply(IWuPolicyStore store, IEnumerable<WuPolicyOp> ops)
    {
        var changes = new List<WuPolicyChange>();
        foreach (WuPolicyOp op in ops)
        {
            object? before = store.Get(op.SubKey, op.Name);
            string path = (op.SubKey.Length == 0 ? string.Empty : op.SubKey + "\\") + op.Name;
            if (op.IsDelete)
            {
                if (before is not null)
                {
                    store.Delete(op.SubKey, op.Name);
                    changes.Add(new WuPolicyChange(path, before, null));
                }

                continue;
            }

            if (Equals(before?.ToString(), op.Value?.ToString()))
            {
                continue;
            }

            if (op.Kind == "dword")
            {
                store.SetDword(op.SubKey, op.Name, (int)op.Value!);
            }
            else
            {
                store.SetString(op.SubKey, op.Name, (string)op.Value!);
            }

            changes.Add(new WuPolicyChange(path, before, op.Value));
        }

        return changes;
    }
}

/// <summary>Registry store for <see cref="WuPolicyPlanner"/>. Writes HKLM; only used by the production handler, never by tests.</summary>
internal sealed class RegistryWuPolicyStore : IWuPolicyStore
{
    private const string Base = @"SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate";

    private static string Path(string subKey) => subKey.Length == 0 ? Base : Base + "\\" + subKey;

    public object? Get(string subKey, string name)
    {
        using RegistryKey? key = Registry.LocalMachine.OpenSubKey(Path(subKey), writable: false);
        return key?.GetValue(name);
    }

    public void SetDword(string subKey, string name, int value)
    {
        using RegistryKey key = Registry.LocalMachine.CreateSubKey(Path(subKey), writable: true);
        key.SetValue(name, value, RegistryValueKind.DWord);
    }

    public void SetString(string subKey, string name, string value)
    {
        using RegistryKey key = Registry.LocalMachine.CreateSubKey(Path(subKey), writable: true);
        key.SetValue(name, value, RegistryValueKind.String);
    }

    public void Delete(string subKey, string name)
    {
        using RegistryKey? key = Registry.LocalMachine.OpenSubKey(Path(subKey), writable: true);
        key?.DeleteValue(name, false);
    }
}
