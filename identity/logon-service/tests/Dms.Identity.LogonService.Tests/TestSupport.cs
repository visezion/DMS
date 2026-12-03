using System.Text;
using Dms.Identity.LogonService;
using Dms.Identity.LogonService.Bridge;
using Dms.Identity.LogonService.Config;
using Dms.Identity.LogonService.Protocol;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.LogonService.Tests;

internal sealed class CapturingLoggerProvider : ILoggerProvider
{
    public List<string> Lines { get; } = [];

    /// <summary>The lines logged at Warning level or above.</summary>
    public List<string> Warnings { get; } = [];

    public ILogger CreateLogger(string categoryName) => new CapturingLogger(this);

    public void Dispose()
    {
    }

    public string All
    {
        get
        {
            lock (Lines)
            {
                return string.Join("\n", Lines);
            }
        }
    }

    private sealed class CapturingLogger(CapturingLoggerProvider owner) : ILogger
    {
        public IDisposable? BeginScope<TState>(TState state) where TState : notnull => null;

        public bool IsEnabled(LogLevel logLevel) => true;

        public void Log<TState>(LogLevel logLevel, EventId eventId, TState state, Exception? exception, Func<TState, Exception?, string> formatter)
        {
            var text = new StringBuilder(formatter(state, exception));
            if (state is IEnumerable<KeyValuePair<string, object?>> pairs)
            {
                foreach (var pair in pairs)
                {
                    text.Append(' ').Append(pair.Key).Append('=').Append(pair.Value);
                }
            }

            if (exception is not null)
            {
                text.Append(' ').Append(exception);
            }

            lock (owner.Lines)
            {
                owner.Lines.Add(text.ToString());
                if (logLevel >= LogLevel.Warning)
                {
                    owner.Warnings.Add(text.ToString());
                }
            }
        }
    }
}

internal static class T
{
    public const string Secret = "Sup3r-S3cret-Pw!";
    public const string NewSecret = "N3w-S3cret-Pw!";

    public static ILoggerFactory Factory(CapturingLoggerProvider provider) => LoggerFactory.Create(b => b.AddProvider(provider).SetMinimumLevel(LogLevel.Trace));

    public static LogonRequest Request(string op = "logon", string user = "jdoe", string password = Secret, string? newPassword = null, string? requestId = null)
    {
        string json = "{\"v\":1,\"op\":\"" + op + "\",\"username\":\"" + user + "\",\"password\":\"" + password + "\""
            + (newPassword is null ? "" : ",\"new_password\":\"" + newPassword + "\"")
            + ",\"request_id\":\"" + (requestId ?? "11111111-2222-3333-4444-555555555555") + "\",\"client\":{\"session_id\":1,\"usage\":\"CPUS_LOGON\"}}";
        return LogonRequest.Parse(Encoding.UTF8.GetBytes(json));
    }

    public static LogonServiceConfig Config(string[]? bridges = null, string policy = "native", int timeoutMs = 4000, string netbios = "DMSLAB", string realm = "DMSLAB.EXAMPLE", int totalMs = 7000)
    {
        string list = string.Join(",", (bridges ?? ["https://bridge1.example/"]).Select(b => "\"" + b + "\""));
        string json = "{\"bridges\":[" + list + "],\"bridge_timeout_ms\":" + timeoutMs + ",\"total_timeout_ms\":" + totalMs
            + ",\"on_bridge_unavailable\":\"" + policy + "\",\"netbios_domain\":\"" + netbios + "\",\"realm\":\"" + realm + "\"}";
        return LogonServiceConfig.Parse(Encoding.UTF8.GetBytes(json));
    }
}

internal sealed class StaticConfig(LogonServiceConfig config) : ILogonConfigProvider
{
    public LogonServiceConfig Current { get; set; } = config;
}

internal sealed class FakeDevice : IDeviceIdentityProvider
{
    public DeviceIdentity? Identity { get; set; } = new(new System.Security.Cryptography.X509Certificates.X509Certificate2(NoCert()),"aaaaaaaa-0000-0000-0000-000000000001");

    public DeviceIdentity? Get() => Identity;

    private static byte[] NoCert()
    {
        using var key = System.Security.Cryptography.ECDsa.Create(System.Security.Cryptography.ECCurve.NamedCurves.nistP256);
        var request = new System.Security.Cryptography.X509Certificates.CertificateRequest("CN=aaaaaaaa-0000-0000-0000-000000000001", key, System.Security.Cryptography.HashAlgorithmName.SHA256);
        using var cert = request.CreateSelfSigned(DateTimeOffset.UtcNow.AddDays(-1), DateTimeOffset.UtcNow.AddDays(1));
        return cert.Export(System.Security.Cryptography.X509Certificates.X509ContentType.Cert);
    }
}

/// <summary>Scripted bridge: per bridge URL, either a reply, a transport failure or a hang until the timeout.</summary>
internal sealed class FakeBridge : IBridgeClient
{
    public Dictionary<string, Func<TimeSpan, CancellationToken, Task<BridgeReply>>> Behaviour { get; } = [];

    public List<string> Calls { get; } = [];

    public char[]? LastPassword { get; private set; }

    public async Task<BridgeReply> VerifyAsync(Uri bridge, BridgeRequest request, TimeSpan timeout, CancellationToken cancellationToken)
    {
        Calls.Add(bridge.Host);
        LastPassword = (char[])request.Logon.Password.Clone();
        return await Behaviour[bridge.Host](timeout, cancellationToken);
    }

    public static Func<TimeSpan, CancellationToken, Task<BridgeReply>> Reply(string status, string? sam = null, string? netbios = null) =>
        (_, _) => Task.FromResult(new BridgeReply(status, sam, netbios, null, 5));

    public static Func<TimeSpan, CancellationToken, Task<BridgeReply>> Fail(string reason) =>
        (_, _) => throw new BridgeTransportException(reason);

    public static Func<TimeSpan, CancellationToken, Task<BridgeReply>> HangUntilTimeout() => async (timeout, ct) =>
    {
        try
        {
            await Task.Delay(timeout, ct);
        }
        catch (OperationCanceledException)
        {
        }

        throw new BridgeTransportException("timeout");
    };
}
