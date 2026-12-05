using System.Text;
using System.Xml;
using Dms.Agent.Core.GroupPolicy;
using Xunit;

namespace Dms.Agent.Tests.GroupPolicy;

public sealed class GpResultParserTests
{
    internal static string Fixture(string name) => Path.Combine(AppContext.BaseDirectory, "GroupPolicy", "Fixtures", name);

    private static GpoScopeReport ParseText(string xml) => GpResultParser.Parse(new MemoryStream(Encoding.UTF8.GetBytes(xml)));

    [Fact]
    public void Computer_only_report_is_parsed()
    {
        GpoScopeReport r = GpResultParser.ParseFile(Fixture("computer.xml"));

        Assert.True(r.Found);
        Assert.Equal("computer", r.Scope);
        Assert.Equal(@"CORP\PC-LAB-01$", r.Account);
        Assert.Equal("OU=Lab,DC=corp,DC=example,DC=lan", r.Som);
        Assert.Equal("Default-First-Site-Name", r.Site);
        Assert.Equal("2026-12-03T09:15:42.123", r.ReadTime);
        Assert.False(r.SlowLink);

        Assert.Equal(3, r.Applied.Count);
        GpoApplied local = r.Applied[0];
        Assert.Equal("Local Group Policy", local.Name);
        Assert.Null(local.Guid);
        GpoApplied ddp = r.Applied[1];
        Assert.Equal("{31B2F340-016D-11D2-945F-00C04FB984F9}", ddp.Guid);
        Assert.Equal("corp.example.lan", ddp.LinkSom);
        Assert.Equal(2, ddp.LinkOrder);
        Assert.True(ddp.Enforced);
        Assert.Equal(7, ddp.VersionAd);
        Assert.Equal(7, ddp.VersionSysvol);
        GpoApplied lab = r.Applied[2];
        Assert.Equal("{AAAAAAAA-1111-2222-3333-444444444444}", lab.Guid);
        Assert.False(lab.Enforced);
        Assert.Equal(131074, lab.VersionAd);
        Assert.Equal(131073, lab.VersionSysvol);
    }

    [Fact]
    public void Each_denial_reason_is_reported()
    {
        GpoScopeReport r = GpResultParser.ParseFile(Fixture("computer.xml"));

        Assert.Equal(
            new[] {"security", "wmi_filter", "disabled_gpo", "disabled_link", "inaccessible", "empty"},
            r.Denied.Select(d => d.Reason).ToArray());
        Assert.Equal("{BBBBBBBB-0000-0000-0000-000000000001}", r.Denied[0].Guid);
        Assert.Equal("corp.example.lan/Lab", r.Denied[0].LinkSom);
        Assert.DoesNotContain(r.Applied, a => a.Name == "Security Filtered");
    }

    [Fact]
    public void Extension_errors_and_last_refresh_are_reported()
    {
        GpoScopeReport r = GpResultParser.ParseFile(Fixture("computer.xml"));

        Assert.Equal(3, r.Extensions.Count);
        GpoExtension bad = Assert.Single(r.Extensions, e => !e.Ok);
        Assert.Equal("Folder Redirection", bad.Name);
        Assert.Equal(5, bad.ErrorCode);
        Assert.Equal("{25537BA6-77A8-11D2-9B6C-0000F8080861}", bad.Guid);
        Assert.Single(r.Errors);
        Assert.Contains("Folder Redirection", r.Errors[0]);
        // The infrastructure extension wins even though Registry ended later.
        Assert.Equal("2026-12-03T09:00:05", r.LastRefreshAt);
    }

    [Fact]
    public void Last_refresh_falls_back_to_latest_end_time()
    {
        const string xml = """
            <Rsop><ComputerResults>
              <ExtensionStatus><Name>A</Name><Identifier>{11111111-1111-1111-1111-111111111111}</Identifier><EndTime>2026-01-01T10:00:00</EndTime><Error>0</Error></ExtensionStatus>
              <ExtensionStatus><Name>B</Name><Identifier>{22222222-2222-2222-2222-222222222222}</Identifier><EndTime>2026-01-02T10:00:00</EndTime><Error>0</Error></ExtensionStatus>
            </ComputerResults></Rsop>
            """;

        Assert.Equal("2026-01-02T10:00:00", ParseText(xml).LastRefreshAt);
    }

    [Fact]
    public void Extension_data_is_skipped()
    {
        GpoScopeReport r = GpResultParser.ParseFile(Fixture("computer.xml"));

        Assert.DoesNotContain(r.Applied, a => a.Name == "SHOULD-NOT-BE-READ");
        Assert.DoesNotContain(r.Denied, d => d.Name == "SHOULD-NOT-BE-READ");
    }

    [Fact]
    public void Document_with_user_results_first_reports_the_user_block()
    {
        GpoScopeReport r = GpResultParser.ParseFile(Fixture("computer-and-user.xml"));

        Assert.Equal("user", r.Scope);
        Assert.Equal(@"CORP\alice", r.Account);
        Assert.True(r.SlowLink);
        GpoApplied a = Assert.Single(r.Applied);
        Assert.Equal("{CCCCCCCC-1111-2222-3333-444444444444}", a.Guid);
        Assert.Equal("2026-12-03T09:16:00", r.ReadTime);
    }

    [Fact]
    public void Utf16_file_with_bom_is_read()
    {
        byte[] raw = File.ReadAllBytes(Fixture("computer-utf16.xml"));
        Assert.Equal(0xFF, raw[0]);
        Assert.Equal(0xFE, raw[1]);

        GpoScopeReport r = GpResultParser.ParseFile(Fixture("computer-utf16.xml"));

        Assert.Equal(3, r.Applied.Count);
        Assert.Equal(6, r.Denied.Count);
    }

    [Fact]
    public void Namespaces_and_prefixes_do_not_matter()
    {
        string text = File.ReadAllText(Fixture("computer.xml"), Encoding.UTF8)
            .Replace("http://www.microsoft.com/GroupPolicy/Rsop", "urn:other:ns")
            .Replace("http://www.microsoft.com/GroupPolicy/Types", "urn:other:types")
            .Replace("<Rsop ", "<x:Rsop xmlns:x=\"urn:other:ns\" ").Replace("</Rsop>", "</x:Rsop>")
            .Replace("<ComputerResults>", "<x:ComputerResults>").Replace("</ComputerResults>", "</x:ComputerResults>");
        GpoScopeReport baseline = GpResultParser.ParseFile(Fixture("computer.xml"));

        GpoScopeReport r = ParseText(text);

        Assert.Equal(baseline.Applied, r.Applied);
        Assert.Equal(baseline.Denied, r.Denied);
        Assert.Equal(baseline.Extensions, r.Extensions);
    }

    [Fact]
    public void Document_with_a_dtd_is_rejected()
    {
        Assert.Throws<XmlException>(() => GpResultParser.ParseFile(Fixture("dtd.xml")));
    }

    [Fact]
    public void Document_without_results_is_not_found()
    {
        Assert.False(ParseText("<Rsop><ReadTime>2026-01-01T00:00:00</ReadTime></Rsop>").Found);
    }

    [Fact]
    public void Caps_limit_gpos_extensions_and_string_length()
    {
        var sb = new StringBuilder("<Rsop><ComputerResults><Name>" + new string('n', 2000) + "</Name>");
        for (int i = 0; i < 250; i++)
        {
            sb.Append($"<GPO><Name>G{i}</Name><Link><SOMPath>x</SOMPath><AppliedOrder>{i + 1}</AppliedOrder></Link></GPO>");
        }

        for (int i = 0; i < 150; i++)
        {
            sb.Append($"<ExtensionStatus><Name>E{i}</Name><Error>0</Error></ExtensionStatus>");
        }

        sb.Append("</ComputerResults></Rsop>");

        GpoScopeReport r = ParseText(sb.ToString());

        Assert.Equal(GpResultParser.MaxGpos, r.Applied.Count + r.Denied.Count);
        Assert.Equal(GpResultParser.MaxExtensions, r.Extensions.Count);
        Assert.Equal(GpResultParser.MaxStringLength, r.Account!.Length);
    }

    [Fact]
    public void Dictionary_uses_the_contract_keys()
    {
        Dictionary<string, object?> d = GpResultParser.ParseFile(Fixture("computer.xml")).ToDictionary();

        Assert.Equal(
            new[] {"account", "som", "site", "read_time", "last_refresh_at", "slow_link", "applied", "denied", "extensions", "errors"},
            d.Keys.ToArray());
        var applied = (List<Dictionary<string, object?>>)d["applied"]!;
        Assert.Equal(
            new[] {"guid", "name", "link_som", "link_order", "enforced", "version_ad", "version_sysvol"},
            applied[0].Keys.ToArray());
        var ext = (List<Dictionary<string, object?>>)d["extensions"]!;
        Assert.Equal("error", ext.Single(e => (long)e["error_code"]! != 0)["status"]);
    }
}
