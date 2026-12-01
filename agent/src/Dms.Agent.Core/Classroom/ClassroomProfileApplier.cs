using System.Text;
using Dms.Agent.Core.Lockdown;

namespace Dms.Agent.Core.Classroom;

/// <summary>
/// Turns a <see cref="ClassroomProfile"/> into machine policy and takes it away again. Everything it writes is snapshotted first and restored on revert,
/// so a policy that another DMS rule (or a group policy) had set before the class is back afterwards.
///
/// Browser policies (the robust part of web filtering, for Edge and Chrome only):
///   Edge:   https://learn.microsoft.com/deployedge/microsoft-edge-policies  (URLBlocklist, URLAllowlist, DnsOverHttpsMode, InPrivateModeAvailability,
///           DeveloperToolsAvailability, PrintingEnabled, DefaultClipboardSetting)
///   Chrome: https://chromeenterprise.google/policies/  (the same names; IncognitoModeAvailability instead of InPrivateModeAvailability)
/// A list policy is a key whose values are named 1, 2, 3...; allow-list mode is <c>URLBlocklist = ["*"]</c> plus <c>URLAllowlist = [domains]</c>.
/// Removable storage: ADMX "All Removable Storage classes: Deny all access" = <c>Deny_All</c> under Windows\RemovableStorageDevices.
/// Clipboard history / cross-device clipboard: System\AllowClipboardHistory and AllowCrossDeviceClipboard (they do NOT stop copy and paste inside a PC).
/// The hosts-file deny list is a second layer for programs other than the browsers; it is bypassed by an IP address, DNS-over-HTTPS in other programs or an administrator.
/// </summary>
public sealed class ClassroomProfileApplier(IPolicyRegistry registry, IHostsFile hosts)
{
    public const string HostsBegin = "# DMS-CLASSROOM-BEGIN (managed by DMS; removed when the class ends)";
    public const string HostsEnd = "# DMS-CLASSROOM-END";

    private const string EdgeKey = @"SOFTWARE\Policies\Microsoft\Edge";
    private const string ChromeKey = @"SOFTWARE\Policies\Google\Chrome";
    private const string RemovableKey = @"SOFTWARE\Policies\Microsoft\Windows\RemovableStorageDevices";
    private const string WindowsSystemKey = @"SOFTWARE\Policies\Microsoft\Windows\System";

    /// <summary>The settings that follow from the profile (exam mode switches on a whole set).</summary>
    public static ClassroomProfile Effective(ClassroomProfile p) => p.ExamMode
        ? p with { UsbBlock = true, BlockMessaging = true }
        : p;

    public IReadOnlyList<RegistrySnapshot> Apply(ClassroomProfile profile, bool hostsToo, out bool hostsApplied)
    {
        ClassroomProfile p = Effective(profile);
        var snapshots = new List<RegistrySnapshot>();
        foreach (string browserKey in new[] { EdgeKey, ChromeKey })
        {
            if (p.WebMode == "allow")
            {
                WriteList(snapshots, browserKey + @"\URLBlocklist", ["*"]);
                WriteList(snapshots, browserKey + @"\URLAllowlist", p.WebDomains);
            }
            else if (p.WebMode == "deny")
            {
                WriteList(snapshots, browserKey + @"\URLBlocklist", p.WebDomains);
            }

            if (p.WebMode != "off" || p.ExamMode)
            {
                WriteString(snapshots, browserKey, "DnsOverHttpsMode", "off"); // else the browser resolves names around the hosts file
            }
        }

        if (p.ExamMode)
        {
            WriteDword(snapshots, EdgeKey, "InPrivateModeAvailability", 1);
            WriteDword(snapshots, ChromeKey, "IncognitoModeAvailability", 1);
            foreach (string k in new[] { EdgeKey, ChromeKey })
            {
                WriteDword(snapshots, k, "DeveloperToolsAvailability", 2);
                WriteDword(snapshots, k, "PrintingEnabled", 0);
                WriteDword(snapshots, k, "DefaultClipboardSetting", 2);
            }

            WriteDword(snapshots, WindowsSystemKey, "AllowClipboardHistory", 0);
            WriteDword(snapshots, WindowsSystemKey, "AllowCrossDeviceClipboard", 0);
        }

        if (p.UsbBlock)
        {
            WriteDword(snapshots, RemovableKey, "Deny_All", 1);
        }

        hostsApplied = false;
        if (hostsToo && p.WebMode == "deny" && p.WebDomains.Count > 0)
        {
            hosts.WriteAll(WithHostsBlock(hosts.ReadAll(), p.WebDomains));
            hostsApplied = true;
        }

        return snapshots;
    }

    /// <summary>Puts every snapshotted value back (in reverse order) and removes the hosts section. Returns the number of problems (never throws).</summary>
    public int Revert(IReadOnlyList<RegistrySnapshot> snapshots, bool hostsApplied)
    {
        int problems = 0;
        for (int i = snapshots.Count - 1; i >= 0; i--)
        {
            RegistrySnapshot s = snapshots[i];
            try
            {
                if (s.Kind == "tree")
                {
                    registry.DeleteSubKeyTree(s.SubKey);
                    if (s.Existed && s.TreeValues is not null)
                    {
                        foreach (KeyValuePair<string, string> kv in s.TreeValues)
                        {
                            registry.SetString(s.SubKey, kv.Key, kv.Value);
                        }
                    }
                }
                else if (!s.Existed)
                {
                    registry.DeleteValue(s.SubKey, s.Name!);
                }
                else if (s.Kind == "dword" && s.DwordValue is int d)
                {
                    registry.SetDword(s.SubKey, s.Name!, d);
                }
                else if (s.StringValue is not null)
                {
                    registry.SetString(s.SubKey, s.Name!, s.StringValue);
                }
            }
            catch (Exception)
            {
                problems++;
            }
        }

        if (hostsApplied || HasHostsBlock())
        {
            try
            {
                hosts.WriteAll(WithoutHostsBlock(hosts.ReadAll()));
            }
            catch (Exception)
            {
                problems++;
            }
        }

        return problems;
    }

    public bool HasHostsBlock()
    {
        try
        {
            return hosts.ReadAll().Contains(HostsBegin, StringComparison.Ordinal);
        }
        catch (Exception)
        {
            return false;
        }
    }

    public static string WithHostsBlock(string existing, IEnumerable<string> domains)
    {
        string clean = WithoutHostsBlock(existing);
        var sb = new StringBuilder(clean);
        if (sb.Length > 0 && !clean.EndsWith('\n'))
        {
            sb.Append("\r\n");
        }

        sb.Append(HostsBegin).Append("\r\n");
        foreach (string d in domains)
        {
            sb.Append("0.0.0.0 ").Append(d).Append("\r\n");
            sb.Append("0.0.0.0 www.").Append(d).Append("\r\n");
        }

        sb.Append(HostsEnd).Append("\r\n");
        return sb.ToString();
    }

    public static string WithoutHostsBlock(string text)
    {
        int begin = text.IndexOf(HostsBegin, StringComparison.Ordinal);
        if (begin < 0)
        {
            return text;
        }

        int end = text.IndexOf(HostsEnd, begin, StringComparison.Ordinal);
        if (end < 0)
        {
            return text[..begin].TrimEnd('\r', '\n') + (begin > 0 ? "\r\n" : string.Empty);
        }

        int after = end + HostsEnd.Length;
        while (after < text.Length && (text[after] == '\r' || text[after] == '\n'))
        {
            after++;
        }

        return text[..begin] + text[after..];
    }

    private void WriteList(List<RegistrySnapshot> snapshots, string subKey, IReadOnlyList<string> values)
    {
        if (snapshots.All(s => !(s.Kind == "tree" && s.SubKey == subKey)))
        {
            IReadOnlyDictionary<string, string> before = registry.GetStringValues(subKey);
            snapshots.Add(new RegistrySnapshot { SubKey = subKey, Kind = "tree", Existed = before.Count > 0, TreeValues = new Dictionary<string, string>(before) });
        }

        registry.DeleteSubKeyTree(subKey);
        for (int i = 0; i < values.Count; i++)
        {
            registry.SetString(subKey, (i + 1).ToString(System.Globalization.CultureInfo.InvariantCulture), values[i]);
        }
    }

    private void WriteDword(List<RegistrySnapshot> snapshots, string subKey, string name, int value)
    {
        object? before = registry.GetValue(subKey, name);
        if (!snapshots.Any(s => s.SubKey == subKey && s.Name == name))
        {
            snapshots.Add(new RegistrySnapshot { SubKey = subKey, Name = name, Kind = "dword", Existed = before is not null, DwordValue = before is int i ? i : null, StringValue = before is string str ? str : null });
        }

        registry.SetDword(subKey, name, value);
    }

    private void WriteString(List<RegistrySnapshot> snapshots, string subKey, string name, string value)
    {
        object? before = registry.GetValue(subKey, name);
        if (!snapshots.Any(s => s.SubKey == subKey && s.Name == name))
        {
            snapshots.Add(new RegistrySnapshot { SubKey = subKey, Name = name, Kind = "string", Existed = before is not null, StringValue = before as string, DwordValue = before is int i ? i : null });
        }

        registry.SetString(subKey, name, value);
    }
}

/// <summary>
/// The kill-list. Every N seconds it closes the programs a profile forbids. Honest limits: a signed-in user who is a local administrator can rename a
/// program, stop the agent or change policy. It is a classroom deterrent; the robust controls are App Control (Lockdown) and standard-user accounts.
/// </summary>
public sealed class ProcessEnforcer(IProcessCatalog processes)
{
    /// <summary>Never closed in <c>allow</c> mode: the shell, the agent and what Windows itself needs on screen.</summary>
    private static readonly HashSet<string> AlwaysAllowed = new(StringComparer.OrdinalIgnoreCase)
    {
        "explorer", "dwm", "csrss", "winlogon", "sihost", "taskhostw", "ctfmon", "searchhost", "searchapp", "startmenuexperiencehost", "shellexperiencehost",
        "textinputhost", "applicationframehost", "lockapp", "runtimebroker", "fontdrvhost", "dms.agent.service", "dms.agent.sessionhelper", "systemsettings",
    };

    public IReadOnlyList<string> Sweep(ClassroomProfile profile)
    {
        ClassroomProfile p = ClassroomProfileApplier.Effective(profile);
        var blocked = new HashSet<string>(p.AppMode == "block" ? p.BlockedApps : [], StringComparer.OrdinalIgnoreCase);
        if (p.BlockMessaging)
        {
            blocked.UnionWith(ClassroomProfileParser.MessagingApps);
        }

        var allowed = new HashSet<string>(p.AllowedApps, StringComparer.OrdinalIgnoreCase);
        string windows = Environment.GetFolderPath(Environment.SpecialFolder.Windows);
        var killed = new List<string>();
        foreach (UserProcess proc in processes.List())
        {
            bool kill = blocked.Contains(proc.Name);
            if (!kill && p.AppMode == "allow" && proc.HasWindow && !allowed.Contains(proc.Name) && !AlwaysAllowed.Contains(proc.Name)
                && !(proc.Path is not null && !string.IsNullOrEmpty(windows) && proc.Path.StartsWith(windows, StringComparison.OrdinalIgnoreCase)))
            {
                kill = true;
            }

            if (kill && processes.Kill(proc.Pid))
            {
                killed.Add(proc.Name);
            }
        }

        return killed;
    }
}
