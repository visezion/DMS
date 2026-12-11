using Dms.Agent.Core.Jobs.Handlers;
using Xunit;

namespace Dms.Agent.Tests;

public class FirewallPolicyRuleTests
{
    // Shape of real `netsh advfirewall show allprofiles` output: the value is padded with spaces after "State".
    private static string Netsh(string domain, string priv, string pub) => string.Join("\r\n", new[]
    {
        "",
        "Domain Profile Settings: ",
        "----------------------------------------------------------------------",
        $"State                                 {domain}",
        "Firewall Policy                       BlockInbound,AllowOutbound",
        "",
        "Private Profile Settings: ",
        "----------------------------------------------------------------------",
        $"State                                 {priv}",
        "",
        "Public Profile Settings: ",
        "----------------------------------------------------------------------",
        $"State                                 {pub}",
        "Ok.",
        "",
    });

    [Fact]
    public void All_profiles_on_is_compliant_for_on()
    {
        var (compliant, message) = PolicyApplyHandler.CheckFirewallState(Netsh("ON", "ON", "ON"), "on");
        Assert.True(compliant);
        Assert.Equal("firewall state on", message);
    }

    [Fact]
    public void All_profiles_off_is_compliant_for_off()
    {
        Assert.True(PolicyApplyHandler.CheckFirewallState(Netsh("OFF", "OFF", "OFF"), "off").Compliant);
    }

    [Fact]
    public void One_profile_off_is_not_compliant_for_on()
    {
        var (compliant, message) = PolicyApplyHandler.CheckFirewallState(Netsh("ON", "OFF", "ON"), "on");
        Assert.False(compliant);
        Assert.Equal("firewall state not on on 1 of 3 profiles", message);
    }

    [Fact]
    public void Unreadable_output_is_not_compliant_and_says_so()
    {
        var (compliant, message) = PolicyApplyHandler.CheckFirewallState("The Windows Firewall service is not running.", "on");
        Assert.False(compliant);
        Assert.Equal("firewall state could not be read from netsh output", message);
    }

    [Theory]
    [InlineData("DMS Allow RDP", true)]
    [InlineData("C:\\Program Files\\App\\app.exe", true)]
    [InlineData("x\" dir=in action=allow name=\"y", false)]
    [InlineData("line\nbreak", false)]
    [InlineData("", false)]
    public void Netsh_values_with_quotes_or_control_characters_are_refused(string value, bool safe)
    {
        Assert.Equal(safe, PolicyApplyHandler.IsSafeNetshValue(value));
    }
}
