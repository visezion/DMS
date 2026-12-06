using System.IO.Compression;
using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Identity.Logon;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Maintenance;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Dms.Agent.Tests.Protection;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Identity;

/// <summary>One shared log of everything the fakes were asked to do, in order.</summary>
internal sealed class LogonCalls
{
    public List<string> Log { get; } = [];
}

internal sealed class FakeLogonServices(LogonCalls calls) : ILogonServiceControl
{
    public bool Present { get; set; }

    public bool Running { get; set; }

    public int FailStartOnCall { get; set; } = -1;

    public int StartCalls { get; private set; }

    public string? BinaryPath { get; private set; }

    public bool Exists() => Present;

    public bool IsRunning() => Running;

    public Task CreateOrUpdateAsync(string binaryPath, CancellationToken cancellationToken)
    {
        calls.Log.Add("service.create");
        Present = true;
        BinaryPath = binaryPath;
        return Task.CompletedTask;
    }

    public Task StartAsync(CancellationToken cancellationToken)
    {
        calls.Log.Add("service.start");
        StartCalls++;
        if (StartCalls == FailStartOnCall)
        {
            throw new LogonStepException("E_SERVICE_CONTROL", "start failed");
        }

        Running = true;
        return Task.CompletedTask;
    }

    public Task StopAsync(CancellationToken cancellationToken)
    {
        calls.Log.Add("service.stop");
        Running = false;
        return Task.CompletedTask;
    }

    public Task DeleteAsync(CancellationToken cancellationToken)
    {
        calls.Log.Add("service.delete");
        Present = false;
        Running = false;
        return Task.CompletedTask;
    }
}

internal sealed class FakeProviders(LogonCalls calls) : ICredentialProviderRegistry
{
    public Dictionary<string, string> Registered { get; } = new(StringComparer.OrdinalIgnoreCase);

    public bool IsRegistered(string clsid) => Registered.ContainsKey(clsid);

    public string? RegisteredPath(string clsid) => Registered.GetValueOrDefault(clsid);

    public void Register(string clsid, string dllPath)
    {
        calls.Log.Add("provider.register");
        Registered[clsid] = dllPath;
    }

    public void Unregister(string clsid)
    {
        calls.Log.Add("provider.unregister");
        Registered.Remove(clsid);
    }

    public Dictionary<string, string> Filters { get; } = new(StringComparer.OrdinalIgnoreCase);

    public bool IsFilterRegistered(string clsid) => Filters.ContainsKey(clsid);

    public void RegisterFilter(string clsid, string dllPath)
    {
        calls.Log.Add("filter.register");
        Filters[clsid] = dllPath;
    }

    public void UnregisterFilter(string clsid)
    {
        calls.Log.Add("filter.unregister");
        Filters.Remove(clsid);
    }
}

internal sealed class FakeAcl(LogonCalls calls) : ILogonAcl
{
    public void RestrictDirectory(string path) => calls.Log.Add("acl.dir:" + Path.GetFileName(path));

    public void RestrictFile(string path) => calls.Log.Add("acl.file");
}

internal sealed class FakeSignInPolicy(LogonCalls calls) : ILogonSignInPolicy
{
    public int? Value { get; set; }

    public bool FailSet { get; set; }

    public int? GetDontDisplayLastUserName() => Value;

    public void SetDontDisplayLastUserName(int? value)
    {
        calls.Log.Add("policy.set:" + (value?.ToString() ?? "delete"));
        if (FailSet)
        {
            throw new InvalidOperationException("registry write refused");
        }

        Value = value;
    }
}

internal sealed class FakeBridge : IBridgeProbe
{
    public bool Reachable { get; set; } = true;

    public List<Uri> Probed { get; } = [];

    public Task<bool> IsReachableAsync(Uri bridge, TimeSpan timeout, CancellationToken cancellationToken)
    {
        Probed.Add(bridge);
        return Task.FromResult(Reachable);
    }
}

internal sealed class FakeCrashes : ILogonCrashSource
{
    public List<DateTimeOffset> Faults { get; } = [];

    public IReadOnlyList<DateTimeOffset> ReadFaults(DateTimeOffset sinceUtc) => Faults.Where(f => f >= sinceUtc).ToList();
}

/// <summary>Builds a package zip and "downloads" it by writing it to the destination, like the real fetcher would.</summary>
internal sealed class FakeFetcher(LogonCalls calls) : ILogonPackageFetcher
{
    public byte[]? Package { get; set; }

    public DownloadRefusedException? Refuse { get; set; }

    public PackageSignatureState Signature { get; set; } = PackageSignatureState.Verified;

    public Task<ArtifactFetcher.Result> FetchAsync(string url, string destinationPath, string sha256, string fileName, string? signature, CancellationToken cancellationToken)
    {
        calls.Log.Add("fetch");
        if (Refuse is not null)
        {
            throw Refuse;
        }

        Directory.CreateDirectory(Path.GetDirectoryName(destinationPath)!);
        File.WriteAllBytes(destinationPath, Package!);
        return Task.FromResult(new ArtifactFetcher.Result(destinationPath, Convert.ToHexString(SHA256.HashData(Package!)).ToLowerInvariant(), Signature));
    }
}

public sealed class LogonLifecycleTests : IDisposable
{
    private const string Clsid = "{4f1d3c52-9d5a-4a5e-8f1c-0c1f2f3a4b5c}";
    private const string OtherClsid = "{aaaaaaaa-1111-2222-3333-444444444444}";

    private readonly string _root = Path.Combine(Path.GetTempPath(), "dms-logon-tests", Guid.NewGuid().ToString("N"));
    private readonly LogonCalls _calls = new();
    private readonly FakeLogonServices _services;
    private readonly FakeProviders _providers;
    private readonly FakeSignInPolicy _policy;
    private readonly FakeBridge _bridge = new();
    private readonly FakeCrashes _crashes = new();
    private readonly FakeFetcher _fetcher;
    private readonly List<(string Kind, string Detail)> _events = [];
    private readonly LogonPaths _paths;
    private readonly LogonLifecycle _lifecycle;
    private DateTimeOffset _now = new(2026, 12, 3, 10, 0, 0, TimeSpan.Zero);
    private bool _pipe = true;

    public LogonLifecycleTests()
    {
        _services = new FakeLogonServices(_calls);
        _providers = new FakeProviders(_calls);
        _fetcher = new FakeFetcher(_calls);
        _policy = new FakeSignInPolicy(_calls);
        _paths = new LogonPaths(Path.Combine(_root, "pf"), Path.Combine(_root, "pd"), Path.Combine(_root, "pd", "staging"));
        _lifecycle = new LogonLifecycle(_paths, new LogonPlatform
        {
            Services = _services,
            Providers = _providers,
            Acl = new FakeAcl(_calls),
            SignInPolicy = _policy,
            Bridge = _bridge,
            Crashes = _crashes,
            Fetcher = _fetcher,
            PipeExists = _ => _pipe,
            Clock = () => _now,
            Delay = (_, _) => Task.CompletedTask,
        }, (kind, detail) => _events.Add((kind, detail))) { HealthAttempts = 2 };
    }

    public void Dispose()
    {
        try
        {
            Directory.Delete(_root, true);
        }
        catch (IOException)
        {
        }
    }

    // ---- helpers --------------------------------------------------------------------------------

    private static byte[] BuildPackage(string version, string clsid = Clsid, bool tamper = false, string? filterClsid = null)
    {
        var files = new Dictionary<string, byte[]>
        {
            [LogonPaths.ProviderDllName] = Encoding.UTF8.GetBytes("dll-" + version),
            [LogonPaths.ServiceExeName] = Encoding.UTF8.GetBytes("exe-" + version),
        };
        string manifest = JsonSerializer.Serialize(new
        {
            version,
            clsid,
            filter_clsid = filterClsid,
            files = files.Select(f => new { path = f.Key, sha256 = Convert.ToHexString(SHA256.HashData(f.Value)).ToLowerInvariant() }),
        });
        using var stream = new MemoryStream();
        using (var zip = new ZipArchive(stream, ZipArchiveMode.Create, true))
        {
            void Add(string name, byte[] data)
            {
                using Stream s = zip.CreateEntry(name).Open();
                s.Write(data);
            }

            Add(LogonPaths.ManifestName, Encoding.UTF8.GetBytes(manifest));
            foreach (var f in files)
            {
                Add(f.Key, tamper && f.Key == LogonPaths.ServiceExeName ? Encoding.UTF8.GetBytes("evil") : f.Value);
            }
        }

        return stream.ToArray();
    }

    private Task<(string Status, int ExitCode, object? Result)> Install(string version, string clsid = Clsid, bool tamper = false, string? filterClsid = null)
    {
        _fetcher.Package = BuildPackage(version, clsid, tamper, filterClsid);
        return _lifecycle.InstallAsync(version, "https://dms.example/pkg.zip", Convert.ToHexString(SHA256.HashData(_fetcher.Package)), null, null, CancellationToken.None);
    }

    private static Dictionary<string, object?> R((string Status, int ExitCode, object? Result) r) => (Dictionary<string, object?>)r.Result!;

    private static string CertPem()
    {
        using var key = RSA.Create(2048);
        var request = new CertificateRequest("CN=DMS Test CA", key, HashAlgorithmName.SHA256, RSASignaturePadding.Pkcs1);
        using X509Certificate2 cert = request.CreateSelfSigned(DateTimeOffset.UtcNow.AddDays(-1), DateTimeOffset.UtcNow.AddDays(30));
        return cert.ExportCertificatePem();
    }

    private static Dictionary<string, object?> ConfigPayload(Action<Dictionary<string, object?>>? change = null)
    {
        var payload = new Dictionary<string, object?>
        {
            ["bridges"] = new[] { "https://bridge1.example:8443", "https://bridge2.example" },
            ["bridge_ca_pem"] = CertPem(),
            ["bridge_timeout_ms"] = 4000,
            ["on_bridge_unavailable"] = "native",
            ["tile_label"] = "DMS sign-in",
            ["tile_help"] = "Use your school account.",
            ["netbios_domain"] = "DMSLAB",
            ["realm"] = "dmslab.example",
        };
        change?.Invoke(payload);
        return payload;
    }

    private static CommandEnvelopeDto Envelope(string type, Dictionary<string, object?> payload) => new()
    {
        CommandId = Guid.NewGuid().ToString(),
        DeviceId = "dev",
        Type = type,
        Payload = payload.ToDictionary(p => p.Key, p => (object?)JsonSerializer.SerializeToElement(p.Value)),
    };

    private static ProtectionSnapshot Snap(bool frozen, bool maintenance = false) =>
        new(frozen ? EffectiveState.Protected : EffectiveState.Unprotected, ReportSource.Engine, true, true, null, maintenance, frozen, null, false, DateTimeOffset.UtcNow, "0.5.3", null);

    private sealed class FixedProtection(ProtectionSnapshot snapshot) : IProtectionStateSource
    {
        public Task<ProtectionSnapshot> GetSnapshotAsync(TimeSpan maxAge, CancellationToken cancellationToken) => Task.FromResult(snapshot);
    }

    private LogonRuntime Runtime(ProtectionSnapshot? snapshot = null) =>
        new(_lifecycle, snapshot is null ? null : new FixedProtection(snapshot), timerEnabled: false);

    private async Task<(string Status, int ExitCode, object? Result)> Job(LogonRuntime runtime, string type, Dictionary<string, object?> payload) =>
        await runtime.Handlers.Single(h => h.JobType == type).ExecuteAsync(Envelope(type, payload), CancellationToken.None);

    // ---- install --------------------------------------------------------------------------------

    [Fact]
    public async Task Install_runs_in_the_documented_order_and_records_the_state()
    {
        var r = await Install("1.0.0");

        Assert.Equal("success", r.Status);
        // Provider only after the service is healthy; nothing is registered before the files are verified.
        Assert.Equal(["fetch", "service.stop", "service.create", "service.start", "provider.register"], _calls.Log);
        Assert.Equal(Path.Combine(_paths.VersionDirectory("1.0.0"), LogonPaths.ServiceExeName), _services.BinaryPath);
        Assert.Equal(Path.Combine(_paths.VersionDirectory("1.0.0"), LogonPaths.ProviderDllName), _providers.Registered[Clsid]);
        Assert.True(File.Exists(Path.Combine(_paths.VersionDirectory("1.0.0"), LogonPaths.ServiceExeName)));
        Assert.Contains("1.0.0", File.ReadAllText(_paths.CurrentPointer));
        LogonInstallState state = _lifecycle.State.Load();
        Assert.Equal("1.0.0", state.Version);
        Assert.Equal(Clsid, state.Clsid);
        Assert.False(state.CrashUnregistered);
        Assert.False(Directory.Exists(_paths.StagingRoot) && Directory.EnumerateFileSystemEntries(_paths.StagingRoot).Any());
        Assert.Equal("verified", R(r)["signature"]);
    }

    [Fact]
    public async Task The_filter_is_registered_after_the_tile_dropped_by_a_package_without_it_and_removed_first_on_uninstall()
    {
        const string filter = "{e2be36b5-6890-4c18-942e-6a6e58ba606f}";
        var r = await Install("2.0.0", filterClsid: filter);

        Assert.Equal("success", r.Status);
        Assert.Equal(["fetch", "service.stop", "service.create", "service.start", "provider.register", "filter.register"], _calls.Log);
        Assert.Equal(Path.Combine(_paths.VersionDirectory("2.0.0"), LogonPaths.ProviderDllName), _providers.Filters[filter]);
        Assert.Equal(filter, _lifecycle.State.Load().FilterClsid);
        Assert.Equal(true, R(r)["filter_registered"]);

        // A package without the filter takes it out.
        Assert.Equal("success", (await Install("2.0.1")).Status);
        Assert.Empty(_providers.Filters);
        Assert.Null(_lifecycle.State.Load().FilterClsid);

        Assert.Equal("success", (await Install("2.0.2", filterClsid: filter)).Status);
        _calls.Log.Clear();
        Assert.Equal("success", (await _lifecycle.UninstallAsync(false, CancellationToken.None)).Status);
        Assert.Equal("filter.unregister", _calls.Log[0]);
        Assert.Empty(_providers.Filters);
        Assert.Empty(_providers.Registered);
    }

    [Fact]
    public async Task Reinstalling_the_current_version_registers_a_missing_filter_from_the_files_on_disk()
    {
        const string filter = "{e2be36b5-6890-4c18-942e-6a6e58ba606f}";
        Assert.Equal("success", (await Install("2.0.0", filterClsid: filter)).Status);
        // As left by an agent without filter support: files and tile in place, no filter.
        _providers.UnregisterFilter(filter);
        LogonInstallState state = _lifecycle.State.Load();
        state.FilterClsid = null;
        _lifecycle.State.Save(state);
        _calls.Log.Clear();

        var r = await Install("2.0.0", filterClsid: filter);

        Assert.Equal("success", r.Status);
        Assert.Equal(true, R(r)["filter_registered"]);
        Assert.Equal(["filter.register"], _calls.Log); // no download, no service restart, no file replaced
        Assert.Equal(Path.Combine(_paths.VersionDirectory("2.0.0"), LogonPaths.ProviderDllName), _providers.Filters[filter]);
        Assert.Equal(filter, _lifecycle.State.Load().FilterClsid);
        Assert.False(R(await Install("2.0.0", filterClsid: filter)).ContainsKey("filter_registered"));
    }

    [Theory]
    [InlineData("\"not-a-guid\"")]
    [InlineData("12")]
    [InlineData("\"" + Clsid + "\"")]
    public void A_manifest_with_an_invalid_filter_clsid_is_refused(string filterJson)
    {
        string json = $"{{\"version\":\"1.0.0\",\"clsid\":\"{Clsid}\",\"filter_clsid\":{filterJson},\"files\":[{{\"path\":\"{LogonPaths.ProviderDllName}\",\"sha256\":\"{new string('a', 64)}\"}},{{\"path\":\"{LogonPaths.ServiceExeName}\",\"sha256\":\"{new string('b', 64)}\"}}]}}";
        Assert.Equal("E_MANIFEST", Assert.Throws<LogonStepException>(() => IdentityManifest.Parse(json)).Code);
    }

    [Fact]
    public async Task Download_refusal_for_a_hash_mismatch_changes_nothing()
    {
        _fetcher.Refuse = new DownloadRefusedException("E_SHA256_MISMATCH", "sha256 mismatch");
        var r = await _lifecycle.InstallAsync("1.0.0", "https://dms.example/pkg.zip", new string('a', 64), null, null, CancellationToken.None);

        Assert.Equal("failed", r.Status);
        Assert.Equal("E_SHA256_MISMATCH", R(r)["error"]);
        Assert.Equal(["fetch"], _calls.Log);
        Assert.False(Directory.Exists(_paths.InstallRoot));
    }

    [Fact]
    public async Task A_file_that_does_not_match_the_manifest_is_refused_before_the_service_is_touched()
    {
        var r = await Install("1.0.0", tamper: true);

        Assert.Equal("failed", r.Status);
        Assert.Equal("E_FILE_HASH_MISMATCH", R(r)["error"]);
        Assert.Equal(["fetch"], _calls.Log);
        Assert.Empty(_providers.Registered);
    }

    [Fact]
    public async Task A_package_hash_that_differs_from_the_payload_is_refused()
    {
        _fetcher.Package = BuildPackage("1.0.0");
        var r = await _lifecycle.InstallAsync("1.0.0", "https://dms.example/pkg.zip", new string('b', 64), null, null, CancellationToken.None);

        Assert.Equal("E_SHA256_MISMATCH", R(r)["error"]);
        Assert.DoesNotContain("service.stop", _calls.Log);
    }

    [Fact]
    public async Task Upgrade_that_fails_to_start_the_service_rolls_back_to_the_previous_version()
    {
        Assert.Equal("success", (await Install("1.0.0")).Status);
        _calls.Log.Clear();
        _services.FailStartOnCall = 2;

        var r = await Install("2.0.0", OtherClsid);

        Assert.Equal("failed", r.Status);
        Assert.Equal(true, R(r)["rolled_back"]);
        Assert.Equal("1.0.0", R(r)["restored_version"]);
        Assert.Equal(Path.Combine(_paths.VersionDirectory("1.0.0"), LogonPaths.ServiceExeName), _services.BinaryPath);
        Assert.True(_services.Running);
        Assert.False(Directory.Exists(_paths.VersionDirectory("2.0.0")));
        Assert.True(Directory.Exists(_paths.VersionDirectory("1.0.0")));
        Assert.Equal("1.0.0", _lifecycle.State.Load().Version);
        Assert.Contains("1.0.0", File.ReadAllText(_paths.CurrentPointer));
        Assert.False(_providers.IsRegistered(OtherClsid));
        Assert.Equal(Path.Combine(_paths.VersionDirectory("1.0.0"), LogonPaths.ProviderDllName), _providers.Registered[Clsid]);
    }

    [Fact]
    public async Task A_first_install_that_is_unhealthy_is_removed_again()
    {
        _pipe = false;
        var r = await Install("1.0.0");

        Assert.Equal("failed", r.Status);
        Assert.Equal("E_HEALTH", R(r)["error"]);
        Assert.Empty(_providers.Registered);
        Assert.False(_services.Present);
        Assert.False(Directory.Exists(_paths.VersionDirectory("1.0.0")));
        Assert.False(File.Exists(_paths.CurrentPointer));
        Assert.Null(_lifecycle.State.Load().Version);
        Assert.DoesNotContain("provider.register", _calls.Log);
    }

    [Fact]
    public async Task Upgrade_with_the_same_provider_id_keeps_one_registration_and_prunes_old_versions()
    {
        await Install("1.0.0");
        await Install("2.0.0");
        var r = await Install("3.0.0");

        Assert.Equal("success", r.Status);
        Assert.Single(_providers.Registered);
        Assert.Equal(Path.Combine(_paths.VersionDirectory("3.0.0"), LogonPaths.ProviderDllName), _providers.Registered[Clsid]);
        Assert.False(Directory.Exists(_paths.VersionDirectory("1.0.0")));
        Assert.True(Directory.Exists(_paths.VersionDirectory("2.0.0")));
        Assert.Equal("2.0.0", _lifecycle.State.Load().PreviousVersion);
    }

    // ---- configure ------------------------------------------------------------------------------

    [Fact]
    public async Task Configure_writes_the_config_atomically_with_a_restricted_acl()
    {
        var r = await Job(Runtime(), LogonJobTypes.Configure, ConfigPayload());

        Assert.Equal("success", r.Status);
        Assert.Equal(["acl.dir:pd", "acl.file"], _calls.Log);
        using JsonDocument config = JsonDocument.Parse(File.ReadAllText(_paths.ConfigFile));
        Assert.Equal(2, config.RootElement.GetProperty("bridges").GetArrayLength());
        Assert.Equal("https://bridge1.example:8443", config.RootElement.GetProperty("bridges")[0].GetString());
        Assert.Equal(4000, config.RootElement.GetProperty("bridge_timeout_ms").GetInt32());
        Assert.Equal("native", config.RootElement.GetProperty("on_bridge_unavailable").GetString());
        Assert.Empty(Directory.GetFiles(_paths.DataRoot, "*.tmp"));
        Assert.DoesNotContain("BEGIN CERTIFICATE", JsonSerializer.Serialize(r.Result));
    }

    [Fact]
    public async Task Configure_offline_grace_writes_the_new_keys_and_keeps_the_legacy_key_strict_for_older_services()
    {
        var r = await Job(Runtime(), LogonJobTypes.Configure, ConfigPayload(p =>
        {
            p["on_bridge_unavailable"] = "deny";
            p["sign_in_availability"] = "offline_grace";
            p["offline_grace_hours"] = 48;
        }));

        Assert.Equal("success", r.Status);
        using JsonDocument config = JsonDocument.Parse(File.ReadAllText(_paths.ConfigFile));
        Assert.Equal("offline_grace", config.RootElement.GetProperty("sign_in_availability").GetString());
        Assert.Equal(48, config.RootElement.GetProperty("offline_grace_hours").GetInt32());
        Assert.Equal("deny", config.RootElement.GetProperty("on_bridge_unavailable").GetString());
    }

    [Fact]
    public async Task Configure_without_any_availability_key_means_deny()
    {
        var r = await Job(Runtime(), LogonJobTypes.Configure, ConfigPayload(p => p.Remove("on_bridge_unavailable")));

        Assert.Equal("success", r.Status);
        using JsonDocument config = JsonDocument.Parse(File.ReadAllText(_paths.ConfigFile));
        Assert.Equal("deny", config.RootElement.GetProperty("sign_in_availability").GetString());
        Assert.Equal("deny", config.RootElement.GetProperty("on_bridge_unavailable").GetString());
        Assert.Equal(24, config.RootElement.GetProperty("offline_grace_hours").GetInt32());
    }

    [Fact]
    public async Task Configure_with_only_the_legacy_native_key_keeps_native_as_the_explicit_old_behaviour()
    {
        var r = await Job(Runtime(), LogonJobTypes.Configure, ConfigPayload());

        Assert.Equal("success", r.Status);
        using JsonDocument config = JsonDocument.Parse(File.ReadAllText(_paths.ConfigFile));
        Assert.Equal("native", config.RootElement.GetProperty("sign_in_availability").GetString());
    }

    [Theory]
    [InlineData("sign_in_availability", "allow_all")]
    [InlineData("offline_grace_hours", 0)]
    [InlineData("offline_grace_hours", 721)]
    public async Task Configure_refuses_unknown_availability_or_out_of_range_grace_hours(string key, object value)
    {
        var r = await Job(Runtime(), LogonJobTypes.Configure, ConfigPayload(p => p[key] = value));

        Assert.Equal("failed", r.Status);
        Assert.Equal("E_PAYLOAD", R(r)["error"]);
        Assert.False(File.Exists(_paths.ConfigFile));
    }

    [Theory]
    [InlineData(null, false)]
    [InlineData(false, false)]
    [InlineData(true, true)]
    public async Task Configure_writes_university_only_and_defaults_it_to_false(bool? value, bool expected)
    {
        var r = await Job(Runtime(), LogonJobTypes.Configure, ConfigPayload(p =>
        {
            if (value is not null)
            {
                p["university_only"] = value;
            }
        }));

        Assert.Equal("success", r.Status);
        Assert.Equal(expected, R(r)["university_only"]);
        using JsonDocument config = JsonDocument.Parse(File.ReadAllText(_paths.ConfigFile));
        Assert.Equal(expected, config.RootElement.GetProperty("university_only").GetBoolean());
    }

    [Theory]
    [InlineData("yes")]
    [InlineData(1)]
    public async Task Configure_rejects_a_non_boolean_university_only(object value)
    {
        var r = await Job(Runtime(), LogonJobTypes.Configure, ConfigPayload(p => p["university_only"] = value));

        Assert.Equal("failed", r.Status);
        Assert.Equal("E_PAYLOAD", R(r)["error"]);
        Assert.False(File.Exists(_paths.ConfigFile));
    }

    [Theory]
    [InlineData("http_bridge")]
    [InlineData("credentials_in_url")]
    [InlineData("no_bridges")]
    [InlineData("bad_pem")]
    [InlineData("private_key")]
    [InlineData("timeout_low")]
    [InlineData("timeout_high")]
    [InlineData("bad_mode")]
    [InlineData("bad_netbios")]
    public async Task Configure_rejects_invalid_payloads_and_writes_nothing(string defect)
    {
        var payload = ConfigPayload(p =>
        {
            switch (defect)
            {
                case "http_bridge": p["bridges"] = new[] { "http://bridge.example" }; break;
                case "credentials_in_url": p["bridges"] = new[] { "https://user:pw@bridge.example" }; break;
                case "no_bridges": p["bridges"] = Array.Empty<string>(); break;
                case "bad_pem": p["bridge_ca_pem"] = "-----BEGIN CERTIFICATE-----\nnot base64!\n-----END CERTIFICATE-----"; break;
                case "private_key": p["bridge_ca_pem"] = "-----BEGIN PRIVATE KEY-----\nAAAA\n-----END PRIVATE KEY-----"; break;
                case "timeout_low": p["bridge_timeout_ms"] = 10; break;
                case "timeout_high": p["bridge_timeout_ms"] = 600000; break;
                case "bad_mode": p["on_bridge_unavailable"] = "allow_all"; break;
                case "bad_netbios": p["netbios_domain"] = "TOO-LONG-NETBIOS-NAME"; break;
            }
        });

        var r = await Job(Runtime(), LogonJobTypes.Configure, payload);

        Assert.Equal("failed", r.Status);
        Assert.Equal("E_PAYLOAD", R(r)["error"]);
        Assert.False(File.Exists(_paths.ConfigFile));
        Assert.Empty(_calls.Log);
    }

    // ---- uninstall ------------------------------------------------------------------------------

    [Fact]
    public async Task Uninstall_unregisters_the_provider_first_and_keeps_the_config()
    {
        await Install("1.0.0");
        await Job(Runtime(), LogonJobTypes.Configure, ConfigPayload());
        _calls.Log.Clear();

        var r = await Job(Runtime(), LogonJobTypes.Uninstall, new() { ["reason"] = "test" });

        Assert.Equal("success", r.Status);
        Assert.Equal(["provider.unregister", "service.stop", "service.delete"], _calls.Log);
        Assert.Empty(_providers.Registered);
        Assert.False(Directory.Exists(_paths.InstallRoot));
        Assert.True(File.Exists(_paths.ConfigFile));
        Assert.Null(_lifecycle.State.Load().Version);

        await Install("1.0.0");
        await Job(Runtime(), LogonJobTypes.Uninstall, new() { ["reason"] = "test", ["remove_config"] = true });
        Assert.False(File.Exists(_paths.ConfigFile));
    }

    // ---- DontDisplayLastUserName policy (university_only) ---------------------------------------

    private Task<(string Status, int ExitCode, object? Result)> ConfigureUniversityOnly(bool value) =>
        Job(Runtime(), LogonJobTypes.Configure, ConfigPayload(p => p["university_only"] = value));

    [Theory]
    [InlineData(null)]
    [InlineData(0)]
    [InlineData(1)]
    public async Task University_only_sets_the_policy_and_turning_it_off_restores_the_prior_value(int? prior)
    {
        _policy.Value = prior;

        Assert.Equal("success", (await ConfigureUniversityOnly(true)).Status);
        Assert.Equal(1, _policy.Value);
        Assert.True(_lifecycle.State.Load().LastUserPolicyManaged);

        // A second configure with the filter still on must not record "1" as the prior value.
        Assert.Equal("success", (await ConfigureUniversityOnly(true)).Status);
        Assert.Equal(prior, _lifecycle.State.Load().PriorDontDisplayLastUserName);

        Assert.Equal("success", (await ConfigureUniversityOnly(false)).Status);
        Assert.Equal(prior, _policy.Value);
        Assert.False(_lifecycle.State.Load().LastUserPolicyManaged);
    }

    [Fact]
    public async Task Configure_without_university_only_never_touches_a_policy_it_does_not_own()
    {
        _policy.Value = 1;

        await ConfigureUniversityOnly(false);

        Assert.Equal(1, _policy.Value);
        Assert.DoesNotContain(_calls.Log, c => c.StartsWith("policy.", StringComparison.Ordinal));
    }

    [Fact]
    public async Task Uninstall_restores_the_policy_the_agent_changed()
    {
        _policy.Value = 0;
        await Install("1.0.0");
        await ConfigureUniversityOnly(true);

        var r = await Job(Runtime(), LogonJobTypes.Uninstall, new() { ["reason"] = "test" });

        Assert.Equal("success", r.Status);
        Assert.Equal(0, _policy.Value);
    }

    [Fact]
    public async Task Install_keeps_the_remembered_policy_value()
    {
        _policy.Value = 0;
        await Install("1.0.0");
        await ConfigureUniversityOnly(true);

        await Install("2.0.0");

        LogonInstallState state = _lifecycle.State.Load();
        Assert.True(state.LastUserPolicyManaged);
        Assert.Equal(0, state.PriorDontDisplayLastUserName);
    }

    [Fact]
    public async Task A_refused_policy_write_is_reported_and_the_prior_value_is_not_lost()
    {
        _policy.Value = 0;
        _policy.FailSet = true;

        var r = await ConfigureUniversityOnly(true);

        Assert.Equal("failed", r.Status);
        Assert.Equal("E_POLICY_WRITE", R(r)["error"]);
        Assert.Equal(0, _lifecycle.State.Load().PriorDontDisplayLastUserName);
    }

    [Fact]
    public void A_hung_sc_query_times_out_and_counts_as_not_present_and_not_running()
    {
        var control = new ScLogonServiceControl(async (_, _, token) =>
        {
            await Task.Delay(Timeout.InfiniteTimeSpan, token);
            return (0, "RUNNING", string.Empty);
        }, TimeSpan.FromMilliseconds(200));

        var watch = System.Diagnostics.Stopwatch.StartNew();

        Assert.False(control.Exists());
        Assert.False(control.IsRunning());
        Assert.True(watch.Elapsed < TimeSpan.FromSeconds(5), $"took {watch.Elapsed}");
    }

    [Fact]
    public void A_normal_sc_query_still_reports_running()
    {
        var control = new ScLogonServiceControl((_, _, _) => Task.FromResult((0, "STATE : 4  RUNNING", string.Empty)), TimeSpan.FromSeconds(5));

        Assert.True(control.Exists());
        Assert.True(control.IsRunning());
    }

    // ---- status ---------------------------------------------------------------------------------

    [Fact]
    public async Task Status_has_the_contract_shape_and_tolerates_a_missing_status_file()
    {
        var missing = await Job(Runtime(), LogonJobTypes.Status, new());
        var empty = (Dictionary<string, object?>)R(missing)["identity_logon"]!;
        Assert.Equal(false, empty["installed"]);
        Assert.Null(empty["last_result"]);

        await Install("1.0.0");
        await Job(Runtime(), LogonJobTypes.Configure, ConfigPayload());
        File.WriteAllText(_paths.StatusFile, """{"schema":1,"updated_at":"2026-12-03T09:59:00Z","last_result":"ok","last_latency_ms":140}""");

        var r = await Job(Runtime(), LogonJobTypes.Status, new());
        var status = (Dictionary<string, object?>)R(r)["identity_logon"]!;

        foreach (string key in new[] { "installed", "version", "provider_registered", "service_running", "bridge_reachable", "last_result", "last_latency_ms", "crash_unregistered" })
        {
            Assert.True(status.ContainsKey(key), key);
        }

        Assert.Equal(true, status["installed"]);
        Assert.Equal("1.0.0", status["version"]);
        Assert.Equal(true, status["provider_registered"]);
        Assert.Equal(true, status["service_running"]);
        Assert.Equal(true, status["bridge_reachable"]);
        Assert.Equal("ok", status["last_result"]);
        Assert.Equal(140, status["last_latency_ms"]);
        Assert.Equal(false, status["crash_unregistered"]);
        Assert.Equal("https://bridge1.example:8443/", _bridge.Probed.Last().ToString());

        File.WriteAllText(_paths.StatusFile, "not json");
        Assert.Null((await _lifecycle.Status.CollectAsync(false, CancellationToken.None))["last_result"]);
    }

    // ---- crash loop -----------------------------------------------------------------------------

    [Fact]
    public async Task Two_logonui_crashes_after_the_install_unregister_the_provider_and_report_it()
    {
        await Install("1.0.0");
        _services.Running = true;

        _now = _now.AddMinutes(30);
        _crashes.Faults.Add(_now.AddMinutes(-5));
        Assert.False(await _lifecycle.EvaluateCrashLoopAsync(CancellationToken.None));
        Assert.True(_providers.IsRegistered(Clsid));

        _crashes.Faults.Add(_now.AddMinutes(-2));
        Assert.True(await _lifecycle.EvaluateCrashLoopAsync(CancellationToken.None));

        Assert.Empty(_providers.Registered);
        Assert.True(_services.Running); // the service is left alone
        Assert.True(_lifecycle.State.Load().CrashUnregistered);
        Assert.Equal("identity_logon_crash_unregistered", Assert.Single(_events).Kind);
        Assert.Equal(true, (await _lifecycle.Status.CollectAsync(false, CancellationToken.None))["crash_unregistered"]);

        // Once is enough: it does not report again.
        Assert.False(await _lifecycle.EvaluateCrashLoopAsync(CancellationToken.None));
        Assert.Single(_events);
    }

    [Fact]
    public async Task Crashes_from_before_the_install_do_not_count()
    {
        _now = _now.AddHours(-3);
        _crashes.Faults.Add(_now.AddMinutes(1));
        _crashes.Faults.Add(_now.AddMinutes(2));
        _now = _now.AddHours(3);
        await Install("1.0.0");
        _now = _now.AddMinutes(5);

        Assert.False(await _lifecycle.EvaluateCrashLoopAsync(CancellationToken.None));
        Assert.True(_providers.IsRegistered(Clsid));
    }

    [Fact]
    public async Task A_new_successful_install_clears_the_crash_flag()
    {
        await Install("1.0.0");
        _now = _now.AddMinutes(10);
        _crashes.Faults.Add(_now.AddMinutes(-2));
        _crashes.Faults.Add(_now.AddMinutes(-1));
        await _lifecycle.EvaluateCrashLoopAsync(CancellationToken.None);
        Assert.True(_lifecycle.State.Load().CrashUnregistered);

        Assert.Equal("success", (await Install("1.0.1")).Status);
        Assert.False(_lifecycle.State.Load().CrashUnregistered);
        Assert.True(_providers.IsRegistered(Clsid));
    }

    [Fact]
    public async Task The_runtime_tick_does_nothing_when_the_component_was_never_installed()
    {
        await Runtime().Tick();

        Assert.Empty(_calls.Log);
        Assert.Empty(_bridge.Probed);
    }

    // ---- freeze ---------------------------------------------------------------------------------

    [Fact]
    public async Task A_frozen_pc_refuses_install_configure_and_uninstall_but_still_answers_status()
    {
        LogonRuntime frozen = Runtime(Snap(frozen: true));
        _fetcher.Package = BuildPackage("1.0.0");

        foreach ((string type, Dictionary<string, object?> payload) in new (string, Dictionary<string, object?>)[]
        {
            (LogonJobTypes.Install, new() { ["version"] = "1.0.0", ["package_url"] = "https://dms.example/p.zip", ["sha256"] = new string('a', 64) }),
            (LogonJobTypes.Configure, ConfigPayload()),
            (LogonJobTypes.Uninstall, new() { ["reason"] = "x" }),
        })
        {
            var r = await Job(frozen, type, payload);
            Assert.Equal("failed", r.Status);
            Assert.Equal("frozen_session", R(r)["error"]);
            Assert.Contains("maintenance", (string)R(r)["message"]!);
        }

        Assert.Empty(_calls.Log);
        Assert.False(File.Exists(_paths.ConfigFile));
        Assert.Equal("success", (await Job(frozen, LogonJobTypes.Status, new())).Status);

        // Inside a maintenance (thaw) session the same job goes through.
        var thawed = await Job(Runtime(Snap(frozen: true, maintenance: true)), LogonJobTypes.Configure, ConfigPayload());
        Assert.Equal("success", thawed.Status);
    }

    // ---- registration and signed path -----------------------------------------------------------

    [Fact]
    public async Task The_job_processor_registers_the_four_jobs_behind_the_normal_signature_check_and_refuses_them_when_the_signature_is_bypassed()
    {
        using var env = new TestEnv();
        var api = new FakeJobApi();
        var processor = new JobProcessor(api, new JobProcessorOptions
        {
            Runtime = env.Runtime,
            SignatureBypassActive = () => true,
            Maintenance = new MaintenanceOptions { AutoRun = false },
            IdentityLogon = Runtime(),
        });

        foreach (string type in new[] { "identity_logon_install", "identity_logon_configure", "identity_logon_uninstall", "identity_logon_status" })
        {
            Assert.True(processor.Handlers.ContainsKey(type), type);
            Assert.True(LogonJobTypes.IsLogonJob(type));
            Assert.False(processor.Handlers[type] is ISignedCommandJobHandler); // verified by the processor like every other job; no own path
        }

        await processor.ExecuteVerifiedAsync(Envelopes.Signed("identity_logon_status", new { }), CancellationToken.None);

        var posted = Assert.Single(api.Results);
        Assert.Equal("failed", posted.Status);
        Assert.Contains("unauthorized", api.ResultJson().GetRawText());
        Assert.Empty(_calls.Log);
    }

    [Fact]
    public void Manifest_paths_must_stay_inside_the_package()
    {
        Assert.False(IdentityManifest.IsSafeRelativePath(@"..\evil.dll"));
        Assert.False(IdentityManifest.IsSafeRelativePath(@"C:\evil.dll"));
        Assert.False(IdentityManifest.IsSafeRelativePath("a/../../b"));
        Assert.True(IdentityManifest.IsSafeRelativePath("sub/ok.dll"));
    }
}
