using System.Diagnostics;
using System.Net;
using System.Net.Http.Json;
using System.Security.Authentication;
using System.Security.Cryptography.X509Certificates;

// Load test for POST /v1/logon/verify. Fires N requests with a given number in flight at once and prints latency percentiles.
// It contains no credentials: certificates, user names and the password are supplied on the command line / environment.

var options = LoadTestOptions.Parse(args);
if (options is null)
{
    Console.WriteLine(LoadTestOptions.Usage);
    return 2;
}

X509Certificate2? serverCa = options.CaPath is null ? null : X509Certificate2.CreateFromPem(File.ReadAllText(options.CaPath));
var clients = options.Certificates.Select(c => CreateClient(options, c, serverCa)).ToList();
string[] users = options.UsersFile is null ? new[] { options.User } : File.ReadAllLines(options.UsersFile).Where(l => !string.IsNullOrWhiteSpace(l)).Select(l => l.Trim()).ToArray();
string password = Environment.GetEnvironmentVariable(options.PasswordVariable) ?? "";
if (password.Length == 0)
{
    Console.Error.WriteLine($"Set the password in the environment variable {options.PasswordVariable} first (it is never taken from the command line).");
    return 2;
}

Console.WriteLine($"Target {options.Url}: {options.Requests} requests, {options.Concurrency} concurrent, {clients.Count} client certificate(s), {users.Length} user name(s).");

var latencies = new double[options.Requests];
var statuses = new System.Collections.Concurrent.ConcurrentDictionary<string, int>();
int next = -1;
var wall = Stopwatch.StartNew();

var workers = Enumerable.Range(0, options.Concurrency).Select(_ => Task.Run(async () =>
{
    while (true)
    {
        int i = Interlocked.Increment(ref next);
        if (i >= options.Requests)
        {
            return;
        }

        var client = clients[i % clients.Count];
        var body = new
        {
            request_id = Guid.NewGuid().ToString(),
            op = "logon",
            username = users[i % users.Length],
            password,
            device_id = options.DeviceIds[i % clients.Count],
            computer = "LOADTEST",
        };

        var sw = Stopwatch.StartNew();
        string key;
        try
        {
            using var response = await client.PostAsJsonAsync("/v1/logon/verify", body);
            var json = await response.Content.ReadFromJsonAsync<Dictionary<string, object?>>();
            key = $"HTTP {(int)response.StatusCode} {(json is not null && json.TryGetValue("status", out var s) ? s : "-")}";
        }
        catch (Exception ex)
        {
            key = "error " + ex.GetType().Name;
        }

        latencies[i] = sw.Elapsed.TotalMilliseconds;
        statuses.AddOrUpdate(key, 1, (_, n) => n + 1);
    }
})).ToArray();

await Task.WhenAll(workers);
wall.Stop();

Array.Sort(latencies);
double Percentile(double p) => latencies[Math.Min(latencies.Length - 1, (int)Math.Ceiling(p / 100.0 * latencies.Length) - 1)];
Console.WriteLine();
Console.WriteLine($"Total time   {wall.Elapsed.TotalSeconds:F1} s  ({options.Requests / wall.Elapsed.TotalSeconds:F0} requests/s)");
Console.WriteLine($"Latency ms   p50 {Percentile(50):F0}   p95 {Percentile(95):F0}   p99 {Percentile(99):F0}   max {latencies[^1]:F0}");
Console.WriteLine("Results:");
foreach (var (key, count) in statuses.OrderByDescending(kv => kv.Value))
{
    Console.WriteLine($"  {count,7}  {key}");
}

Console.WriteLine();
Console.WriteLine("Note: 'denied' with rate_limited means the service's per-user or per-device limit was hit; raise the limits for the test or use more users and certificates.");
return statuses.Keys.Any(k => k.StartsWith("error")) ? 1 : 0;

static HttpClient CreateClient(LoadTestOptions options, X509Certificate2 certificate, X509Certificate2? serverCa)
{
    var handler = new SocketsHttpHandler
    {
        MaxConnectionsPerServer = Math.Max(1, options.Concurrency / Math.Max(1, options.Certificates.Count)),
        SslOptions =
        {
            ClientCertificates = new X509CertificateCollection { certificate },
            EnabledSslProtocols = SslProtocols.Tls12 | SslProtocols.Tls13,
        },
    };

    if (serverCa is not null)
    {
        // Trust only the given CA for the server certificate (the DMS internal CA).
        handler.SslOptions.RemoteCertificateValidationCallback = (_, cert, _, errors) =>
        {
            if (cert is null)
            {
                return false;
            }

            using var chain = new X509Chain();
            chain.ChainPolicy.TrustMode = X509ChainTrustMode.CustomRootTrust;
            chain.ChainPolicy.CustomTrustStore.Add(serverCa);
            chain.ChainPolicy.RevocationMode = X509RevocationMode.NoCheck;
            return chain.Build(new X509Certificate2(cert))
                   && (errors & System.Net.Security.SslPolicyErrors.RemoteCertificateNameMismatch) == 0;
        };
    }

    return new HttpClient(handler) { BaseAddress = new Uri(options.Url), Timeout = TimeSpan.FromSeconds(30) };
}

internal sealed class LoadTestOptions
{
    public const string Usage = """
        Dms.Identity.AuthService.LoadTest --url https://dms-server:9443 --cert device1.pfx [--cert device2.pfx ...]
            [--cert-password-var VAR] [--ca dms-ca.pem] [--user NAME | --users-file users.txt]
            [--password-var VAR] [--requests 5000] [--concurrency 1000] [--device-id ID ...]

          --cert           PFX file with a device client certificate (repeat for several devices; requests rotate over them)
          --cert-password-var  environment variable holding the PFX password (default DMS_LOADTEST_CERT_PASSWORD; empty if unset)
          --ca             PEM of the CA that signed the service's server certificate (otherwise the system trust store is used)
          --user / --users-file  user name, or a text file with one user name per line (no passwords)
          --password-var   environment variable holding the test users' password (default DMS_LOADTEST_PASSWORD)
          --device-id      device id for each --cert, in order (default: taken from the certificate subject CN)
        """;

    public string Url { get; private set; } = "";
    public List<X509Certificate2> Certificates { get; } = new();
    public List<string> DeviceIds { get; } = new();
    public string? CaPath { get; private set; }
    public string User { get; private set; } = "loadtest";
    public string? UsersFile { get; private set; }
    public string PasswordVariable { get; private set; } = "DMS_LOADTEST_PASSWORD";
    public int Requests { get; private set; } = 5000;
    public int Concurrency { get; private set; } = 1000;

    public static LoadTestOptions? Parse(string[] args)
    {
        var o = new LoadTestOptions();
        var certPaths = new List<string>();
        var explicitIds = new List<string>();
        string certPasswordVar = "DMS_LOADTEST_CERT_PASSWORD";

        for (int i = 0; i < args.Length; i++)
        {
            string a = args[i];
            string? Value() => i + 1 < args.Length ? args[++i] : null;
            switch (a)
            {
                case "--url": o.Url = Value() ?? ""; break;
                case "--cert": certPaths.Add(Value() ?? ""); break;
                case "--cert-password-var": certPasswordVar = Value() ?? certPasswordVar; break;
                case "--ca": o.CaPath = Value(); break;
                case "--user": o.User = Value() ?? o.User; break;
                case "--users-file": o.UsersFile = Value(); break;
                case "--password-var": o.PasswordVariable = Value() ?? o.PasswordVariable; break;
                case "--requests": o.Requests = int.TryParse(Value(), out int r) ? r : o.Requests; break;
                case "--concurrency": o.Concurrency = int.TryParse(Value(), out int c) ? c : o.Concurrency; break;
                case "--device-id": explicitIds.Add(Value() ?? ""); break;
                default: return null;
            }
        }

        if (o.Url.Length == 0 || certPaths.Count == 0 || o.Requests < 1 || o.Concurrency < 1)
        {
            return null;
        }

        string? certPassword = Environment.GetEnvironmentVariable(certPasswordVar);
        foreach (string path in certPaths)
        {
            var cert = new X509Certificate2(path, string.IsNullOrEmpty(certPassword) ? null : certPassword);
            o.Certificates.Add(cert);
            o.DeviceIds.Add(explicitIds.Count > o.DeviceIds.Count ? explicitIds[o.DeviceIds.Count] : cert.GetNameInfo(X509NameType.SimpleName, false));
        }

        return o;
    }
}
