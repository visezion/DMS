using System.Formats.Asn1;
using System.Net;
using System.Security.Cryptography.X509Certificates;
using System.Text;
using Dms.Identity.AuthService.Directory;
using Dms.Identity.AuthService.Logon;
using Dms.Identity.AuthService.Security;
using Dms.Identity.AuthService.Tests.Support;

namespace Dms.Identity.AuthService.Tests;

public sealed class ProtocolHelperTests
{
    [Fact]
    public void Ppolicy_error_control_decodes_to_the_matching_bind_outcome()
    {
        // SEQUENCE { error [1] accountLocked(1) }
        var locked = PpolicyResponse.TryParse(new byte[] { 0x30, 0x03, 0x81, 0x01, 0x01 })!;
        Assert.Equal(PpolicyError.AccountLocked, locked.Error);
        Assert.Equal(BindOutcome.AccountLocked, locked.ToBindOutcome());

        Assert.Equal(BindOutcome.PasswordExpired, PpolicyResponse.TryParse(new byte[] { 0x30, 0x03, 0x81, 0x01, 0x00 })!.ToBindOutcome());
        Assert.Equal(BindOutcome.MustChangePassword, PpolicyResponse.TryParse(new byte[] { 0x30, 0x03, 0x81, 0x01, 0x02 })!.ToBindOutcome());
        Assert.Null(PpolicyResponse.TryParse(new byte[] { 0x30, 0x03, 0x81, 0x01, 0x06 })!.ToBindOutcome()); // passwordTooShort is not a bind problem
    }

    [Fact]
    public void Ppolicy_warnings_decode_and_garbage_is_ignored()
    {
        // SEQUENCE { warning [0] { timeBeforeExpiration [0] 300 } }
        var warn = PpolicyResponse.TryParse(new byte[] { 0x30, 0x06, 0xA0, 0x04, 0x80, 0x02, 0x01, 0x2C })!;
        Assert.Equal(300, warn.SecondsBeforeExpiry);
        Assert.Null(warn.Error);

        var grace = PpolicyResponse.TryParse(new byte[] { 0x30, 0x05, 0xA0, 0x03, 0x81, 0x01, 0x02 })!;
        Assert.Equal(2, grace.GraceLoginsRemaining);

        Assert.Null(PpolicyResponse.TryParse(null));
        Assert.Null(PpolicyResponse.TryParse(new byte[] { 0xFF, 0x01 }));
    }

    [Fact]
    public void Unicode_pwd_is_the_quoted_password_in_UTF16LE()
    {
        byte[] bytes = LdapEncoding.EncodeUnicodePwd("pässw0rd!");
        Assert.Equal(Encoding.Unicode.GetBytes("\"pässw0rd!\""), bytes);
        Assert.Equal((byte)'"', bytes[0]);
        Assert.Equal(0, bytes[1]);
    }

    [Fact]
    public void Password_modify_value_is_a_BER_sequence_of_user_old_and_new()
    {
        byte[] value = LdapEncoding.EncodePasswordModify("uid=a,dc=x", "old-pw", "new-pw");
        var seq = new AsnReader(value, AsnEncodingRules.BER).ReadSequence();
        Assert.Equal("uid=a,dc=x", Encoding.UTF8.GetString(seq.ReadOctetString(new Asn1Tag(TagClass.ContextSpecific, 0))));
        Assert.Equal("old-pw", Encoding.UTF8.GetString(seq.ReadOctetString(new Asn1Tag(TagClass.ContextSpecific, 1))));
        Assert.Equal("new-pw", Encoding.UTF8.GetString(seq.ReadOctetString(new Asn1Tag(TagClass.ContextSpecific, 2))));
        Assert.Equal("1.3.6.1.4.1.4203.1.11.1", LdapEncoding.PasswordModifyOid);

        // Long values use the multi-byte BER length form.
        string longPw = new('p', 300);
        var long2 = new AsnReader(LdapEncoding.EncodePasswordModify("u", longPw, longPw), AsnEncodingRules.BER).ReadSequence();
        long2.ReadOctetString(new Asn1Tag(TagClass.ContextSpecific, 0));
        Assert.Equal(300, long2.ReadOctetString(new Asn1Tag(TagClass.ContextSpecific, 1)).Length);
    }

    [Theory]
    [InlineData("jdoe", "jdoe")]
    [InlineData("a*)(uid=*", "a\\2a\\29\\28uid=\\2a")]
    [InlineData("back\\slash", "back\\5cslash")]
    public void Filter_values_are_escaped(string input, string expected) => Assert.Equal(expected, LdapEncoding.EscapeFilterValue(input));

    [Theory]
    [InlineData("jdoe", "jdoe")]
    [InlineData("Doe, Jane", "Doe\\, Jane")]
    [InlineData("#lead", "\\#lead")]
    [InlineData("x=y+z", "x\\=y\\+z")]
    public void DN_values_are_escaped(string input, string expected) => Assert.Equal(expected, LdapEncoding.EscapeDnValue(input));

    [Theory]
    [InlineData("jdoe", true)]
    [InlineData("12345678901234567890", true)]
    [InlineData("123456789012345678901", false)]
    [InlineData("", false)]
    [InlineData("a\"b", false)]
    [InlineData("a/b", false)]
    [InlineData("a\\b", false)]
    [InlineData("a[b", false)]
    [InlineData("a]b", false)]
    [InlineData("a:b", false)]
    [InlineData("a;b", false)]
    [InlineData("a|b", false)]
    [InlineData("a=b", false)]
    [InlineData("a,b", false)]
    [InlineData("a+b", false)]
    [InlineData("a*b", false)]
    [InlineData("a?b", false)]
    [InlineData("a<b", false)]
    [InlineData("a>b", false)]
    [InlineData("a@b", false)]
    [InlineData("name.", false)]
    public void SamAccountName_rules(string name, bool valid)
    {
        Assert.Equal(valid, SamAccountNameMapper.TryMap(name, out string sam, out string reason));
        Assert.Equal(name, sam); // never renamed
        Assert.Equal(valid, reason.Length == 0);
    }

    [Fact]
    public void Server_certificate_host_name_must_match_and_chain_to_the_configured_CA()
    {
        using var pki = new TestPki("Srv");
        using var key = System.Security.Cryptography.RSA.Create(2048);
        var req = new CertificateRequest("CN=ldap.lab.test", key, System.Security.Cryptography.HashAlgorithmName.SHA256, System.Security.Cryptography.RSASignaturePadding.Pkcs1);
        var san = new SubjectAlternativeNameBuilder();
        san.AddDnsName("ldap.lab.test");
        san.AddDnsName("*.wild.test");
        san.AddIpAddress(IPAddress.Parse("10.1.1.1"));
        req.CertificateExtensions.Add(san.Build());
        req.CertificateExtensions.Add(new X509EnhancedKeyUsageExtension(new System.Security.Cryptography.OidCollection { new("1.3.6.1.5.5.7.3.1") }, true));
        using var leaf = req.Create(pki.IssuingWithKey, DateTimeOffset.UtcNow.AddDays(-1), DateTimeOffset.UtcNow.AddDays(10), new byte[] { 9, 9 });

        Assert.True(CertificateTrust.HostMatches(leaf, new[] { "ldap.lab.test" }));
        Assert.True(CertificateTrust.HostMatches(leaf, new[] { "a.wild.test" }));
        Assert.True(CertificateTrust.HostMatches(leaf, new[] { "10.1.1.1" }));
        Assert.False(CertificateTrust.HostMatches(leaf, new[] { "evil.test" }));
        Assert.False(CertificateTrust.HostMatches(leaf, new[] { "a.b.wild.test" }));
        Assert.False(CertificateTrust.VerifyServer(leaf, new[] { "evil.test" }, pki.ChainPem));
    }

    [Fact]
    public async Task Pooled_connection_is_reused_and_replaced_after_an_unavailable_error()
    {
        var world = new FakeLdapWorld();
        world.OpenLdap.Passwords["cn=svc"] = "pw";
        world.OpenLdap.Add("cn=a,dc=x", ("cn", "a"));
        var endpoint = new DirectoryEndpoint(new[] { FakeLdapWorld.LdapHost }, 636, DirectoryEncryption.Ldaps, null, TimeSpan.FromSeconds(1), TimeSpan.FromSeconds(1));
        using var pool = new ServiceConnectionPool(world, endpoint, "cn=svc", "pw", 2, new ListLogger<ProtocolHelperTests>(new()));

        for (int i = 0; i < 3; i++)
        {
            await pool.ExecuteAsync(c => c.SearchAsync("dc=x", SearchScope.Subtree, "(cn=a)", new[] { "cn" }, 1, CancellationToken.None), CancellationToken.None);
        }

        Assert.Single(world.Connections); // one connection served three operations

        int calls = 0;
        var result = await pool.ExecuteAsync(c =>
        {
            if (calls++ == 0) throw new DirectoryException(DirectoryErrorKind.Unavailable, "stale");
            return c.SearchAsync("dc=x", SearchScope.Subtree, "(cn=a)", new[] { "cn" }, 1, CancellationToken.None);
        }, CancellationToken.None);

        Assert.Single(result);
        Assert.Equal(2, world.Connections.Count); // a fresh connection replaced the stale one
    }

    [Fact]
    public void Modification_ToString_does_not_expose_values()
    {
        var mod = new AttributeModification("unicodePwd", ModificationKind.Replace, new[] { Encoding.Unicode.GetBytes("\"" + Secrets.UserPassword + "\"") });
        Assert.DoesNotContain(Secrets.UserPassword, mod.ToString());
    }

    [Fact]
    public void Request_ToString_does_not_expose_passwords()
    {
        var text = Harness.Request(op: "change_password", newPassword: Secrets.NewPassword).ToString();
        Assert.DoesNotContain(Secrets.UserPassword, text);
        Assert.DoesNotContain(Secrets.NewPassword, text);
        Assert.Contains("jdoe", text);
    }
}
