using System.IO.Pipes;
using System.Security.AccessControl;
using System.Security.Principal;
using Dms.Freeze.Service.Pipe;
using Xunit;

namespace Dms.Freeze.Tests.Service;

public class SecurePipeTests
{
    private const int GenericAll = 0x10000000;
    private const int FileCreatePipeInstance = 0x4;

    private static CommonAce[] Aces(string sddl)
    {
        var descriptor = new RawSecurityDescriptor(sddl);
        Assert.NotNull(descriptor.DiscretionaryAcl);
        return descriptor.DiscretionaryAcl.Cast<CommonAce>().ToArray();
    }

    private static string Sid(WellKnownSidType type) => new SecurityIdentifier(type, null).Value;

    [Fact]
    public void The_base_descriptor_is_a_protected_acl_that_denies_the_network_and_allows_only_system_and_administrators()
    {
        string sddl = SecurePipe.BuildSddl();

        Assert.Equal(SecurePipe.BaseSddl, sddl);
        Assert.StartsWith("D:P", sddl, StringComparison.Ordinal);

        var descriptor = new RawSecurityDescriptor(sddl);
        Assert.True((descriptor.ControlFlags & ControlFlags.DiscretionaryAclProtected) != 0);

        CommonAce[] aces = Aces(sddl);
        Assert.Equal(3, aces.Length);

        Assert.Equal(AceType.AccessDenied, aces[0].AceType);
        Assert.Equal(Sid(WellKnownSidType.NetworkSid), aces[0].SecurityIdentifier.Value);

        Assert.Equal(AceType.AccessAllowed, aces[1].AceType);
        Assert.Equal(Sid(WellKnownSidType.LocalSystemSid), aces[1].SecurityIdentifier.Value);
        Assert.Equal(GenericAll, aces[1].AccessMask);

        Assert.Equal(AceType.AccessAllowed, aces[2].AceType);
        Assert.Equal(Sid(WellKnownSidType.BuiltinAdministratorsSid), aces[2].SecurityIdentifier.Value);
    }

    [Fact]
    public void Nobody_else_is_granted_anything()
    {
        CommonAce[] allowed = Aces(SecurePipe.BuildSddl()).Where(a => a.AceType == AceType.AccessAllowed).ToArray();
        string[] forbidden =
        [
            Sid(WellKnownSidType.WorldSid),
            Sid(WellKnownSidType.AuthenticatedUserSid),
            Sid(WellKnownSidType.BuiltinUsersSid),
            Sid(WellKnownSidType.AnonymousSid),
            Sid(WellKnownSidType.NetworkSid),
            Sid(WellKnownSidType.InteractiveSid),
            Sid(WellKnownSidType.BuiltinGuestsSid),
        ];

        Assert.DoesNotContain(allowed, a => forbidden.Contains(a.SecurityIdentifier.Value));
        Assert.Equal(2, allowed.Length);
    }

    [Fact]
    public void Administrators_may_read_and_write_but_not_create_further_pipe_instances()
    {
        CommonAce administrators = Aces(SecurePipe.BuildSddl()).Single(a => a.SecurityIdentifier.Value == Sid(WellKnownSidType.BuiltinAdministratorsSid));

        Assert.Equal(0x12019b, administrators.AccessMask);
        Assert.Equal(0, administrators.AccessMask & FileCreatePipeInstance);
        Assert.NotEqual(0, administrators.AccessMask & 0x1);  // FILE_READ_DATA
        Assert.NotEqual(0, administrators.AccessMask & 0x2);  // FILE_WRITE_DATA
        Assert.NotEqual(0, administrators.AccessMask & 0x100000); // SYNCHRONIZE
    }

    [Fact]
    public void The_test_principal_is_appended_after_the_fixed_entries_with_full_control()
    {
        using WindowsIdentity identity = WindowsIdentity.GetCurrent();
        string sid = identity.User!.Value;

        CommonAce[] aces = Aces(SecurePipe.BuildSddl(sid));

        Assert.Equal(4, aces.Length);
        Assert.Equal(sid, aces[3].SecurityIdentifier.Value);
        Assert.Equal(AceType.AccessAllowed, aces[3].AceType);
        Assert.Equal(GenericAll, aces[3].AccessMask);
    }

    [Theory]
    [InlineData("")]
    [InlineData("not a sid")]
    [InlineData("S-1-5-18)(A;;GA;;;WD")]
    [InlineData("WD)(A;;GA;;;WD")]
    [InlineData("S-1-5-21-1-2-3-1001)(A;;GA;;;AN")]
    public void A_test_principal_that_is_not_a_plain_sid_is_refused_so_the_descriptor_cannot_be_injected(string text)
    {
        Assert.ThrowsAny<ArgumentException>(() => SecurePipe.BuildSddl(text));
    }

    [Theory]
    [InlineData("dms-freeze-v1", true)]
    [InlineData("a", true)]
    [InlineData("Test_Pipe-9", true)]
    [InlineData("", false)]
    [InlineData("a\\b", false)]
    [InlineData("..\\evil", false)]
    [InlineData("\\\\.\\pipe\\x", false)]
    [InlineData("with space", false)]
    [InlineData("pipe/slash", false)]
    [InlineData("pipe:name", false)]
    public void Pipe_names_are_restricted_to_plain_names(string name, bool valid)
    {
        if (valid)
        {
            SecurePipe.ValidatePipeName(name);
        }
        else
        {
            Assert.Throws<ArgumentException>(() => SecurePipe.ValidatePipeName(name));
        }
    }

    [Fact]
    public void A_pipe_name_over_64_characters_is_refused()
    {
        SecurePipe.ValidatePipeName(new string('a', 64));
        Assert.Throws<ArgumentException>(() => SecurePipe.ValidatePipeName(new string('a', 65)));
    }

    [Fact]
    public void The_real_pipe_instance_carries_the_descriptor_and_claims_the_name_exclusively()
    {
        string name = "dms-freeze-test-" + Guid.NewGuid().ToString("N");
        using WindowsIdentity identity = WindowsIdentity.GetCurrent();
        string sddl = SecurePipe.BuildSddl(identity.User!.Value);

        using NamedPipeServerStream first = SecurePipe.CreateInstance(name, sddl, firstInstance: true);

        // The name is taken now: a second "first instance" must fail (somebody else must not be able to pre-empt or join us).
        IOException ex = Assert.Throws<IOException>(() => SecurePipe.CreateInstance(name, sddl, firstInstance: true));
        Assert.Contains("already owned", ex.Message, StringComparison.Ordinal);

        // A further ordinary instance of our own pipe is fine.
        using NamedPipeServerStream second = SecurePipe.CreateInstance(name, sddl, firstInstance: false);

        var security = first.GetAccessControl();
        var rules = security.GetAccessRules(true, true, typeof(SecurityIdentifier)).Cast<PipeAccessRule>().ToList();
        Assert.Contains(rules, r => r.IdentityReference.Value == Sid(WellKnownSidType.LocalSystemSid) && r.AccessControlType == AccessControlType.Allow);
        Assert.Contains(rules, r => r.IdentityReference.Value == Sid(WellKnownSidType.BuiltinAdministratorsSid) && r.AccessControlType == AccessControlType.Allow);
        Assert.Contains(rules, r => r.IdentityReference.Value == Sid(WellKnownSidType.NetworkSid) && r.AccessControlType == AccessControlType.Deny);
        Assert.DoesNotContain(rules, r => r.IdentityReference.Value == Sid(WellKnownSidType.WorldSid));
        Assert.DoesNotContain(rules, r => r.IsInherited);
        Assert.True(security.AreAccessRulesProtected);
    }

    [Fact]
    public void Somebody_without_an_entry_cannot_connect_and_a_listed_principal_can()
    {
        using WindowsIdentity identity = WindowsIdentity.GetCurrent();
        bool elevated = identity.IsSystem || new WindowsPrincipal(identity).IsInRole(WindowsBuiltInRole.Administrator);

        // 1) Without the test principal only SYSTEM and (elevated) administrators get in.
        string name = "dms-freeze-test-" + Guid.NewGuid().ToString("N");
        using (NamedPipeServerStream server = SecurePipe.CreateInstance(name, SecurePipe.BuildSddl(), firstInstance: true))
        {
            using var client = new NamedPipeClientStream(".", name, PipeDirection.InOut, PipeOptions.Asynchronous, TokenImpersonationLevel.Identification);
            if (elevated)
            {
                client.Connect(2000);
                Assert.True(client.IsConnected);
            }
            else
            {
                Assert.Throws<UnauthorizedAccessException>(() => client.Connect(2000));
            }
        }

        // 2) With this user listed, the very same process gets in whatever its elevation.
        string second = "dms-freeze-test-" + Guid.NewGuid().ToString("N");
        using (NamedPipeServerStream server = SecurePipe.CreateInstance(second, SecurePipe.BuildSddl(identity.User!.Value), firstInstance: true))
        {
            using var client = new NamedPipeClientStream(".", second, PipeDirection.InOut, PipeOptions.Asynchronous, TokenImpersonationLevel.Identification);
            client.Connect(2000);
            Assert.True(client.IsConnected);
        }
    }
}
