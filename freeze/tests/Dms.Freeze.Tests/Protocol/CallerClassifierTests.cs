using System.Security.Principal;
using Dms.Freeze.Core.Protocol;
using Dms.Freeze.Service.Pipe;
using Xunit;

namespace Dms.Freeze.Tests.Protocol;

public class CallerClassifierTests
{
    private const string Bob = "S-1-5-21-1111-2222-3333-1001";
    private const string System_ = "S-1-5-18";
    private const string Admins = "S-1-5-32-544";
    private const string Network = "S-1-5-2";
    private const string Users = "S-1-5-32-545";

    private static TokenFacts Token(string user, params TokenGroup[] groups) => new(user, "PC\\" + user, groups);

    private static TokenGroup Enabled(string sid) => new(sid, Enabled: true, DenyOnly: false);

    private static TokenGroup DenyOnly(string sid) => new(sid, Enabled: false, DenyOnly: true);

    [Fact]
    public void Local_system_is_system_even_with_no_groups()
    {
        Assert.Equal(CallerKind.System, CallerClassifier.Classify(Token(System_)).Kind);
        Assert.Equal(CallerKind.System, CallerClassifier.Classify(Token("s-1-5-18")).Kind);
    }

    [Fact]
    public void An_elevated_administrator_is_an_administrator()
    {
        Assert.Equal(CallerKind.Administrator, CallerClassifier.Classify(Token(Bob, Enabled(Users), Enabled(Admins))).Kind);
    }

    [Fact]
    public void A_filtered_administrator_token_is_not_elevated()
    {
        // UAC: the Administrators SID is present but "use for deny only".
        Assert.Equal(CallerKind.NotElevated, CallerClassifier.Classify(Token(Bob, Enabled(Users), DenyOnly(Admins))).Kind);
    }

    [Fact]
    public void An_administrators_group_that_is_neither_enabled_nor_deny_only_is_not_elevated()
    {
        Assert.Equal(CallerKind.NotElevated, CallerClassifier.Classify(Token(Bob, new TokenGroup(Admins, Enabled: false, DenyOnly: false))).Kind);
    }

    [Fact]
    public void A_user_without_the_administrators_group_is_other()
    {
        Assert.Equal(CallerKind.Other, CallerClassifier.Classify(Token(Bob, Enabled(Users))).Kind);
        Assert.Equal(CallerKind.Other, CallerClassifier.Classify(Token(Bob)).Kind);
    }

    [Fact]
    public void A_network_logon_is_never_accepted_whoever_it_claims_to_be()
    {
        Assert.Equal(CallerKind.Network, CallerClassifier.Classify(Token(Bob, Enabled(Network), Enabled(Admins))).Kind);
        Assert.Equal(CallerKind.Network, CallerClassifier.Classify(Token(System_, Enabled(Network))).Kind);
    }

    [Fact]
    public void A_network_group_that_is_not_enabled_does_not_count()
    {
        Assert.Equal(CallerKind.Administrator, CallerClassifier.Classify(Token(Bob, DenyOnly(Network), Enabled(Admins))).Kind);
    }

    [Fact]
    public void The_test_hook_only_promotes_the_exact_sid()
    {
        TokenFacts filtered = Token(Bob, Enabled(Users), DenyOnly(Admins));

        Assert.Equal(CallerKind.Administrator, CallerClassifier.Classify(filtered, testAllowedSid: Bob).Kind);
        Assert.Equal(CallerKind.NotElevated, CallerClassifier.Classify(filtered, testAllowedSid: "S-1-5-21-1111-2222-3333-1002").Kind);
        Assert.Equal(CallerKind.Other, CallerClassifier.Classify(Token(Bob), testAllowedSid: "S-1-5-21-1111-2222-3333-1002").Kind);
    }

    [Fact]
    public void The_test_hook_cannot_promote_a_network_caller()
    {
        Assert.Equal(CallerKind.Network, CallerClassifier.Classify(Token(Bob, Enabled(Network)), testAllowedSid: Bob).Kind);
    }

    [Fact]
    public void Only_system_and_administrators_are_authorised()
    {
        Assert.True(new CallerInfo(CallerKind.System, "x", "x").IsAuthorised);
        Assert.True(new CallerInfo(CallerKind.Administrator, "x", "x").IsAuthorised);
        Assert.False(new CallerInfo(CallerKind.NotElevated, "x", "x").IsAuthorised);
        Assert.False(new CallerInfo(CallerKind.Network, "x", "x").IsAuthorised);
        Assert.False(new CallerInfo(CallerKind.Other, "x", "x").IsAuthorised);
    }

    [Fact]
    public void The_real_token_of_this_process_is_classified_consistently_with_windows()
    {
        TokenFacts facts = WindowsCallerVerifier.ReadProcessTokenFacts();
        using WindowsIdentity identity = WindowsIdentity.GetCurrent();
        bool elevatedAdministrator = new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator);

        Assert.Equal(identity.User!.Value, facts.UserSid);
        Assert.NotEmpty(facts.Groups);

        // Every enabled group Windows lists is in what we read.
        foreach (IdentityReference group in identity.Groups!)
        {
            Assert.Contains(facts.Groups, g => string.Equals(g.Sid, group.Value, StringComparison.OrdinalIgnoreCase));
        }

        CallerKind kind = CallerClassifier.Classify(facts).Kind;
        if (identity.IsSystem)
        {
            Assert.Equal(CallerKind.System, kind);
        }
        else if (elevatedAdministrator)
        {
            Assert.Equal(CallerKind.Administrator, kind);
        }
        else
        {
            // Not elevated: either a UAC-filtered administrator (deny-only group) or an ordinary user.
            Assert.True(kind is CallerKind.NotElevated or CallerKind.Other, kind.ToString());
        }
    }

    [Fact]
    public void A_filtered_token_shows_the_administrators_group_as_deny_only_in_the_raw_facts()
    {
        TokenFacts facts = WindowsCallerVerifier.ReadProcessTokenFacts();
        using WindowsIdentity identity = WindowsIdentity.GetCurrent();
        if (identity.IsSystem || new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator))
        {
            return; // an elevated token: nothing to see here
        }

        TokenGroup? admins = facts.Groups.FirstOrDefault(g => g.Sid == Admins);
        if (admins is not null)
        {
            Assert.True(admins.DenyOnly);
            Assert.False(admins.Enabled);
        }
    }
}
