using System.Security.Cryptography;
using System.Text.Json;
using Dms.Agent.Core.Backup;
using Dms.Agent.Core.Protocol;
using Xunit;

namespace Dms.Agent.Tests.Backup;

/// <summary>Records every restic call and answers from a script. restic is never started by the tests.</summary>
internal sealed class FakeRestic : IResticRunner
{
    public List<(string Exe, string[] Args, Dictionary<string, string> Env)> Calls { get; } = [];
    public Func<string[], ResticResult> Respond { get; set; } = _ => new ResticResult(0, string.Empty, string.Empty);

    public Task<ResticResult> RunAsync(string executable, IReadOnlyList<string> arguments, IReadOnlyDictionary<string, string> environment, CancellationToken cancellationToken)
    {
        string[] args = arguments.ToArray();
        Calls.Add((executable, args, new Dictionary<string, string>(environment)));

        return Task.FromResult(Respond(args));
    }
}

public sealed class BackupTests : IDisposable
{
    private const string DeviceId = "0b0d1f4e-5a33-4d0e-9d6c-2a1a11111111";
    private readonly string _dir = Path.Combine(Path.GetTempPath(), "dms-backup-tests-" + Guid.NewGuid().ToString("N"));
    private readonly string _data;
    private readonly string _exe;
    private readonly string _exeSha;
    private readonly FileBackupKeyStore _keys;

    public BackupTests()
    {
        Directory.CreateDirectory(_dir);
        _data = Path.Combine(_dir, "data");
        Directory.CreateDirectory(_data);
        _exe = Path.Combine(_dir, "restic.exe");
        File.WriteAllText(_exe, "pretend restic");
        _exeSha = Convert.ToHexString(SHA256.HashData(File.ReadAllBytes(_exe))).ToLowerInvariant();
        _keys = new FileBackupKeyStore(Path.Combine(_dir, "state"));
    }

    public void Dispose()
    {
        try
        {
            Directory.Delete(_dir, true);
        }
        catch (IOException)
        {
        }
    }

    private static CommandEnvelopeDto Envelope(Dictionary<string, object?> payload) => new()
    {
        CommandId = Guid.NewGuid().ToString(),
        DeviceId = DeviceId,
        Type = "backup_run",
        Payload = payload.ToDictionary(p => p.Key, p => (object?)JsonSerializer.SerializeToElement(p.Value)),
    };

    private Dictionary<string, object?> RunPayload(string action, string? sealedValue = null, Action<Dictionary<string, object?>>? edit = null)
    {
        BackupKeyInfo key = _keys.EnsureKey();
        var p = new Dictionary<string, object?>
        {
            ["action"] = action, ["repository"] = "s3:https://s3.example.org/b/pcs", ["restic_path"] = _exe, ["restic_sha256"] = _exeSha,
            ["paths"] = new[] { _data }, ["excludes"] = new[] { "*.tmp" }, ["keep_last"] = 7, ["key_id"] = key.KeyId,
            ["sealed_credentials"] = sealedValue ?? BackupSealedCredentials.Seal(
                JsonSerializer.Serialize(new { repository_password = "repo-password-0123456789", env = new Dictionary<string, string> { ["AWS_SECRET_ACCESS_KEY"] = "SECRETVALUE123" } }),
                Convert.FromBase64String(key.PublicKeySpkiBase64), key.KeyId, DeviceId),
        };
        edit?.Invoke(p);

        return p;
    }

    private static string Dump(object? o) => JsonSerializer.Serialize(o);

    [Fact]
    public async Task Init_creates_the_key_once_and_returns_only_the_public_half()
    {
        var handler = new BackupRunHandler(_keys, new FakeRestic());
        var (s1, _, r1) = await handler.ExecuteAsync(Envelope(new() { ["action"] = "init" }), CancellationToken.None);
        var (s2, _, r2) = await handler.ExecuteAsync(Envelope(new() { ["action"] = "init" }), CancellationToken.None);

        Assert.Equal("success", s1);
        Assert.Equal(Dump(r1), Dump(r2));
        var d = (Dictionary<string, object?>)r1!;
        Assert.Matches("^[0-9a-f]{16}$", (string)d["key_id"]!);
        Assert.DoesNotContain("PRIVATE", Dump(r1));
        using ECDiffieHellman pub = ECDiffieHellman.Create();
        pub.ImportSubjectPublicKeyInfo(Convert.FromBase64String((string)d["public_key"]!), out _);
        Assert.Equal(256, pub.KeySize);
    }

    [Fact]
    public async Task Run_backs_up_with_the_opened_credentials_in_the_environment_only_and_never_leaks_them()
    {
        var fake = new FakeRestic
        {
            Respond = a => a[0] switch
            {
                "cat" => new ResticResult(0, "{}", string.Empty),
                "backup" => new ResticResult(0, "{\"message_type\":\"status\"}\n{\"message_type\":\"summary\",\"snapshot_id\":\"abcd1234ef\",\"files_new\":5,\"data_added\":1234,\"total_bytes_processed\":9999}\n", string.Empty),
                _ => new ResticResult(0, string.Empty, string.Empty),
            },
        };
        var handler = new BackupRunHandler(_keys, fake);

        var (status, exit, result) = await handler.ExecuteAsync(Envelope(RunPayload("run")), CancellationToken.None);

        Assert.Equal("success", status);
        Assert.Equal(0, exit);
        var d = (Dictionary<string, object?>)result!;
        Assert.Equal("abcd1234ef", d["snapshot_id"]);
        Assert.Equal(5L, d["files_new"]);
        Assert.True((bool)d["retention_ok"]!);
        Assert.DoesNotContain("repo-password", Dump(result));
        var backup = fake.Calls.Single(c => c.Args[0] == "backup");
        Assert.Contains(_data, backup.Args);
        Assert.Contains("--exclude", backup.Args);
        Assert.Equal("repo-password-0123456789", backup.Env["RESTIC_PASSWORD"]);
        Assert.Equal("SECRETVALUE123", backup.Env["AWS_SECRET_ACCESS_KEY"]);
        Assert.DoesNotContain(fake.Calls.SelectMany(c => c.Args), a => a.Contains("repo-password") || a.Contains("SECRETVALUE"));
        Assert.Contains(fake.Calls, c => c.Args[0] == "forget" && c.Args.Contains("--keep-last") && c.Args.Contains("7"));
    }

    [Fact]
    public async Task A_new_repository_is_initialised_and_a_failing_restic_error_is_scrubbed()
    {
        var fake = new FakeRestic
        {
            Respond = a => a[0] switch
            {
                "cat" => new ResticResult(1, string.Empty, "no repo"),
                "init" => new ResticResult(0, string.Empty, string.Empty),
                "backup" => new ResticResult(1, string.Empty, "Fatal: auth failed for key SECRETVALUE123 and repo-password-0123456789"),
                _ => new ResticResult(0, string.Empty, string.Empty),
            },
        };

        var (status, _, result) = await new BackupRunHandler(_keys, fake).ExecuteAsync(Envelope(RunPayload("run")), CancellationToken.None);

        Assert.Equal("failed", status);
        Assert.Contains(fake.Calls, c => c.Args[0] == "init");
        string text = Dump(result);
        Assert.Contains("E_BACKUP", text);
        Assert.DoesNotContain("SECRETVALUE123", text);
        Assert.DoesNotContain("repo-password", text);
    }

    [Fact]
    public async Task A_restic_exe_that_does_not_match_the_policy_hash_is_never_started()
    {
        var fake = new FakeRestic();
        var (status, _, result) = await new BackupRunHandler(_keys, fake).ExecuteAsync(Envelope(RunPayload("run", edit: p => p["restic_sha256"] = new string('a', 64))), CancellationToken.None);
        Assert.Equal("failed", status);
        Assert.Contains("E_RESTIC", Dump(result));
        Assert.Empty(fake.Calls);

        (status, _, result) = await new BackupRunHandler(_keys, fake).ExecuteAsync(Envelope(RunPayload("run", edit: p => p["restic_path"] = Path.Combine(_dir, "evil.exe"))), CancellationToken.None);
        Assert.Equal("failed", status);
        Assert.Empty(fake.Calls);
    }

    [Theory]
    [InlineData(@"C:\Windows\System32")]
    [InlineData(@"C:\Program Files\App")]
    [InlineData(@"C:\ProgramData\DMS\agent")]
    [InlineData(@"C:\")]
    [InlineData(@"relative\dir")]
    [InlineData(@"D:\a\..\Windows")]
    public async Task System_and_dms_folders_are_refused_on_the_pc_whatever_the_server_asked(string path)
    {
        var fake = new FakeRestic();
        var (status, _, result) = await new BackupRunHandler(_keys, fake).ExecuteAsync(Envelope(RunPayload("run", edit: p => p["paths"] = new[] { path })), CancellationToken.None);

        Assert.Equal("failed", status);
        Assert.Contains("E_PATH", Dump(result));
        Assert.Empty(fake.Calls);
    }

    [Fact]
    public async Task Credentials_sealed_for_another_device_or_another_key_are_refused()
    {
        BackupKeyInfo key = _keys.EnsureKey();
        string forOtherDevice = BackupSealedCredentials.Seal("{\"repository_password\":\"repo-password-0123456789\"}", Convert.FromBase64String(key.PublicKeySpkiBase64), key.KeyId, "ffffffff-0000-0000-0000-000000000000");
        using ECDiffieHellman other = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        string forOtherKey = BackupSealedCredentials.Seal("{\"repository_password\":\"repo-password-0123456789\"}", other.ExportSubjectPublicKeyInfo(), key.KeyId, DeviceId);
        var fake = new FakeRestic();

        foreach (string sealedValue in new[] { forOtherDevice, forOtherKey, "v1.bad", "garbage" })
        {
            var (status, _, result) = await new BackupRunHandler(_keys, fake).ExecuteAsync(Envelope(RunPayload("run", sealedValue)), CancellationToken.None);
            Assert.Equal("failed", status);
            Assert.Contains("E_CREDENTIALS", Dump(result));
        }

        Assert.Empty(fake.Calls);
    }

    [Fact]
    public async Task Without_a_key_the_run_asks_for_the_key_exchange()
    {
        var keys = new FileBackupKeyStore(Path.Combine(_dir, "nokey"));
        var p = RunPayload("run");
        var (status, _, result) = await new BackupRunHandler(keys, new FakeRestic()).ExecuteAsync(Envelope(p), CancellationToken.None);
        Assert.Equal("failed", status);
        Assert.Contains("E_NO_KEY", Dump(result));
    }

    [Fact]
    public async Task Snapshots_are_listed_and_a_restore_goes_into_a_new_folder_never_over_the_originals()
    {
        var fake = new FakeRestic
        {
            Respond = a => a[0] == "snapshots"
                ? new ResticResult(0, "[{\"id\":\"abcdef0123456789\",\"short_id\":\"abcdef01\",\"time\":\"2026-12-01T01:00:00Z\",\"hostname\":\"PC1\",\"paths\":[\"D:\\\\Data\"]}]", string.Empty)
                : new ResticResult(0, string.Empty, string.Empty),
        };
        var handler = new BackupRunHandler(_keys, fake, () => new DateTimeOffset(2026, 12, 1, 12, 0, 0, TimeSpan.Zero));

        var (s1, _, snaps) = await handler.ExecuteAsync(Envelope(RunPayload("snapshots")), CancellationToken.None);
        Assert.Equal("success", s1);
        Assert.Contains("abcdef01", Dump(snaps));

        string root = Path.Combine(_dir, "restore");
        Directory.CreateDirectory(root);
        // the guard rejects a system folder only; a temp folder drive path is a normal data location
        var (s2, _, restored) = await handler.ExecuteAsync(Envelope(RunPayload("restore", edit: p => { p["snapshot_id"] = "abcdef01"; p["restore_root"] = root; p["include"] = @"D:\Data\report.docx"; })), CancellationToken.None);
        Assert.Equal("success", s2);
        string target = (string)((Dictionary<string, object?>)restored!)["restored_to"]!;
        Assert.StartsWith(root, target);
        Assert.True(Directory.Exists(target));
        var call = fake.Calls.Last(c => c.Args[0] == "restore");
        Assert.Equal(new[] { "restore", "abcdef01", "--target", target, "--include", @"D:\Data\report.docx" }, call.Args);

        var (s3, _, bad) = await handler.ExecuteAsync(Envelope(RunPayload("restore", edit: p => { p["snapshot_id"] = "x; del *"; p["restore_root"] = root; })), CancellationToken.None);
        Assert.Equal("failed", s3);
        var (s4, _, _) = await handler.ExecuteAsync(Envelope(RunPayload("restore", edit: p => { p["snapshot_id"] = "abcdef01"; p["restore_root"] = @"C:\Windows"; })), CancellationToken.None);
        Assert.Equal("failed", s4);
    }

    [Fact]
    public void Seal_and_open_round_trip_and_bind_the_device()
    {
        BackupKeyInfo key = _keys.EnsureKey();
        string sealedValue = BackupSealedCredentials.Seal("hello", Convert.FromBase64String(key.PublicKeySpkiBase64), key.KeyId, DeviceId);
        using ECDiffieHellman priv = _keys.LoadPrivate()!;
        Assert.Equal("hello", BackupSealedCredentials.Open(sealedValue, priv, DeviceId.ToUpperInvariant()));
        Assert.ThrowsAny<CryptographicException>(() => BackupSealedCredentials.Open(sealedValue, priv, "another-device"));
        Assert.DoesNotContain("hello", sealedValue);
    }

    // Interop with the PHP server (App\Services\Backup\EndpointBackupService::seal). Same device key and ids as EndpointBackupTest.php.
    private const string PhpPrivatePem = "-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgIeBmxIDEt4ugXxdJ\nwGGzqT3gMUvjSMKM7JSNo33iKmChRANCAASRvPMMTuGjlSWHDG17BriarMouNHbG\nmPzR62Uvm/DfIQGzdXznP7Hqkx7xeyCv3swMNPoFXZFNqJJ9oM0LUgE0\n-----END PRIVATE KEY-----\n";
    private const string PhpSpki = "MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEkbzzDE7ho5Ulhwxtewa4mqzKLjR2xpj80etlL5vw3yEBs3V85z+x6pMe8Xsgr97MDDT6BV2RTaiSfaDNC1IBNA==";
    private const string PhpKid = "9675bb649f27a984";
    private const string PhpSealed = "v1.9675bb649f27a984.MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEKGje6kgTnUNhLLZIVlYI5evI7omd2btDork9dQPMGO6Ku9XaTHR3BQYX-J7XogsZ2qbTWxq8g98PcocTdj3SLA.nYPYQzrL8IJybe4o.sCh17Jb92WcDrW8IP2IEVX8spiotKIDuusTJWofvz57tCzNj6VBBX3xVxRgW-B4Q3A.gun5_nDcOxYjRyfV6KwLFA";

    [Fact]
    public void A_blob_sealed_by_the_php_server_opens_here()
    {
        using ECDiffieHellman key = ECDiffieHellman.Create();
        key.ImportFromPem(PhpPrivatePem);
        Assert.Equal("{\"repository_password\":\"Interop-Pass-0123456789\"}", BackupSealedCredentials.Open(PhpSealed, key, DeviceId));
    }

    [Fact]
    public void Blob_sealed_here_for_the_php_key_can_be_dumped_for_the_php_test()
    {
        string sealedValue = BackupSealedCredentials.Seal("{\"repository_password\":\"Interop-Pass-0123456789\"}", Convert.FromBase64String(PhpSpki), PhpKid, DeviceId);
        using ECDiffieHellman key = ECDiffieHellman.Create();
        key.ImportFromPem(PhpPrivatePem);
        Assert.Equal("{\"repository_password\":\"Interop-Pass-0123456789\"}", BackupSealedCredentials.Open(sealedValue, key, DeviceId));
        string? dump = Environment.GetEnvironmentVariable("DMS_BACKUP_VECTOR_OUT");
        if (!string.IsNullOrEmpty(dump))
        {
            File.WriteAllText(dump, sealedValue);
        }
    }

    [Fact]
    public void The_handler_is_registered_under_its_job_type()
    {
        Assert.Contains(BackupHandlers.Create(_dir, null, new FakeRestic()), h => h.JobType == "backup_run");
    }
}
