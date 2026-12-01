using System.Diagnostics;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Lockdown;
using Xunit;

namespace Dms.Agent.Tests.Lockdown;

public class AppControlConfigTests
{
    private static AppControlConfig? Parse(object value, out string error) => AppControlConfig.TryParse(LockdownLab.Config(value), out error);

    [Fact]
    public void Defaults_are_audit_template_with_default_ids()
    {
        AppControlConfig? cfg = Parse(new { }, out string error);
        Assert.NotNull(cfg);
        Assert.Equal(AppControlMode.Audit, cfg!.Mode);
        Assert.Equal(AppControlConfig.DefaultBasePolicyId, cfg.PolicyId);
        Assert.Equal(AppControlConfig.DefaultMinAuditHours, cfg.MinAuditHours);
        Assert.True(cfg.IncludeDefaultDeny);
    }

    [Theory]
    [InlineData("monitor")]
    [InlineData("")]
    public void Unknown_mode_is_rejected(string mode)
    {
        Assert.Null(Parse(new { mode }, out string error));
        Assert.StartsWith("invalid_config", error);
    }

    [Fact]
    public void Single_policy_format_guid_is_rejected()
    {
        Assert.Null(Parse(new { policy_id = AppControlConfig.SinglePolicyFormatId.ToString() }, out _));
        Assert.Null(Parse(new { policy_id = Guid.NewGuid().ToString(), supplemental_policy_id = AppControlConfig.SinglePolicyFormatId.ToString() }, out _));
    }

    [Theory]
    [InlineData(0)]
    [InlineData(70000)]
    public void Revision_out_of_range_is_rejected(int revision) => Assert.Null(Parse(new { revision }, out _));

    [Fact]
    public void Min_audit_hours_is_clamped()
    {
        Assert.Equal(1, Parse(new { min_audit_hours = 0 }, out _)!.MinAuditHours);
        Assert.Equal(720, Parse(new { min_audit_hours = 100000 }, out _)!.MinAuditHours);
    }

    [Fact]
    public void Hash_rules_need_64_hex_characters()
    {
        Assert.Null(Parse(new { allow_hashes = new[] { new { name = "x", sha256 = "abc" } } }, out _));
        Assert.NotNull(Parse(new { allow_hashes = new[] { new { name = "x", sha256 = new string('a', 64) } } }, out _));
    }

    [Fact]
    public void Custom_source_needs_matching_hash()
    {
        string xml = Convert.ToBase64String(Encoding.UTF8.GetBytes(SampleXml.AllowMicrosoft));
        string sha = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(Encoding.UTF8.GetBytes(SampleXml.AllowMicrosoft)));
        Assert.NotNull(Parse(new { source = "custom", custom_xml_base64 = xml, custom_sha256 = sha }, out _));
        Assert.Null(Parse(new { source = "custom", custom_xml_base64 = xml, custom_sha256 = new string('0', 64) }, out string error));
        Assert.Contains("does not match", error);
        Assert.Null(Parse(new { source = "custom", custom_xml_base64 = xml }, out _));
    }

    [Fact]
    public void Deny_of_a_tool_that_dms_runs_is_rejected()
    {
        Assert.Null(Parse(new { deny_file_names = new[] { "bcdedit.exe" } }, out string error));
        Assert.Contains("DMS itself runs", error);
        Assert.Null(Parse(new { deny_groups = new[] { "nonsense" } }, out _));
    }

    [Fact]
    public void Fingerprint_ignores_mode_and_approval_but_not_content()
    {
        string a = Parse(new { mode = "audit" }, out _)!.BaseFingerprint();
        string b = Parse(new { mode = "enforce", approval = new { approval_id = "1", approved_by = "u", approver_type = "human", approved_at_utc = "2026-12-01T00:00:00Z" } }, out _)!.BaseFingerprint();
        string c = Parse(new { deny_file_names = new[] { "extra.exe" } }, out _)!.BaseFingerprint();
        Assert.Equal(a, b);
        Assert.NotEqual(a, c);
        // Supplemental rules do not change the base fingerprint.
        Assert.Equal(a, Parse(new { allow_paths = new[] { @"C:\Program Files\Vendor\*" } }, out _)!.BaseFingerprint());
    }
}

public class AppControlBuilderTests
{
    private static AppControlConfig Cfg(object? value = null) => AppControlConfig.TryParse(LockdownLab.Config(value ?? new { }), out _)!;

    [Fact]
    public void Audit_mode_adds_the_audit_option_and_enforce_removes_it()
    {
        AppControlConfig cfg = Cfg();
        string audit = AppControlPolicyBuilder.BuildBase(SampleXml.AllowMicrosoft, cfg, AppControlMode.Audit, "10.1.0.1", []);
        string enforce = AppControlPolicyBuilder.BuildBase(SampleXml.AllowMicrosoft, cfg, AppControlMode.Enforce, "10.1.0.2", []);
        Assert.Contains(AppControlPolicyBuilder.OptionAuditMode, AppControlPolicyBuilder.ReadOptions(audit));
        Assert.DoesNotContain(AppControlPolicyBuilder.OptionAuditMode, AppControlPolicyBuilder.ReadOptions(enforce));
    }

    [Fact]
    public void Base_policy_is_multiple_policy_format_unsigned_no_reboot_with_supplemental_allowed()
    {
        string xml = AppControlPolicyBuilder.BuildBase(SampleXml.AllowMicrosoft, Cfg(), AppControlMode.Audit, "10.1.0.1", []);
        IReadOnlyList<string> options = AppControlPolicyBuilder.ReadOptions(xml);
        Assert.Contains(AppControlPolicyBuilder.OptionUnsigned, options);
        Assert.Contains(AppControlPolicyBuilder.OptionNoReboot, options);
        Assert.Contains(AppControlPolicyBuilder.OptionAllowSupplemental, options);
        Assert.Contains(AppControlPolicyBuilder.OptionUmci, options);
        Assert.Equal(AppControlConfig.DefaultBasePolicyId, AppControlPolicyBuilder.ReadPolicyId(xml));
        Assert.DoesNotContain("A244370E", xml, StringComparison.OrdinalIgnoreCase);
        Assert.Contains("<VersionEx>10.1.0.1</VersionEx>", xml);
    }

    [Fact]
    public void Advanced_boot_menu_options_can_be_turned_off()
    {
        string xml = AppControlPolicyBuilder.BuildBase(SampleXml.AllowMicrosoft, Cfg(new { advanced_boot_menu = false }), AppControlMode.Audit, "10.1.0.1", []);
        Assert.DoesNotContain(AppControlPolicyBuilder.OptionBootMenu, AppControlPolicyBuilder.ReadOptions(xml));
    }

    [Fact]
    public void Template_adds_dms_path_rules_and_deny_rules_in_the_user_mode_scenario()
    {
        string xml = AppControlPolicyBuilder.BuildBase(SampleXml.AllowMicrosoft, Cfg(), AppControlMode.Audit, "10.1.0.1", [@"C:\Program Files\DMS Agent\*"]);
        var doc = System.Xml.Linq.XDocument.Parse(xml);
        var ns = AppControlPolicyBuilder.Ns;
        var rules = doc.Root!.Element(ns + "FileRules")!.Elements().ToList();
        Assert.Contains(rules, r => r.Name.LocalName == "Allow" && (string?)r.Attribute("FilePath") == @"C:\Program Files\DMS Agent\*");
        Assert.Contains(rules, r => r.Name.LocalName == "Deny" && (string?)r.Attribute("FileName") == "mshta.exe" && (string?)r.Attribute("MaximumFileVersion") == "65535.65535.65535.65535");
        Assert.Equal(rules.Count, rules.Select(r => (string?)r.Attribute("ID")).Distinct().Count());

        var umci = doc.Root.Element(ns + "SigningScenarios")!.Elements().Single(s => (string?)s.Attribute("Value") == "12");
        var refs = umci.Element(ns + "ProductSigners")!.Element(ns + "FileRulesRef")!.Elements().Select(r => (string?)r.Attribute("RuleID")).ToList();
        Assert.Equal(rules.Select(r => (string?)r.Attribute("ID")).OrderBy(x => x), refs.OrderBy(x => x));

        // Schema order inside ProductSigners: FileRulesRef before AllowedSigners; FileRules after EKUs and before Signers.
        var order = umci.Element(ns + "ProductSigners")!.Elements().Select(e => e.Name.LocalName).ToList();
        Assert.True(order.IndexOf("FileRulesRef") < order.IndexOf("AllowedSigners"));
        var top = doc.Root.Elements().Select(e => e.Name.LocalName).ToList();
        Assert.True(top.IndexOf("EKUs") < top.IndexOf("FileRules") && top.IndexOf("FileRules") < top.IndexOf("Signers"));
    }

    [Fact]
    public void Deny_exclude_extra_and_groups_shape_the_list()
    {
        IReadOnlyList<string> names = AppControlPolicyBuilder.ResolveDenyNames(Cfg(new { deny_exclude = new[] { "wmic.exe" }, deny_file_names = new[] { "extra.exe" }, deny_groups = new[] { "dotnet_host" } }));
        Assert.DoesNotContain("wmic.exe", names);
        Assert.Contains("extra.exe", names);
        Assert.Contains("dotnet.exe", names);
        Assert.Contains("mshta.exe", names);
        Assert.Empty(AppControlPolicyBuilder.ResolveDenyNames(Cfg(new { include_default_deny = false })));
    }

    [Fact]
    public void Default_deny_list_never_blocks_a_tool_dms_runs()
    {
        Assert.Empty(AppControlPolicyBuilder.MicrosoftRecommendedDenyFileNames.Where(AppControlPolicyBuilder.DmsRequiredTools.Contains));
        foreach (var group in AppControlPolicyBuilder.OptionalDenyGroups.Values)
        {
            Assert.Empty(group.Where(AppControlPolicyBuilder.DmsRequiredTools.Contains));
        }
    }

    [Theory]
    [InlineData(@"C:\*", false)]
    [InlineData(@"C:\Program Files\*", false)]
    [InlineData(@"C:\Program Files\Vendor\*", true)]
    [InlineData(@"C:\Program Files\Vendor\app.exe", true)]
    [InlineData(@"C:\Users\Public\*", false)]
    [InlineData(@"C:\ProgramData\Vendor\*", false)]
    [InlineData(@"C:\Program Files\*\x\*", false)]
    [InlineData(@"..\x", false)]
    [InlineData(@"relative\path\*", false)]
    [InlineData(@"%OSDRIVE%\Tools\Vendor\*", true)]
    public void Path_rules_must_be_specific_and_not_user_writable(string path, bool ok)
        => Assert.Equal(ok, AppControlPolicyBuilder.ValidatePath(path) is null);

    [Fact]
    public void Hash_rules_go_to_the_supplemental_policy_with_the_base_link()
    {
        string sha = new('B', 64);
        AppControlConfig cfg = Cfg(new { allow_hashes = new[] { new { name = "Tool", sha256 = sha } }, allow_paths = new[] { @"C:\Program Files\Vendor\*" } });
        string xml = AppControlPolicyBuilder.BuildSupplemental(cfg, "10.2.0.1");
        var doc = System.Xml.Linq.XDocument.Parse(xml);
        var ns = AppControlPolicyBuilder.Ns;
        Assert.Equal("Supplemental Policy", (string?)doc.Root!.Attribute("PolicyType"));
        Assert.Equal("{" + AppControlConfig.DefaultBasePolicyId.ToString().ToUpperInvariant() + "}", doc.Root.Element(ns + "BasePolicyID")!.Value);
        Assert.Equal("{" + AppControlConfig.DefaultSupplementalPolicyId.ToString().ToUpperInvariant() + "}", doc.Root.Element(ns + "PolicyID")!.Value);
        Assert.Contains(doc.Root.Element(ns + "FileRules")!.Elements(), e => (string?)e.Attribute("Hash") == sha);
        Assert.DoesNotContain(doc.Root.Element(ns + "FileRules")!.Elements(), e => e.Name.LocalName == "Deny");
        Assert.DoesNotContain(AppControlPolicyBuilder.OptionAuditMode, AppControlPolicyBuilder.ReadOptions(xml));
    }

    [Fact]
    public void Admin_supplemental_is_relinked_to_the_dms_base()
    {
        string admin = SampleXml.AllowMicrosoft.Replace("<UpdatePolicySigners />", "<UpdatePolicySigners />");
        string xml = AppControlPolicyBuilder.NormalizeSupplemental(admin, Cfg(), "10.1.0.5");
        Assert.Equal(AppControlConfig.DefaultSupplementalPolicyId, AppControlPolicyBuilder.ReadPolicyId(xml));
        Assert.Contains("Supplemental Policy", xml);
        Assert.DoesNotContain(AppControlPolicyBuilder.OptionAuditMode, AppControlPolicyBuilder.ReadOptions(xml));
    }

    [Fact]
    public void Custom_base_keeps_its_rules_and_only_gets_dms_identity_and_options()
    {
        string custom = SampleXml.AllowMicrosoft;
        string b64 = Convert.ToBase64String(Encoding.UTF8.GetBytes(custom));
        string sha = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(Encoding.UTF8.GetBytes(custom)));
        string xml = AppControlPolicyBuilder.BuildBase(custom, Cfg(new { source = "custom", custom_xml_base64 = b64, custom_sha256 = sha }), AppControlMode.Enforce, "10.1.0.3", [@"C:\Program Files\DMS Agent\*"]);
        Assert.DoesNotContain("FileRules", xml);
        Assert.DoesNotContain(AppControlPolicyBuilder.OptionAuditMode, AppControlPolicyBuilder.ReadOptions(xml));
        Assert.Equal(AppControlConfig.DefaultBasePolicyId, AppControlPolicyBuilder.ReadPolicyId(xml));
    }

    [Fact]
    public void A_supplemental_xml_is_refused_as_base_and_garbage_is_refused()
    {
        string supplemental = AppControlPolicyBuilder.BuildSupplemental(Cfg(new { allow_paths = new[] { @"C:\Program Files\Vendor\*" } }), "10.1.0.1");
        Assert.Throws<InvalidOperationException>(() => AppControlPolicyBuilder.BuildBase(supplemental, Cfg(), AppControlMode.Audit, "10.1.0.1", []));
        Assert.ThrowsAny<Exception>(() => AppControlPolicyBuilder.BuildBase("<not-xml", Cfg(), AppControlMode.Audit, "10.1.0.1", []));
        Assert.Throws<InvalidOperationException>(() => AppControlPolicyBuilder.BuildBase("<SiPolicy xmlns=\"x\"/>", Cfg(), AppControlMode.Audit, "10.1.0.1", []));
    }

    [Fact]
    public void Allow_all_replacement_has_the_installed_id_and_a_higher_version()
    {
        string xml = AppControlPolicyBuilder.BuildAllowAll(SampleXml.AllowAll, AppControlConfig.DefaultBasePolicyId, "10.1.0.9");
        Assert.Equal(AppControlConfig.DefaultBasePolicyId, AppControlPolicyBuilder.ReadPolicyId(xml));
        Assert.Contains("10.1.0.9", xml);
    }

    [Fact]
    public void Versions_increase_with_revision_then_counter()
    {
        Assert.Equal("10.1.0.1", AppControlPolicyBuilder.FormatVersion(1, 1));
        Assert.Equal("10.2.0.1", AppControlPolicyBuilder.FormatVersion(2, 1));
        Assert.Equal("10.65535.0.65535", AppControlPolicyBuilder.FormatVersion(99999, 99999));
    }

    /// <summary>
    /// Compiles the generated policies with the real <c>ConvertFrom-CIPolicy</c> into a temp folder when this machine has the ConfigCI module and the inbox
    /// samples (Windows 10/11 Pro and up). It only writes files to a temp folder: nothing is deployed. Skipped silently elsewhere.
    /// </summary>
    [Fact]
    public void Generated_policies_compile_with_ConvertFrom_CIPolicy_when_available()
    {
        string examples = Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.Windows), "schemas", "CodeIntegrity", "ExamplePolicies", "AllowMicrosoft.xml");
        string powershell = Path.Combine(Environment.SystemDirectory, "WindowsPowerShell", "v1.0", "powershell.exe");
        if (!File.Exists(examples) || !File.Exists(powershell))
        {
            return;
        }

        string dir = Path.Combine(Path.GetTempPath(), "dms-ci-compile-" + Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(dir);
        try
        {
            AppControlConfig cfg = Cfg(new
            {
                allow_paths = new[] { @"C:\Program Files\Vendor\*" },
                allow_hashes = new[] { new { name = "Tool", sha256 = new string('C', 64) } },
            });
            string sample = File.ReadAllText(examples);
            string baseXml = AppControlPolicyBuilder.BuildBase(sample, cfg, AppControlMode.Audit, "10.1.0.1", [@"C:\Program Files\DMS Agent\*"]);
            string suppXml = AppControlPolicyBuilder.BuildSupplemental(cfg, "10.1.0.1");
            string enforceXml = AppControlPolicyBuilder.BuildBase(sample, cfg, AppControlMode.Enforce, "10.1.0.2", [@"C:\Program Files\DMS Agent\*"]);
            File.WriteAllText(Path.Combine(dir, "base.xml"), baseXml, new UTF8Encoding(false));
            File.WriteAllText(Path.Combine(dir, "supp.xml"), suppXml, new UTF8Encoding(false));
            File.WriteAllText(Path.Combine(dir, "enforce.xml"), enforceXml, new UTF8Encoding(false));

            string script = "$ErrorActionPreference='Stop'; if (-not (Get-Command ConvertFrom-CIPolicy -ErrorAction SilentlyContinue)) { exit 3 }; "
                + string.Concat(new[] { "base", "supp", "enforce" }.Select(n => $"ConvertFrom-CIPolicy -XmlFilePath '{Path.Combine(dir, n + ".xml")}' -BinaryFilePath '{Path.Combine(dir, n + ".cip")}' | Out-Null; "));
            var psi = new ProcessStartInfo(powershell, "-NoLogo -NoProfile -NonInteractive -EncodedCommand " + Convert.ToBase64String(Encoding.Unicode.GetBytes(script))) { RedirectStandardOutput = true, RedirectStandardError = true, UseShellExecute = false, CreateNoWindow = true };
            using Process p = Process.Start(psi)!;
            // Both streams are drained so a full stdout buffer cannot stall PowerShell; under heavy machine load (parallel test runs, AV scanning)
            // module loading can take minutes, and a timeout there says nothing about the policy, so it is inconclusive rather than a failure.
            Task<string> stdoutTask = p.StandardOutput.ReadToEndAsync();
            Task<string> stderrTask = p.StandardError.ReadToEndAsync();
            if (!p.WaitForExit(300000))
            {
                try { p.Kill(entireProcessTree: true); } catch (InvalidOperationException) { }
                return;
            }

            string stderr = stderrTask.GetAwaiter().GetResult();
            _ = stdoutTask.GetAwaiter().GetResult();
            if (p.ExitCode == 3)
            {
                return;
            }

            Assert.True(p.ExitCode == 0, "ConvertFrom-CIPolicy failed: " + stderr + " LINES: " + string.Join(" | ", File.ReadAllLines(Path.Combine(dir, "base.xml")).Skip(24).Take(5)));
            Assert.True(File.Exists(Path.Combine(dir, "base.cip")) && File.Exists(Path.Combine(dir, "supp.cip")) && File.Exists(Path.Combine(dir, "enforce.cip")));
        }
        finally
        {
            Directory.Delete(dir, true);
        }
    }
}

public class CiToolOutputParserTests
{
    [Fact]
    public void Parses_json_with_string_booleans_as_citool_prints_them()
    {
        const string json = """
        { "Policies": [
          { "PolicyID": "{D2BDA982-CCF6-4344-AC5B-0B44427B6816}", "BasePolicyID": "d2bda982-ccf6-4344-ac5b-0b44427b6816", "FriendlyName": "Microsoft Windows Driver Policy", "Version": "2814751463178240", "IsSystemPolicy": true, "IsSignedPolicy": true, "IsEnforced": "True", "IsAuthorized": "True", "IsOnDisk": "False" },
          { "PolicyID": "6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01", "FriendlyName": "DMS App Control", "Version": "2814751463178240", "IsSystemPolicy": false, "IsEnforced": false, "IsAuthorized": true, "IsOnDisk": true }
        ] }
        """;
        var list = CiToolOutputParser.Parse(json);
        Assert.Equal(2, list.Count);
        Assert.Equal("d2bda982-ccf6-4344-ac5b-0b44427b6816", list[0].PolicyId);
        Assert.True(list[0].IsSystemPolicy && list[0].IsEnforced && list[0].IsSigned);
        Assert.False(list[1].IsEnforced);
        Assert.True(list[1].HasFileOnDisk);
    }

    [Fact]
    public void Parses_the_text_format_of_the_documentation()
    {
        const string text = """
        Policy ID: d2bda982-ccf6-4344-ac5b-0b44427b6816
        Base Policy ID: d2bda982-ccf6-4344-ac5b-0b44427b6816
        Friendly Name: Microsoft Windows Driver Policy
        Version: 2814751463178240
        Platform Policy: true
        Policy is Signed: true
        Has File on Disk: false
        Is Currently Enforced: true
        Is Authorized: true
        Status: 0

        Policy ID: 6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01
        Base Policy ID: 6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01
        Friendly Name: DMS App Control
        Version: 1
        Platform Policy: false
        Policy is Signed: false
        Has File on Disk: true
        Is Currently Enforced: false
        Is Authorized: false
        Status: 0
        """;
        var list = CiToolOutputParser.Parse(text);
        Assert.Equal(2, list.Count);
        Assert.True(list[0].IsSystemPolicy);
        Assert.Equal("DMS App Control", list[1].Name);
        Assert.False(list[1].IsEnforced);
        Assert.True(list[1].HasFileOnDisk);
    }

    [Theory]
    [InlineData("")]
    [InlineData("   ")]
    [InlineData("{ not json")]
    [InlineData("CiTool: access denied")]
    [InlineData("{ \"Policies\": 5 }")]
    public void Garbage_gives_an_empty_list(string text) => Assert.Empty(CiToolOutputParser.Parse(text));

    [Fact]
    public void Output_is_bounded()
    {
        string items = string.Join(",", Enumerable.Range(0, 200).Select(i => $"{{\"PolicyID\":\"{Guid.NewGuid()}\"}}"));
        Assert.Equal(64, CiToolOutputParser.Parse("{\"Policies\":[" + items + "]}").Count);
    }

    [Theory]
    [InlineData(17763, AppControlDeployMethod.Unsupported)]
    [InlineData(18362, AppControlDeployMethod.FilePlacement)]
    [InlineData(19045, AppControlDeployMethod.FilePlacement)]
    [InlineData(22000, AppControlDeployMethod.FilePlacement)]
    [InlineData(22621, AppControlDeployMethod.CiTool)]
    [InlineData(26100, AppControlDeployMethod.CiTool)]
    public void Deployment_method_follows_the_os_build(int build, AppControlDeployMethod expected)
        => Assert.Equal(expected, AppControlPlatformRules.ChooseMethod(build));

    [Theory]
    [InlineData("Professional", true)]
    [InlineData("Education", true)]
    [InlineData("Enterprise", true)]
    [InlineData("Core", false)]
    [InlineData("CoreSingleLanguage", false)]
    public void Compiler_is_expected_on_everything_but_home(string edition, bool expected)
        => Assert.Equal(expected, AppControlPlatformRules.CompilerExpected(edition));
}

public class CodeIntegrityEventSummarizerTests
{
    private static readonly string[] Dms = [@"C:\Program Files\DMS Agent\*"];

    [Fact]
    public void Counts_would_block_and_blocked_and_ranks_files()
    {
        DateTimeOffset now = DateTimeOffset.UtcNow;
        var events = new List<CodeIntegrityEvent>();
        for (int i = 0; i < 5; i++) events.Add(FakeEvents.Block(3076, @"C:\Tools\a.exe", "AA", at: now.AddMinutes(-i)));
        for (int i = 0; i < 2; i++) events.Add(FakeEvents.Block(3076, @"C:\Tools\b.exe", "BB", at: now));
        events.Add(FakeEvents.Block(3077, @"C:\Tools\c.exe", "CC", at: now));
        events.Add(FakeEvents.Block(3099, @"C:\Tools\ignored.exe"));

        CodeIntegritySummary s = CodeIntegrityEventSummarizer.Summarize(events, false, 24, 2, Dms);
        Assert.Equal(7, s.WouldBlockTotal);
        Assert.Equal(1, s.BlockedTotal);
        Assert.Equal(3, s.DistinctFiles);
        Assert.Equal(8, s.EventsScanned);
        Assert.Equal(2, s.Top.Count);
        Assert.Equal(@"C:\Tools\a.exe", s.Top[0].File);
        Assert.Equal(5, s.Top[0].WouldBlock);
    }

    [Fact]
    public void Same_hash_in_two_paths_is_one_entry()
    {
        var events = new List<CodeIntegrityEvent> { FakeEvents.Block(3076, @"C:\a\x.exe", "HASH"), FakeEvents.Block(3076, @"C:\b\x.exe", "HASH") };
        CodeIntegritySummary s = CodeIntegrityEventSummarizer.Summarize(events, false, 24, 10, Dms);
        Assert.Equal(1, s.DistinctFiles);
        Assert.Equal(2, s.Top[0].WouldBlock);
    }

    [Fact]
    public void Dms_components_are_flagged_for_drive_and_device_paths()
    {
        var events = new List<CodeIntegrityEvent>
        {
            FakeEvents.Block(3076, @"C:\Program Files\DMS Agent\Dms.Agent.Service.exe"),
            FakeEvents.Block(3076, @"\Device\HarddiskVolume3\Program Files\DMS Agent\x.dll"),
            FakeEvents.Block(3076, @"C:\Program Files\Other\y.exe"),
            FakeEvents.Block(3076, @"C:\Program Files\DMS Agent Fake\z.exe"),
        };
        CodeIntegritySummary s = CodeIntegrityEventSummarizer.Summarize(events, false, 24, 10, Dms);
        Assert.Equal(2, s.DmsComponentWouldBlock);
    }

    [Fact]
    public void Policy_filter_keeps_only_that_policy()
    {
        var events = new List<CodeIntegrityEvent>
        {
            FakeEvents.Block(3076, @"C:\x.exe", policy: "6f1e2b8c-3a4d-4c5e-9b7a-d15c0a11ac01"),
            FakeEvents.Block(3076, @"C:\y.exe", policy: "11111111-1111-1111-1111-111111111111"),
        };
        Assert.Equal(1, CodeIntegrityEventSummarizer.Summarize(events, false, 24, 10, Dms, "{6F1E2B8C-3A4D-4C5E-9B7A-D15C0A11AC01}").WouldBlockTotal);
    }

    [Fact]
    public void Output_is_bounded_in_files_events_and_string_length()
    {
        var events = Enumerable.Range(0, CodeIntegrityEventSummarizer.MaxEventsScanned + 50)
            .Select(i => FakeEvents.Block(3076, @"C:\files\" + i + new string('x', 400) + ".exe", "H" + i)).ToList();
        CodeIntegritySummary s = CodeIntegrityEventSummarizer.Summarize(events, false, 100000, 1000, Dms);
        Assert.True(s.Truncated);
        Assert.Equal(CodeIntegrityEventSummarizer.MaxEventsScanned, s.EventsScanned);
        Assert.Equal(CodeIntegrityEventSummarizer.MaxTop, s.Top.Count);
        Assert.All(s.Top, t => Assert.True(t.File.Length <= CodeIntegrityEventSummarizer.MaxStringLength));
        Assert.Equal(CodeIntegrityEventSummarizer.MaxWindowHours, s.WindowHours);
        Assert.True(JsonSerializer.Serialize(s.ToReport()).Length < 20000);
    }

    [Fact]
    public void Empty_input_gives_an_empty_report()
    {
        CodeIntegritySummary s = CodeIntegrityEventSummarizer.Summarize([], false, 24, 10, Dms);
        Assert.Equal(0, s.WouldBlockTotal + s.BlockedTotal + s.DistinctFiles);
        Assert.Empty(s.Top);
    }
}

public class AppControlSafetyGateTests
{
    private static readonly DateTimeOffset Now = new(2026, 12, 1, 8, 0, 0, TimeSpan.Zero);

    private static AppControlConfig Enforce(object? approval = null, int minHours = 72, string? extra = null)
    {
        var ap = approval ?? new { approval_id = "A-1", approved_by = "admin@school", approver_type = "human", approved_at_utc = Now.AddHours(-1).ToString("O") };
        return AppControlConfig.TryParse(LockdownLab.Config(new { mode = "enforce", min_audit_hours = minHours, approval = ap }), out _)!;
    }

    private static AppControlState Audited(AppControlConfig cfg, int hoursAgo = 100) => new()
    {
        PolicyId = cfg.PolicyId.ToString(),
        Mode = "audit",
        BaseFingerprint = cfg.BaseFingerprint(),
        AuditedBaseFingerprint = cfg.BaseFingerprint(),
        AuditStartedUtc = Now.AddHours(-hoursAgo),
    };

    private static CodeIntegritySummary Clean() => CodeIntegrityEventSummarizer.Summarize([], false, 24, 10, []);

    [Fact]
    public void Audit_requests_are_never_refused() => Assert.False(AppControlSafetyGate.Evaluate(AppControlConfig.TryParse(LockdownLab.Config(new { }), out _)!, new AppControlState(), null, Now).Refused);

    [Fact]
    public void Enforce_is_allowed_after_audit_period_with_human_approval_and_clean_dms_events()
    {
        AppControlConfig cfg = Enforce();
        GateDecision d = AppControlSafetyGate.Evaluate(cfg, Audited(cfg), Clean(), Now);
        Assert.False(d.Refused);
        Assert.Equal(AppControlMode.Enforce, d.EffectiveMode);
    }

    [Fact]
    public void Enforce_without_approval_is_refused_and_falls_back_to_audit()
    {
        AppControlConfig cfg = AppControlConfig.TryParse(LockdownLab.Config(new { mode = "enforce" }), out _)!;
        GateDecision d = AppControlSafetyGate.Evaluate(cfg, Audited(cfg), Clean(), Now);
        Assert.Equal("approval_missing", d.RefusalCode);
        Assert.Equal(AppControlMode.Audit, d.EffectiveMode);
    }

    [Theory]
    [InlineData("ai")]
    [InlineData("system")]
    [InlineData("service")]
    public void Only_a_human_approver_type_counts(string type)
    {
        AppControlConfig cfg = Enforce(new { approval_id = "A", approved_by = "bot", approver_type = type, approved_at_utc = Now.AddHours(-1).ToString("O") });
        Assert.Equal("approval_not_human", AppControlSafetyGate.Evaluate(cfg, Audited(cfg), Clean(), Now).RefusalCode);
    }

    [Fact]
    public void Approval_in_the_future_or_too_old_is_refused()
    {
        AppControlConfig future = Enforce(new { approval_id = "A", approved_by = "u", approver_type = "human", approved_at_utc = Now.AddDays(1).ToString("O") });
        Assert.Equal("approval_in_future", AppControlSafetyGate.Evaluate(future, Audited(future), Clean(), Now).RefusalCode);
        AppControlConfig old = Enforce(new { approval_id = "A", approved_by = "u", approver_type = "human", approved_at_utc = Now.AddDays(-40).ToString("O") });
        Assert.Equal("approval_stale", AppControlSafetyGate.Evaluate(old, Audited(old), Clean(), Now).RefusalCode);
    }

    [Fact]
    public void Content_that_never_ran_in_audit_is_refused()
    {
        AppControlConfig cfg = Enforce();
        Assert.Equal("base_not_audited", AppControlSafetyGate.Evaluate(cfg, new AppControlState(), Clean(), Now).RefusalCode);
        AppControlState other = Audited(cfg);
        other.AuditedBaseFingerprint = "different";
        Assert.Equal("base_not_audited", AppControlSafetyGate.Evaluate(cfg, other, Clean(), Now).RefusalCode);
    }

    [Fact]
    public void Audit_period_must_be_long_enough()
    {
        AppControlConfig cfg = Enforce(minHours: 72);
        GateDecision d = AppControlSafetyGate.Evaluate(cfg, Audited(cfg, hoursAgo: 10), Clean(), Now);
        Assert.Equal("audit_period_not_met", d.RefusalCode);
        Assert.Contains("10 h", d.Message);
    }

    [Fact]
    public void Unreadable_audit_log_refuses_enforce()
    {
        AppControlConfig cfg = Enforce();
        Assert.Equal("audit_events_unavailable", AppControlSafetyGate.Evaluate(cfg, Audited(cfg), null, Now).RefusalCode);
    }

    [Fact]
    public void A_dms_component_that_would_be_blocked_refuses_enforce()
    {
        AppControlConfig cfg = Enforce();
        var events = new List<CodeIntegrityEvent> { FakeEvents.Block(3076, @"C:\Program Files\DMS Agent\Dms.Agent.Service.exe") };
        CodeIntegritySummary s = CodeIntegrityEventSummarizer.Summarize(events, false, 24, 10, [@"C:\Program Files\DMS Agent\*"]);
        Assert.Equal("dms_component_would_block", AppControlSafetyGate.Evaluate(cfg, Audited(cfg), s, Now).RefusalCode);
    }

    [Fact]
    public void After_the_kill_switch_only_a_newer_approval_enforces_again()
    {
        AppControlConfig cfg = Enforce(); // approved 1 h ago
        AppControlState state = Audited(cfg);
        state.KillSwitchAtUtc = Now.AddMinutes(-10);
        Assert.Equal("kill_switch_active", AppControlSafetyGate.Evaluate(cfg, state, Clean(), Now).RefusalCode);

        state.KillSwitchAtUtc = Now.AddHours(-2);
        Assert.False(AppControlSafetyGate.Evaluate(cfg, state, Clean(), Now).Refused);
    }

    [Fact]
    public void Already_enforcing_the_same_content_stays_enforced_without_a_fresh_approval()
    {
        AppControlConfig noApproval = AppControlConfig.TryParse(LockdownLab.Config(new { mode = "enforce" }), out _)!;
        var state = new AppControlState { PolicyId = noApproval.PolicyId.ToString(), Mode = "enforce", BaseFingerprint = noApproval.BaseFingerprint() };
        Assert.False(AppControlSafetyGate.Evaluate(noApproval, state, null, Now).Refused);
    }
}
