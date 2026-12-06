using System.Collections.Concurrent;
using Dms.Identity.AuthService.Backend;
using Dms.Identity.AuthService.Config;
using Dms.Identity.AuthService.Directory;
using Dms.Identity.AuthService.Logon;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.AuthService.Tests.Support;

public static class Secrets
{
    // Distinctive values so a leak into any log or response is easy to spot.
    public const string UserPassword = "Corr3ct-Horse!Battery";
    public const string NewPassword = "N3w-Staple!Pass99";
    public const string SearchPassword = "SEARCH-ACCOUNT-SECRET-7731";
    public const string ResetPassword = "RESET-ACCOUNT-SECRET-4492";
}

/// <summary>Collects every log line (message plus exception text) so tests can assert on what was and was not logged.</summary>
public sealed class ListLogger<T>(ConcurrentQueue<string> sink) : ILogger<T>
{
    public IDisposable? BeginScope<TState>(TState state) where TState : notnull => null;
    public bool IsEnabled(LogLevel logLevel) => true;

    public void Log<TState>(LogLevel logLevel, EventId eventId, TState state, Exception? exception, Func<TState, Exception?, string> formatter)
    {
        string line = formatter(state, exception);
        if (state is IEnumerable<KeyValuePair<string, object?>> pairs)
        {
            line += " | " + string.Join(", ", pairs.Select(p => p.Key + "=" + p.Value));
        }

        sink.Enqueue(line + (exception is null ? "" : " | " + exception));
    }
}

public sealed class CollectingEventSink : IEventSink
{
    public ConcurrentQueue<LogonEvent> Events { get; } = new();
    public void Enqueue(LogonEvent logonEvent) => Events.Enqueue(logonEvent);
}

/// <summary>A fully wired verifier over an in-memory OpenLDAP and Samba AD.</summary>
public sealed class Harness
{
    public const string UserDn = "uid=jdoe,ou=people,dc=lab,dc=test";
    public const string AdOu = "OU=DMS Users,DC=lab,DC=test";

    public FakeLdapWorld World { get; } = new();
    public ConcurrentQueue<string> Logs { get; } = new();
    public CollectingEventSink Events { get; } = new();
    public AuthServiceOptions Options { get; } = new();
    public SettingsProvider Settings { get; }
    public FakeTime Time { get; } = new();
    public LogonVerifier Verifier { get; }
    public SambaDirectory Samba { get; }
    public RateLimiter Limiter { get; }

    public Harness(Action<AuthServiceOptions>? configure = null, bool seedUser = true)
    {
        Options.OpenLdap = new OpenLdapOptions
        {
            Hosts = { FakeLdapWorld.LdapHost }, BaseDn = "dc=lab,dc=test", SearchDn = "cn=search,dc=lab,dc=test", SearchPassword = Secrets.SearchPassword,
        };
        Options.Samba = new SambaOptions
        {
            Hosts = { FakeLdapWorld.AdHost }, WriteDc = FakeLdapWorld.AdHost, Realm = "LAB.TEST", NetbiosDomain = "LAB", BaseDn = "DC=lab,DC=test",
            ManagedOu = AdOu, ResetDn = "CN=svc-reset,CN=Users,DC=lab,DC=test", ResetPassword = Secrets.ResetPassword,
        };
        configure?.Invoke(Options);

        World.OpenLdap.Passwords[Options.OpenLdap.SearchDn] = Secrets.SearchPassword;
        World.Ad.Passwords[Options.Samba.ResetDn] = Secrets.ResetPassword;
        if (seedUser) AddLdapUser("jdoe", Secrets.UserPassword, pwdChangedTime: "20261101090000Z");

        Settings = new SettingsProvider(Options, new ListLogger<SettingsProvider>(Logs));
        var openLdap = new OpenLdapDirectory(Settings, World, new ListLogger<OpenLdapDirectory>(Logs), Time);
        Samba = new SambaDirectory(Settings, World, new ListLogger<SambaDirectory>(Logs));
        Limiter = new RateLimiter(Time);
        Verifier = new LogonVerifier(Settings, openLdap, Samba, Limiter, Events, new ListLogger<LogonVerifier>(Logs), Time);
    }

    public void AddLdapUser(string uid, string password, string? pwdChangedTime, params (string, string)[] extra)
    {
        string dn = $"uid={uid},ou=people,dc=lab,dc=test";
        var attrs = new List<(string, string)>
        {
            ("objectClass", "inetOrgPerson"), ("uid", uid), ("givenName", "Jane"), ("sn", "Doe"), ("displayName", "Jane Doe"),
            ("mail", uid + "@lab.test"), ("employeeNumber", "E-" + uid),
        };
        if (pwdChangedTime is not null) attrs.Add(("pwdChangedTime", pwdChangedTime));
        attrs.AddRange(extra);
        World.OpenLdap.Add(dn, attrs.ToArray());
        World.OpenLdap.Passwords[dn] = password;
    }

    public string AdDn(string sam) => $"CN={sam},{AdOu}";

    public void AddAdUser(string sam, string? marker, string? adPassword, int uac = 512, bool dmsCreated = false)
    {
        var attrs = new List<(string, string)> { ("objectClass", "user"), ("objectCategory", "person"), ("sAMAccountName", sam), ("userAccountControl", uac.ToString()) };
        if (marker is not null) attrs.Add(("adminDescription", marker));
        if (dmsCreated) attrs.Add((SambaDirectory.ProvisionTagAttribute, SambaDirectory.ProvisionTagValue));
        World.Ad.Add(AdDn(sam), attrs.ToArray());
        if (adPassword is not null) World.Ad.Passwords[AdDn(sam)] = adPassword;
    }

    public static VerifyRequest Request(string user = "jdoe", string password = Secrets.UserPassword, string op = "logon", string? newPassword = null, string device = "dev-1") =>
        new() { RequestId = Guid.NewGuid().ToString(), Op = op, Username = user, Password = password, NewPassword = newPassword, DeviceId = device, Computer = "LAB01-PC01" };

    public Task<VerifyResponse> VerifyAsync(VerifyRequest request, string device = "dev-1") =>
        Verifier.VerifyAsync(request, device, TimeSpan.FromSeconds(10), CancellationToken.None);

    public string AllLogs => string.Join("\n", Logs);
}

public sealed class FakeTime : TimeProvider
{
    private DateTimeOffset _now = new(2026, 12, 3, 12, 0, 0, TimeSpan.Zero);
    public override DateTimeOffset GetUtcNow() => _now;
    public void Advance(TimeSpan by) => _now += by;
}
