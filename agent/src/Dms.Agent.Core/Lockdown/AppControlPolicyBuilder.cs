using System.Text;
using System.Text.RegularExpressions;
using System.Xml.Linq;

namespace Dms.Agent.Core.Lockdown;

/// <summary>
/// Builds App Control for Business policy XML. The DMS template starts from an inbox Microsoft sample
/// (<c>%windir%\schemas\CodeIntegrity\ExamplePolicies\AllowMicrosoft.xml</c> or <c>DefaultWindows_Audit.xml</c>) so that the Windows and Microsoft
/// signers are not re-invented, then sets the identity, version and rule options and adds DMS path rules and the deny rules. The deny list is the
/// file-name list of "Applications that can bypass App Control and how to block them" (Microsoft Learn; names only, no Microsoft XML is copied).
/// Pure functions: no file system, no process, no registry.
/// </summary>
public static class AppControlPolicyBuilder
{
    public static readonly XNamespace Ns = "urn:schemas-microsoft-com:sipolicy";

    public const string OptionAuditMode = "Enabled:Audit Mode";
    public const string OptionUnsigned = "Enabled:Unsigned System Integrity Policy";
    public const string OptionUmci = "Enabled:UMCI";
    public const string OptionNoReboot = "Enabled:Update Policy No Reboot";
    public const string OptionAllowSupplemental = "Enabled:Allow Supplemental Policies";
    public const string OptionBootMenu = "Enabled:Advanced Boot Options Menu";
    public const string OptionBootAudit = "Enabled:Boot Audit On Failure";

    /// <summary>
    /// File names of Microsoft's recommended block rules for user-mode bypass tools (Microsoft Learn, "Applications that can bypass App Control",
    /// https://learn.microsoft.com/windows/security/application-security/application-control/app-control-for-business/design/applications-that-can-bypass-appcontrol ).
    /// Left out on purpose: the PowerShell hash rules and system.management.automation.dll (the DMS agent runs PowerShell), webclnt.dll/davsvc.dll
    /// (service DLL), dotnet.exe (see <see cref="OptionalDenyGroups"/>). Content of that page: names are facts; Microsoft Learn text is CC BY 4.0, code samples MIT
    /// (repository MicrosoftDocs/windows-docs-pr licences; confirm in legal review). Attribution is kept here and in docs/strategy/APP_CONTROL_LOCKDOWN.md.
    /// </summary>
    public static readonly IReadOnlyList<string> MicrosoftRecommendedDenyFileNames =
    [
        "addinprocess.exe", "addinprocess32.exe", "addinutil.exe", "aspnet_compiler.exe", "bash.exe", "bginfo.exe", "cdb.exe", "cscript.exe",
        "csi.exe", "dbghost.exe", "dbgsvc.exe", "dbgsrv.exe", "dnx.exe", "fsi.exe", "fsiAnyCpu.exe", "infdefaultinstall.exe", "kd.exe", "kill.exe",
        "lxrun.exe", "lxssmanager.dll", "Microsoft.Build.dll", "Microsoft.Workflow.Compiler.exe", "msbuild.exe", "msbuild.dll", "mshta.exe",
        "ntkd.exe", "ntsd.exe", "powershellcustomhost.exe", "rcsi.exe", "runscripthelper.exe", "texttransform.exe", "visualuiaverifynative.exe",
        "wfc.exe", "windbg.exe", "wmic.exe", "wscript.exe", "wsl.exe", "wslconfig.exe", "wslhost.exe",
    ];

    /// <summary>Opt-in deny groups. Tamper tools that the DMS agent or the protection engine run themselves can NOT be listed: App Control is device-wide.</summary>
    public static readonly IReadOnlyDictionary<string, string[]> OptionalDenyGroups = new Dictionary<string, string[]>(StringComparer.OrdinalIgnoreCase)
    {
        ["dotnet_host"] = ["dotnet.exe"],
        ["tamper_tools"] = ["regedit.exe", "taskmgr.exe", "mmc.exe", "msconfig.exe"],
    };

    /// <summary>
    /// Programs that DMS (agent, engine, scripts, installers) starts itself. A device-wide deny by name would break DMS, so the builder refuses them.
    /// This is the reason why bcdedit, diskpart, reg, cmd and PowerShell cannot be blocked by App Control for students: they are kept from them by
    /// not being administrators (see APP_CONTROL_LOCKDOWN.md, section 9).
    /// </summary>
    public static readonly IReadOnlySet<string> DmsRequiredTools = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
    {
        "powershell.exe", "pwsh.exe", "cmd.exe", "bcdedit.exe", "diskpart.exe", "mountvol.exe", "vssadmin.exe", "wbadmin.exe", "reagentc.exe", "reg.exe",
        "sc.exe", "schtasks.exe", "netsh.exe", "dism.exe", "icacls.exe", "takeown.exe", "w32tm.exe", "net.exe", "net1.exe", "shutdown.exe",
        "msiexec.exe", "wevtutil.exe", "certutil.exe", "robocopy.exe", "manage-bde.exe", "powercfg.exe", "fsutil.exe", "svchost.exe", "rundll32.exe",
        "wmiprvse.exe", "services.exe", "lsass.exe", "winlogon.exe", "csrss.exe", "smss.exe", "wininit.exe", "dmsfreeze.exe", "dms.agent.service.exe",
        "citool.exe", "wpr.exe", "tzutil.exe",
    };

    private static readonly Regex FileNamePattern = new(@"^[A-Za-z0-9_.\-]{1,64}$", RegexOptions.Compiled);

    /// <summary>The names that the generated deny rules contain for <paramref name="config"/> (sorted, distinct).</summary>
    public static IReadOnlyList<string> ResolveDenyNames(AppControlConfig config)
    {
        var names = new List<string>();
        if (config.IncludeDefaultDeny)
        {
            names.AddRange(MicrosoftRecommendedDenyFileNames);
        }

        foreach (string group in config.DenyGroups)
        {
            if (OptionalDenyGroups.TryGetValue(group, out var items))
            {
                names.AddRange(items);
            }
        }

        names.AddRange(config.DenyExtraFileNames);
        var exclude = new HashSet<string>(config.DenyExclude, StringComparer.OrdinalIgnoreCase);
        return names.Where(n => !exclude.Contains(n)).Distinct(StringComparer.OrdinalIgnoreCase).OrderBy(n => n, StringComparer.OrdinalIgnoreCase).ToList();
    }

    /// <summary>Returns a message when a rule list is not acceptable (unknown deny group, a deny of a tool DMS needs, a path that is too broad), else <c>null</c>.</summary>
    public static string? ValidateRules(AppControlConfig config)
    {
        foreach (string group in config.DenyGroups)
        {
            if (!OptionalDenyGroups.ContainsKey(group))
            {
                return $"unknown deny group '{Clip(group)}'";
            }
        }

        foreach (string name in config.DenyExtraFileNames)
        {
            if (!FileNamePattern.IsMatch(name))
            {
                return $"deny_file_names entry '{Clip(name)}' is not a plain file name";
            }

            if (DmsRequiredTools.Contains(name))
            {
                return $"deny_file_names entry '{name}' is a tool that DMS itself runs; App Control is device-wide, so it cannot be denied";
            }
        }

        foreach (string name in ResolveDenyNames(config))
        {
            if (DmsRequiredTools.Contains(name))
            {
                return $"the deny list would block '{name}', which DMS itself runs";
            }
        }

        foreach (string path in config.DmsPaths.Concat(config.AllowPaths))
        {
            string? problem = ValidatePath(path);
            if (problem is not null)
            {
                return $"path '{Clip(path)}': {problem}";
            }
        }

        return null;
    }

    /// <summary>Path rules must name a specific folder or file; a wildcard may only be the last segment, and a root, Program Files itself or user-writable places are refused.</summary>
    public static string? ValidatePath(string path)
    {
        if (path.Length > 260 || path.Contains("..", StringComparison.Ordinal) || path.IndexOfAny(['"', '<', '>', '|', '\0', '/']) >= 0)
        {
            return "contains forbidden characters or is too long";
        }

        if (!Regex.IsMatch(path, @"^([A-Za-z]:\\|%OSDRIVE%\\)"))
        {
            return "must be an absolute path (C:\\... or %OSDRIVE%\\...)";
        }

        string[] segments = path.Split('\\', StringSplitOptions.RemoveEmptyEntries).Skip(1).ToArray();
        for (int i = 0; i < segments.Length - 1; i++)
        {
            if (segments[i].Contains('*') || segments[i].Contains('?'))
            {
                return "a wildcard is only allowed in the last segment";
            }
        }

        bool hasWildcard = segments.Length > 0 && (segments[^1].Contains('*') || segments[^1].Contains('?'));
        if (hasWildcard && segments.Length < 3)
        {
            return "a wildcard path must be at least two folders deep (for example C:\\Program Files\\Vendor\\*)";
        }

        string lower = path.ToLowerInvariant();
        string[] userWritable = [@"\users\", @"\programdata\", @"\windows\temp", @"\temp\", @"\appdata\", @"\downloads\"];
        if (userWritable.Any(lower.Contains))
        {
            return "points into a user-writable location";
        }

        return null;
    }

    public static string FormatVersion(int revision, int counter) => $"10.{Math.Clamp(revision, 0, 65535)}.0.{Math.Clamp(counter, 0, 65535)}";

    /// <summary>Builds the base policy from a sample/custom XML text. Throws <see cref="InvalidOperationException"/> when the XML is not a usable base policy.</summary>
    public static string BuildBase(string baseXml, AppControlConfig config, AppControlMode effectiveMode, string versionEx, IReadOnlyList<string> dmsPaths)
    {
        XDocument doc = Parse(baseXml);
        XElement root = doc.Root!;
        if (string.Equals((string?)root.Attribute("PolicyType"), "Supplemental Policy", StringComparison.OrdinalIgnoreCase)
            || root.Element(Ns + "BasePolicyID") is { } b && !string.Equals(b.Value.Trim('{', '}'), root.Element(Ns + "PolicyID")?.Value.Trim('{', '}'), StringComparison.OrdinalIgnoreCase))
        {
            throw new InvalidOperationException("the base policy XML is a supplemental policy");
        }

        string id = Braced(config.PolicyId);
        Set(root, "VersionEx", versionEx, before: "PlatformID");
        root.Element(Ns + "PolicyTypeID")?.Remove();
        Set(root, "PolicyID", id, after: "PlatformID");
        Set(root, "BasePolicyID", id, after: "PolicyID");
        root.SetAttributeValue("PolicyType", "Base Policy");

        var options = new List<string> { OptionUnsigned, OptionUmci, OptionNoReboot, OptionAllowSupplemental };
        if (config.AdvancedBootMenu)
        {
            options.Add(OptionBootMenu);
            options.Add(OptionBootAudit);
        }

        SetOptions(root, options, effectiveMode == AppControlMode.Audit);
        SetSetting(root, "Name", config.PolicyName);
        SetSetting(root, "Id", config.Revision.ToString(System.Globalization.CultureInfo.InvariantCulture));

        if (!config.IsCustom)
        {
            var allow = new List<XElement>();
            int n = 0;
            foreach (string path in dmsPaths)
            {
                allow.Add(new XElement(Ns + "Allow", new XAttribute("ID", $"ID_ALLOW_DMS_PATH_{++n}"), new XAttribute("FriendlyName", "DMS component " + Clip(path, 80)), new XAttribute("FilePath", path)));
            }

            n = 0;
            var deny = new List<XElement>();
            foreach (string name in ResolveDenyNames(config))
            {
                deny.Add(new XElement(Ns + "Deny",
                    new XAttribute("ID", $"ID_DENY_DMS_{++n}"),
                    new XAttribute("FriendlyName", name),
                    new XAttribute("FileName", name),
                    new XAttribute("MinimumFileVersion", "0.0.0.0"),
                    new XAttribute("MaximumFileVersion", "65535.65535.65535.65535")));
            }

            AddFileRules(root, allow.Concat(deny).ToList());
        }

        return Serialize(doc);
    }

    /// <summary>Builds the DMS supplemental policy (organisation allow rules) for <paramref name="config"/>.</summary>
    public static string BuildSupplemental(AppControlConfig config, string versionEx)
    {
        var allow = new List<XElement>();
        int n = 0;
        foreach (string path in config.AllowPaths)
        {
            allow.Add(new XElement(Ns + "Allow", new XAttribute("ID", $"ID_ALLOW_ORG_PATH_{++n}"), new XAttribute("FriendlyName", "Organisation path " + Clip(path, 80)), new XAttribute("FilePath", path)));
        }

        n = 0;
        foreach (var hash in config.AllowHashes)
        {
            allow.Add(new XElement(Ns + "Allow", new XAttribute("ID", $"ID_ALLOW_ORG_HASH_{++n}"), new XAttribute("FriendlyName", Clip(hash.Name, 80) + " Hash Sha256"), new XAttribute("Hash", hash.Sha256)));
        }

        var scenario = new XElement(Ns + "SigningScenario", new XAttribute("Value", "12"), new XAttribute("ID", "ID_SIGNINGSCENARIO_WINDOWS"), new XAttribute("FriendlyName", "User Mode Signing Scenario"),
            new XElement(Ns + "ProductSigners", new XElement(Ns + "FileRulesRef", allow.Select(a => new XElement(Ns + "FileRuleRef", new XAttribute("RuleID", (string)a.Attribute("ID")!))))));

        var doc = new XDocument(new XDeclaration("1.0", "utf-8", null),
            new XElement(Ns + "SiPolicy",
                new XAttribute("PolicyType", "Supplemental Policy"),
                new XElement(Ns + "VersionEx", versionEx),
                new XElement(Ns + "PlatformID", "{2E07F7E4-194C-4D20-B7C9-6F44A6C5A234}"),
                new XElement(Ns + "PolicyID", Braced(config.SupplementalPolicyId)),
                new XElement(Ns + "BasePolicyID", Braced(config.PolicyId)),
                new XElement(Ns + "Rules", new XElement(Ns + "Rule", new XElement(Ns + "Option", OptionUnsigned))),
                new XElement(Ns + "EKUs"),
                new XElement(Ns + "FileRules", allow),
                new XElement(Ns + "Signers"),
                new XElement(Ns + "SigningScenarios", scenario),
                new XElement(Ns + "UpdatePolicySigners"),
                new XElement(Ns + "Settings",
                    SettingElement("Name", config.PolicyName + " (supplemental)"),
                    SettingElement("Id", config.Revision.ToString(System.Globalization.CultureInfo.InvariantCulture)))));
        return Serialize(doc);
    }

    /// <summary>Normalises an admin supplied supplemental XML: identity, base link and version are set by DMS.</summary>
    public static string NormalizeSupplemental(string xml, AppControlConfig config, string versionEx)
    {
        XDocument doc = Parse(xml);
        XElement root = doc.Root!;
        root.SetAttributeValue("PolicyType", "Supplemental Policy");
        Set(root, "VersionEx", versionEx, before: "PlatformID");
        root.Element(Ns + "PolicyTypeID")?.Remove();
        Set(root, "PolicyID", Braced(config.SupplementalPolicyId), after: "PlatformID");
        Set(root, "BasePolicyID", Braced(config.PolicyId), after: "PolicyID");
        SetOptions(root, [OptionUnsigned], auditMode: false);
        SetSetting(root, "Name", config.PolicyName + " (supplemental)");
        return Serialize(doc);
    }

    /// <summary>An allow-everything variant of an inbox sample (<c>AllowAll.xml</c>) with the identity of an installed policy: used to neutralise a policy without a restart before its file is deleted.</summary>
    public static string BuildAllowAll(string allowAllXml, Guid policyId, string versionEx)
    {
        XDocument doc = Parse(allowAllXml);
        XElement root = doc.Root!;
        Set(root, "VersionEx", versionEx, before: "PlatformID");
        root.Element(Ns + "PolicyTypeID")?.Remove();
        Set(root, "PolicyID", Braced(policyId), after: "PlatformID");
        Set(root, "BasePolicyID", Braced(policyId), after: "PolicyID");
        root.SetAttributeValue("PolicyType", "Base Policy");
        SetOptions(root, [OptionUnsigned, OptionUmci, OptionNoReboot], auditMode: false);
        SetSetting(root, "Name", "DMS App Control (removed)");
        return Serialize(doc);
    }

    /// <summary>Reads the <c>PolicyID</c> of a policy XML.</summary>
    public static Guid? ReadPolicyId(string xml)
    {
        try
        {
            string? text = Parse(xml).Root?.Element(Ns + "PolicyID")?.Value;
            return text is not null && Guid.TryParse(text.Trim().Trim('{', '}'), out var g) ? g : null;
        }
        catch (Exception ex) when (ex is System.Xml.XmlException or InvalidOperationException)
        {
            return null;
        }
    }

    /// <summary>The rule options that are set in a policy XML (used by tests and by the report).</summary>
    public static IReadOnlyList<string> ReadOptions(string xml)
        => Parse(xml).Root!.Element(Ns + "Rules")?.Elements(Ns + "Rule").Select(r => r.Element(Ns + "Option")?.Value ?? string.Empty).ToList() ?? [];

    private static XDocument Parse(string xml)
    {
        string text = xml.TrimStart('\uFEFF', ' ', '\r', '\n', '\t');
        XDocument doc = XDocument.Parse(text, LoadOptions.None);
        if (doc.Root is null || doc.Root.Name != Ns + "SiPolicy")
        {
            throw new InvalidOperationException("not an App Control policy (root element must be SiPolicy in urn:schemas-microsoft-com:sipolicy)");
        }

        return doc;
    }

    private static string Serialize(XDocument doc)
    {
        var sb = new StringBuilder();
        using (var writer = new Utf8StringWriter(sb))
        {
            doc.Save(writer, SaveOptions.None);
        }

        return sb.ToString();
    }

    private sealed class Utf8StringWriter(StringBuilder sb) : StringWriter(sb)
    {
        public override Encoding Encoding => new UTF8Encoding(false);
    }

    private static string Braced(Guid id) => "{" + id.ToString().ToUpperInvariant() + "}";

    private static void Set(XElement root, string name, string value, string? before = null, string? after = null)
    {
        XElement? element = root.Element(Ns + name);
        if (element is not null)
        {
            element.Value = value;
            return;
        }

        element = new XElement(Ns + name, value);
        if (after is not null && root.Element(Ns + after) is { } a)
        {
            a.AddAfterSelf(element);
        }
        else if (before is not null && root.Element(Ns + before) is { } b)
        {
            b.AddBeforeSelf(element);
        }
        else
        {
            root.AddFirst(element);
        }
    }

    private static void SetOptions(XElement root, IReadOnlyList<string> required, bool auditMode)
    {
        XElement rules = root.Element(Ns + "Rules") ?? AddRules(root);
        var present = new HashSet<string>(rules.Elements(Ns + "Rule").Select(r => r.Element(Ns + "Option")?.Value ?? string.Empty), StringComparer.Ordinal);
        foreach (string option in required.Where(o => !present.Contains(o)))
        {
            rules.Add(new XElement(Ns + "Rule", new XElement(Ns + "Option", option)));
        }

        bool wantAudit = auditMode;
        List<XElement> audits = rules.Elements(Ns + "Rule").Where(r => r.Element(Ns + "Option")?.Value == OptionAuditMode).ToList();
        if (wantAudit && audits.Count == 0)
        {
            rules.Add(new XElement(Ns + "Rule", new XElement(Ns + "Option", OptionAuditMode)));
        }
        else if (!wantAudit)
        {
            audits.ForEach(a => a.Remove());
        }
    }

    private static XElement AddRules(XElement root)
    {
        var rules = new XElement(Ns + "Rules");
        if (root.Element(Ns + "BasePolicyID") is { } b)
        {
            b.AddAfterSelf(rules);
        }
        else
        {
            root.Add(rules);
        }

        return rules;
    }

    private static XElement SettingElement(string valueName, string value)
        => new(Ns + "Setting", new XAttribute("Provider", "PolicyInfo"), new XAttribute("Key", "Information"), new XAttribute("ValueName", valueName),
            new XElement(Ns + "Value", new XElement(Ns + "String", value)));

    private static void SetSetting(XElement root, string valueName, string value)
    {
        XElement settings = root.Element(Ns + "Settings") ?? new XElement(Ns + "Settings");
        if (settings.Parent is null)
        {
            root.Add(settings);
        }

        XElement? existing = settings.Elements(Ns + "Setting").FirstOrDefault(s => (string?)s.Attribute("Provider") == "PolicyInfo" && (string?)s.Attribute("ValueName") == valueName);
        if (existing is not null)
        {
            existing.Remove();
        }

        settings.AddFirst(SettingElement(valueName, value));
    }

    private static void AddFileRules(XElement root, List<XElement> rules)
    {
        if (rules.Count == 0)
        {
            return;
        }

        XElement fileRules = root.Element(Ns + "FileRules") ?? new XElement(Ns + "FileRules");
        if (fileRules.Parent is null)
        {
            if (root.Element(Ns + "EKUs") is { } ekus)
            {
                ekus.AddAfterSelf(fileRules);
            }
            else if (root.Element(Ns + "Signers") is { } signers)
            {
                signers.AddBeforeSelf(fileRules);
            }
            else
            {
                root.Add(fileRules);
            }
        }

        fileRules.Add(rules);

        XElement scenarios = root.Element(Ns + "SigningScenarios") ?? throw new InvalidOperationException("the base policy has no SigningScenarios");
        XElement umci = scenarios.Elements(Ns + "SigningScenario").FirstOrDefault(s => (string?)s.Attribute("Value") == "12")
            ?? throw new InvalidOperationException("the base policy has no user-mode signing scenario (Value 12)");
        XElement product = umci.Element(Ns + "ProductSigners") ?? new XElement(Ns + "ProductSigners");
        if (product.Parent is null)
        {
            umci.Add(product);
        }

        XElement refs = product.Element(Ns + "FileRulesRef") ?? new XElement(Ns + "FileRulesRef");
        if (refs.Parent is null)
        {
            // Schema order inside ProductSigners: DeniedSigners, FileRulesRef, AllowedSigners.
            if (product.Element(Ns + "AllowedSigners") is { } allowed)
            {
                allowed.AddBeforeSelf(refs);
            }
            else
            {
                product.Add(refs);
            }
        }

        foreach (XElement rule in rules)
        {
            refs.Add(new XElement(Ns + "FileRuleRef", new XAttribute("RuleID", (string)rule.Attribute("ID")!)));
        }
    }

    private static string Clip(string text, int max = 60) => text.Length <= max ? text : text[..max];
}
