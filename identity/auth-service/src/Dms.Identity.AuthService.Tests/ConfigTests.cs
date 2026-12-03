using Dms.Identity.AuthService.Config;
using Dms.Identity.AuthService.Tests.Support;

namespace Dms.Identity.AuthService.Tests;

public sealed class ConfigTests : IDisposable
{
    private readonly string _dir = System.IO.Directory.CreateTempSubdirectory("dms-auth-test").FullName;

    public void Dispose() => System.IO.Directory.Delete(_dir, true);

    private AuthServiceOptions Valid()
    {
        string cert = Path.Combine(_dir, "fullchain.pem");
        string key = Path.Combine(_dir, "privkey.pem");
        File.WriteAllText(cert, "x");
        File.WriteAllText(key, "x");
        return new AuthServiceOptions
        {
            Server = { TlsCertificatePath = cert, TlsKeyPath = key },
            Backend = { BaseUrl = "http://127.0.0.1:8000", TokenFile = Path.Combine(_dir, "service.token") },
        };
    }

    [Fact]
    public void A_complete_local_configuration_is_valid_without_any_directory_settings()
    {
        // Directory settings and secrets come from the backend, so the local file does not need them.
        Assert.Empty(OptionsValidator.Validate(Valid()));
    }

    [Fact]
    public void Problems_are_listed_together_in_plain_language()
    {
        var o = new AuthServiceOptions { Server = { Listen = "http://x", TlsCertificatePath = "", TlsKeyPath = "missing.pem", RequestTimeoutMs = 5 }, Backend = { BaseUrl = "http://10.0.0.1", TokenFile = "", EventBatchSize = 0, EventQueueCapacity = 1 } };

        var ex = Assert.Throws<ConfigurationException>(() => OptionsValidator.ThrowIfInvalid(o));

        Assert.Contains(ex.Problems, p => p.StartsWith("Server:Listen"));
        Assert.Contains(ex.Problems, p => p.StartsWith("Server:TlsCertificatePath"));
        Assert.Contains(ex.Problems, p => p.StartsWith("Server:TlsKeyPath"));
        Assert.Contains(ex.Problems, p => p.StartsWith("Server:RequestTimeoutMs"));
        Assert.Contains(ex.Problems, p => p.Contains("loopback"));
        Assert.Contains(ex.Problems, p => p.StartsWith("Backend:TokenFile"));
        Assert.Contains(ex.Problems, p => p.StartsWith("Backend:EventBatchSize"));
        Assert.Contains(ex.Problems, p => p.StartsWith("Backend:EventQueueCapacity"));
        Assert.Contains("The bridge configuration is invalid", ex.Message);
        Assert.True(ex.Problems.Count >= 7);
    }

    [Fact]
    public void Default_listen_port_is_9443()
    {
        Assert.Equal("https://0.0.0.0:9443", new ServerOptions().Listen);
    }

    [Fact]
    public void Effective_settings_report_missing_directory_values_and_secrets_by_name_only()
    {
        var problems = OptionsValidator.ValidateEffective(new OpenLdapOptions { SearchPassword = "" }, new SambaOptions { ResetPassword = "" }, new RateLimitOptions { PerUsernamePerMinute = 0 });

        Assert.Contains(problems, p => p.Contains("OpenLdap:Hosts"));
        Assert.Contains(problems, p => p.Contains("OpenLdap:BaseDn"));
        Assert.Contains(problems, p => p.Contains("OpenLdap:SearchPassword"));
        Assert.Contains(problems, p => p.Contains("Samba:ResetPassword"));
        Assert.Contains(problems, p => p.Contains("Samba:WriteDc"));
        Assert.Contains(problems, p => p.Contains("Samba:ManagedOu"));
        Assert.Contains(problems, p => p.Contains("RateLimit:PerUsernamePerMinute"));
    }

    [Fact]
    public void Validation_messages_never_contain_secret_values()
    {
        var h = new Harness(o => { o.OpenLdap.BaseDn = ""; o.Samba.ManagedOu = "OU=x,DC=elsewhere"; });
        var problems = OptionsValidator.ValidateEffective(h.Options.OpenLdap, h.Options.Samba, h.Options.RateLimit);
        Assert.NotEmpty(problems);
        string all = string.Join("\n", problems);
        Assert.DoesNotContain(Secrets.SearchPassword, all);
        Assert.DoesNotContain(Secrets.ResetPassword, all);
    }

    [Theory]
    [InlineData("ManagedOu outside base")]
    public void Managed_OU_must_be_inside_the_domain(string _)
    {
        var s = new SambaOptions { BaseDn = "DC=lab,DC=test", ManagedOu = "OU=Users,DC=other,DC=net" };
        Assert.Contains(OptionsValidator.ValidateEffective(new OpenLdapOptions(), s, new RateLimitOptions()), p => p.Contains("inside Samba:BaseDn"));
    }

    [Fact]
    public void Plain_LDAP_is_refused_unless_explicitly_allowed()
    {
        var plain = new OpenLdapOptions { UseLdaps = false };
        Assert.Contains(OptionsValidator.ValidateEffective(plain, new SambaOptions(), new RateLimitOptions()), p => p.Contains("plain LDAP is refused"));
        plain.AllowInsecure = true;
        Assert.DoesNotContain(OptionsValidator.ValidateEffective(plain, new SambaOptions(), new RateLimitOptions()), p => p.Contains("plain LDAP"));
    }

    [Fact]
    public void Marker_attribute_cannot_be_unicodePwd()
    {
        var s = new SambaOptions { MarkerAttribute = "unicodePwd" };
        Assert.Contains(OptionsValidator.ValidateEffective(new OpenLdapOptions(), s, new RateLimitOptions()), p => p.Contains("MarkerAttribute"));
    }

    [Fact]
    public void Service_without_valid_directory_settings_answers_unavailable_not_an_error()
    {
        var h = new Harness(o => o.Samba.ResetPassword = "");
        var res = h.VerifyAsync(Harness.Request()).GetAwaiter().GetResult();
        Assert.Equal("unavailable", res.Status);
        Assert.Equal("service_not_configured", res.Reason);
        Assert.Empty(h.World.Connections);
    }

    [Fact]
    public void Backend_values_override_local_ones_and_the_version_increases()
    {
        var h = new Harness();
        int before = h.Settings.Current.Version;
        Assert.True(h.Settings.Apply(new RemoteConfig
        {
            RateLimits = new RemoteConfig.RemoteRateLimits { PerUsernamePerMinute = 9 },
            Samba = new RemoteConfig.RemoteSamba { MarkerAttribute = "info", AutoProvision = false },
        }));
        Assert.Equal(9, h.Settings.Current.RateLimit.PerUsernamePerMinute);
        Assert.Equal("info", h.Settings.Current.Samba.MarkerAttribute);
        Assert.False(h.Settings.Current.Samba.AutoProvision);
        Assert.Equal(before + 1, h.Settings.Current.Version);
    }
}
