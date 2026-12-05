using System.DirectoryServices.Protocols;
using System.Net;
using System.Text.Json;
using DirectoryException = Dms.Identity.AuthService.Directory.DirectoryException;
using SearchScope = Dms.Identity.AuthService.Directory.SearchScope;
using Dms.Identity.AuthService.Config;
using Dms.Identity.AuthService.Directory;
using Dms.Identity.AuthService.Tests.Support;

namespace Dms.Identity.AuthService.Tests;

public sealed class EncryptionTests
{
    /// <summary>Records what the connection does to the library, in order.</summary>
    private sealed class RecordingTransport(bool startTlsFails = false) : ILdapTransport
    {
        public List<string> Calls { get; } = new();

        public void StartTls()
        {
            Calls.Add("starttls");
            if (startTlsFails) throw new LdapException(-11, "tls");
        }

        public void Bind(NetworkCredential credential) => Calls.Add("bind");

        public DirectoryResponse Send(DirectoryRequest request, TimeSpan timeout)
        {
            Calls.Add("send");
            return null!;
        }

        public void Dispose() { }
    }

    private static DirectoryEndpoint Endpoint(DirectoryEncryption mode, bool allowInsecure = false) =>
        new(new[] { "dc.test" }, 389, mode, null, TimeSpan.FromSeconds(1), TimeSpan.FromSeconds(1), allowInsecure);

    [Theory]
    [InlineData("ldaps", DirectoryEncryption.Ldaps)]
    [InlineData("LDAPS", DirectoryEncryption.Ldaps)]
    [InlineData("starttls", DirectoryEncryption.StartTls)]
    [InlineData("StartTLS", DirectoryEncryption.StartTls)]
    [InlineData("none", DirectoryEncryption.None)]
    [InlineData("", DirectoryEncryption.Ldaps)]
    [InlineData(null, DirectoryEncryption.Ldaps)]
    public void Encryption_text_maps_to_a_mode(string? text, DirectoryEncryption expected)
    {
        Assert.True(DirectoryEncryptionMode.TryParse(text, out var mode));
        Assert.Equal(expected, mode);
    }

    [Fact]
    public void Unknown_encryption_text_is_rejected_and_fails_closed_to_ldaps()
    {
        Assert.False(DirectoryEncryptionMode.TryParse("tls1", out _));
        Assert.Equal(DirectoryEncryption.Ldaps, DirectoryEncryptionMode.Parse("tls1"));
    }

    [Fact]
    public void Legacy_UseLdaps_maps_to_ldaps_or_none()
    {
        Assert.Equal(DirectoryEncryption.Ldaps, new OpenLdapOptions { UseLdaps = true }.EncryptionMode);
        Assert.Equal(DirectoryEncryption.None, new OpenLdapOptions { UseLdaps = false }.EncryptionMode);
        Assert.True(new OpenLdapOptions().UseLdaps);
        Assert.False(new OpenLdapOptions { Encryption = "starttls" }.UseLdaps);
    }

    [Fact]
    public void Default_ports_follow_the_mode_and_an_explicit_port_wins()
    {
        Assert.Equal(636, new OpenLdapOptions().EffectivePort);
        Assert.Equal(389, new OpenLdapOptions { Encryption = "starttls" }.EffectivePort);
        Assert.Equal(389, new OpenLdapOptions { Encryption = "none" }.EffectivePort);
        Assert.Equal(1636, new OpenLdapOptions { Port = 1636 }.EffectivePort);
        Assert.Equal(636, new SambaOptions().EffectivePort);
        Assert.Equal(389, new SambaOptions { Encryption = "starttls" }.EffectivePort);
        Assert.Equal(3269, new SambaOptions { Encryption = "starttls", Port = 3269 }.EffectivePort);
    }

    [Fact]
    public void Endpoints_carry_the_mode_and_default_port()
    {
        var ldap = OpenLdapDirectory.EndpointFor(new OpenLdapOptions { Hosts = { "h" }, Encryption = "starttls" });
        Assert.Equal(DirectoryEncryption.StartTls, ldap.Encryption);
        Assert.Equal(389, ldap.Port);

        var samba = SambaDirectory.WriteEndpoint(new SambaOptions { WriteDc = "dc" });
        Assert.Equal(DirectoryEncryption.Ldaps, samba.Encryption);
        Assert.Equal(636, samba.Port);
    }

    [Fact]
    public async Task Starttls_is_requested_before_the_bind()
    {
        var transport = new RecordingTransport();
        using var connection = new LdapDirectoryConnection(Endpoint(DirectoryEncryption.StartTls), transport);

        var result = await connection.BindAsync("cn=x", "secret", CancellationToken.None);
        await connection.BindAsync("cn=x", "secret", CancellationToken.None);

        Assert.True(result.Succeeded);
        Assert.Equal(new[] { "starttls", "bind", "bind" }, transport.Calls); // upgraded once, always first
    }

    [Fact]
    public async Task Failed_starttls_fails_closed_and_nothing_is_sent()
    {
        var transport = new RecordingTransport(startTlsFails: true);
        using var connection = new LdapDirectoryConnection(Endpoint(DirectoryEncryption.StartTls), transport);

        var result = await connection.BindAsync("cn=x", "secret", CancellationToken.None);
        var again = await connection.BindAsync("cn=x", "secret", CancellationToken.None);
        var ex = await Assert.ThrowsAsync<DirectoryException>(() => connection.SearchAsync("dc=x", SearchScope.Base, "(a=b)", new[] { "a" }, 1, CancellationToken.None));

        Assert.Equal(BindOutcome.Unavailable, result.Outcome);
        Assert.Equal(BindOutcome.Unavailable, again.Outcome);
        Assert.Equal(DirectoryErrorKind.Unavailable, ex.Kind);
        Assert.Equal(new[] { "starttls" }, transport.Calls); // no bind, no request, no retry in clear text
    }

    [Fact]
    public async Task Ldaps_does_not_issue_starttls()
    {
        var transport = new RecordingTransport();
        using var connection = new LdapDirectoryConnection(Endpoint(DirectoryEncryption.Ldaps), transport);
        await connection.BindAsync("cn=x", "secret", CancellationToken.None);
        Assert.Equal(new[] { "bind" }, transport.Calls);
    }

    [Fact]
    public async Task Plain_connection_needs_allow_insecure()
    {
        var refused = new RecordingTransport();
        using (var connection = new LdapDirectoryConnection(Endpoint(DirectoryEncryption.None), refused))
        {
            Assert.Equal(BindOutcome.Unavailable, (await connection.BindAsync("cn=x", "secret", CancellationToken.None)).Outcome);
        }

        Assert.Empty(refused.Calls);

        var allowed = new RecordingTransport();
        using (var connection = new LdapDirectoryConnection(Endpoint(DirectoryEncryption.None, allowInsecure: true), allowed))
        {
            Assert.True((await connection.BindAsync("cn=x", "secret", CancellationToken.None)).Succeeded);
        }

        Assert.Equal(new[] { "bind" }, allowed.Calls);
    }

    [Fact]
    public async Task Unicode_password_is_never_sent_on_a_plain_connection()
    {
        var transport = new RecordingTransport();
        using var connection = new LdapDirectoryConnection(Endpoint(DirectoryEncryption.None, allowInsecure: true), transport);
        var change = new AttributeModification("unicodePwd", ModificationKind.Replace, new[] { new byte[] { 1, 2 } });

        await Assert.ThrowsAsync<DirectoryException>(() => connection.ModifyAsync("cn=x", new[] { change }, CancellationToken.None));

        Assert.Empty(transport.Calls);
    }

    [Theory]
    [InlineData("ldaps")]
    [InlineData("starttls")]
    public async Task Samba_writes_the_password_when_the_connection_is_encrypted(string mode)
    {
        var h = new Harness(o => o.Samba.Encryption = mode);
        var user = new SambaUser($"CN=jdoe,{Harness.AdOu}", "jdoe", null, true);
        h.World.Ad.Add(user.Dn, ("sAMAccountName", "jdoe"));

        await h.Samba.SetPasswordAsync(user, Secrets.NewPassword, "dms-pwd:1", true, CancellationToken.None);

        Assert.Single(h.World.AdWrites);
    }

    [Fact]
    public async Task Samba_refuses_to_write_unicodePwd_on_a_plain_connection()
    {
        var h = new Harness(o => o.Samba.Encryption = "none");
        var user = new SambaUser($"CN=jdoe,{Harness.AdOu}", "jdoe", null, true);
        h.World.Ad.Add(user.Dn, ("sAMAccountName", "jdoe"));

        var ex = await Assert.ThrowsAsync<DirectoryException>(() => h.Samba.SetPasswordAsync(user, Secrets.NewPassword, "dms-pwd:1", true, CancellationToken.None));

        Assert.DoesNotContain(Secrets.NewPassword, ex.Message);
        Assert.Empty(h.World.AdWrites);
        Assert.Empty(h.World.Connections);
    }

    [Fact]
    public void Remote_config_parses_encryption_for_both_directories()
    {
        var remote = JsonSerializer.Deserialize<RemoteConfig>("""{"openldap":{"encryption":"starttls"},"samba":{"encryption":"starttls","port":389}}""")!;
        Assert.Equal("starttls", remote.OpenLdap!.Encryption);
        Assert.Equal("starttls", remote.Samba!.Encryption);

        var h = new Harness();
        Assert.True(h.Settings.Apply(remote));
        Assert.Equal(DirectoryEncryption.StartTls, h.Settings.Current.OpenLdap.EncryptionMode);
        Assert.Equal(389, h.Settings.Current.OpenLdap.EffectivePort);
        Assert.Equal(DirectoryEncryption.StartTls, h.Settings.Current.Samba.EncryptionMode);
        Assert.Equal(389, h.Settings.Current.Samba.EffectivePort);
    }

    [Fact]
    public void Remote_config_without_encryption_keeps_the_local_value()
    {
        var h = new Harness(o => { o.OpenLdap.Encryption = "starttls"; o.Samba.Encryption = "starttls"; });
        Assert.True(h.Settings.Apply(JsonSerializer.Deserialize<RemoteConfig>("""{"openldap":{"base_dn":"dc=lab,dc=test"},"samba":{"auto_provision":false}}""")!));
        Assert.Equal("starttls", h.Settings.Current.OpenLdap.Encryption);
        Assert.Equal("starttls", h.Settings.Current.Samba.Encryption);
    }

    [Fact]
    public void Validator_explains_bad_encryption_values()
    {
        var problems = OptionsValidator.ValidateEffective(
            new OpenLdapOptions { Encryption = "tls1" }, new SambaOptions { Encryption = "none" }, new RateLimitOptions());
        Assert.Contains(problems, p => p.Contains("OpenLdap:Encryption must be ldaps, starttls or none"));
        Assert.Contains(problems, p => p.Contains("Samba:Encryption is none"));

        var unknownSamba = OptionsValidator.ValidateEffective(new OpenLdapOptions(), new SambaOptions { Encryption = "x" }, new RateLimitOptions());
        Assert.Contains(unknownSamba, p => p.Contains("Samba:Encryption must be ldaps or starttls"));

        var plain = new OpenLdapOptions { Encryption = "none" };
        Assert.Contains(OptionsValidator.ValidateEffective(plain, new SambaOptions(), new RateLimitOptions()), p => p.Contains("plain LDAP is refused"));
        plain.AllowInsecure = true;
        Assert.DoesNotContain(OptionsValidator.ValidateEffective(plain, new SambaOptions(), new RateLimitOptions()), p => p.Contains("plain LDAP"));
        Assert.DoesNotContain(OptionsValidator.ValidateEffective(new OpenLdapOptions { Encryption = "starttls" }, new SambaOptions { Encryption = "starttls" }, new RateLimitOptions()), p => p.Contains("Encryption"));
    }
}
