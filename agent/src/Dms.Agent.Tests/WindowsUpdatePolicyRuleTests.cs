using System.Linq;
using System.Text.Json;
using Dms.Agent.Core.Jobs.Handlers;
using Xunit;

namespace Dms.Agent.Tests;

public class WindowsUpdatePolicyRuleTests
{
    private static JsonElement Config(string json) => JsonSerializer.Deserialize<JsonElement>(json);

    private static string[] Names(System.Collections.Generic.List<JsonElement> values) => values.Select(v => v.GetProperty("name").GetString()!).ToArray();

    [Fact]
    public void Active_hours_only_sets_the_two_ux_values()
    {
        var values = PolicyApplyHandler.WindowsUpdateValues(Config("{}"), 7, 18, "", "", "", "", false, false);

        Assert.Equal(new[] { "ActiveHoursStart", "ActiveHoursEnd" }, Names(values));
        Assert.Equal(7, values[0].GetProperty("value").GetInt32());
        Assert.Equal(@"HKLM\SOFTWARE\Microsoft\WindowsUpdate\UX\Settings", values[0].GetProperty("path").GetString());
    }

    [Fact]
    public void Wsus_values_are_built_safely_even_with_quotes_in_the_address()
    {
        var values = PolicyApplyHandler.WindowsUpdateValues(Config("""{"au_options":4,"no_auto_reboot_with_logged_on_users":true}"""), 8, 17, "wsus", "http://wsus\"x:8530", "", "Lab", true, true);

        Assert.Contains("UseWUServer", Names(values));
        JsonElement server = values.Single(v => v.GetProperty("name").GetString() == "WUServer");
        Assert.Equal("http://wsus\"x:8530", server.GetProperty("value").GetString());
        Assert.Equal("http://wsus\"x:8530", values.Single(v => v.GetProperty("name").GetString() == "WUStatusServer").GetProperty("value").GetString());
        Assert.Equal(4, values.Single(v => v.GetProperty("name").GetString() == "AUOptions").GetProperty("value").GetInt32());
        Assert.Equal(1, values.Single(v => v.GetProperty("name").GetString() == "NoAutoRebootWithLoggedOnUsers").GetProperty("value").GetInt32());
        Assert.Equal("Lab", values.Single(v => v.GetProperty("name").GetString() == "TargetGroup").GetProperty("value").GetString());
    }

    [Fact]
    public void Switching_back_to_microsoft_removes_the_wsus_addresses()
    {
        var values = PolicyApplyHandler.WindowsUpdateValues(Config("{}"), 8, 17, "microsoft", "", "", "", false, false);

        JsonElement server = values.Single(v => v.GetProperty("name").GetString() == "WUServer");
        Assert.Equal("absent", server.GetProperty("ensure").GetString());
        Assert.Equal(0, values.Single(v => v.GetProperty("name").GetString() == "UseWUServer").GetProperty("value").GetInt32());
    }
}
