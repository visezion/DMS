using System.Security.Cryptography;
using System.Text.Json;
using Dms.Agent.Core.Identity;
using Dms.Agent.Core.Patch;
using Dms.Agent.Core.Protection;
using Dms.Freeze.Core.Models;
using Dms.Agent.Core.Protocol;
using Xunit;

namespace Dms.Agent.Tests.Identity;

/// <summary>In-memory stand-in for the Windows account database.</summary>
internal sealed class FakeAccountApi : ILocalAccountApi
{
    public HashSet<string> Users { get; } = new(StringComparer.OrdinalIgnoreCase) { "dmsadmin", "alice", "standing" };
    public HashSet<string> Admins { get; } = new(StringComparer.OrdinalIgnoreCase) { "Administrator", "standing" };
    public Dictionary<string, string> Passwords { get; } = new(StringComparer.OrdinalIgnoreCase);
    public List<string> Calls { get; } = [];
    public bool FailAdd { get; set; }
    public bool FailRemove { get; set; }
    public bool FailSetPassword { get; set; }

    public bool UserExists(string name) => Users.Contains(name);

    public void SetPassword(string name, string password)
    {
        Calls.Add("setpw:" + name);
        if (FailSetPassword)
        {
            throw new AccountApiException("E_ACCESS_DENIED", "denied");
        }

        Passwords[name] = password;
    }

    public string AdministratorsGroupName() => "Administratoren"; // localised on purpose

    public GroupChange AddToGroup(string group, string account)
    {
        Calls.Add($"add:{group}:{account}");
        if (FailAdd)
        {
            throw new AccountApiException("E_ACCESS_DENIED", "denied");
        }

        return Admins.Add(account) ? GroupChange.Changed : GroupChange.NoChange;
    }

    public GroupChange RemoveFromGroup(string group, string account)
    {
        Calls.Add($"remove:{group}:{account}");
        if (FailRemove)
        {
            throw new AccountApiException("E_ACCESS_DENIED", "denied");
        }

        return Admins.Remove(account) ? GroupChange.Changed : GroupChange.NoChange;
    }
}

public sealed class IdentityTests : IDisposable
{
    private readonly string _dir = Path.Combine(Path.GetTempPath(), "dms-identity-" + Guid.NewGuid().ToString("N"));
    private readonly FakeAccountApi _api = new();
    private DateTimeOffset _now = new(2026, 12, 1, 9, 0, 0, TimeSpan.Zero);
    private const string DeviceId = "11111111-2222-3333-4444-555555555555";

    public void Dispose()
    {
        try
        {
            Directory.Delete(_dir, recursive: true);
        }
        catch (IOException)
        {
        }
    }

    private IdentityRuntime Runtime() => new(new IdentityStore(_dir), _api, () => _now, timerEnabled: false); // sweeps are driven by the tests, not a background timer

    private static CommandEnvelopeDto Envelope(string type, Dictionary<string, object?> payload, string? commandId = null) => new()
    {
        CommandId = commandId ?? Guid.NewGuid().ToString(),
        DeviceId = DeviceId,
        Type = type,
        Payload = payload.ToDictionary(p => p.Key, p => (object?)JsonSerializer.SerializeToElement(p.Value)),
    };

    private static (ECDiffieHellman Key, string Spki, string Kid) ServerKey()
    {
        ECDiffieHellman key = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        byte[] spki = key.ExportSubjectPublicKeyInfo();

        return (key, Convert.ToBase64String(spki), Convert.ToHexString(SHA256.HashData(spki)).ToLowerInvariant()[..16]);
    }

    private (string Status, int Exit, Dictionary<string, object?> Result) Run(IdentityRuntime rt, string type, Dictionary<string, object?> payload, string? commandId = null)
    {
        var handler = rt.Handlers.Single(h => h.JobType == type);
        var (status, exit, result) = handler.ExecuteAsync(Envelope(type, payload, commandId), CancellationToken.None).GetAwaiter().GetResult();

        return (status, exit, (Dictionary<string, object?>)result!);
    }

    // ---- sealed secret --------------------------------------------------------------------------

    [Fact]
    public void Sealed_secret_round_trips_and_is_bound_to_device_and_account()
    {
        var (key, spki, kid) = ServerKey();
        string sealedValue = SealedSecret.Seal("p@ss-w0rd", Convert.FromBase64String(spki), kid, DeviceId, "DMSAdmin");

        Assert.StartsWith("v1." + kid + ".", sealedValue);
        Assert.Equal("p@ss-w0rd", SealedSecret.Open(sealedValue, key, DeviceId.ToUpperInvariant(), "dmsadmin"));
        Assert.Throws<AuthenticationTagMismatchException>(() => SealedSecret.Open(sealedValue, key, Guid.NewGuid().ToString(), "dmsadmin"));
        Assert.Throws<AuthenticationTagMismatchException>(() => SealedSecret.Open(sealedValue, key, DeviceId, "other"));
        Assert.NotEqual(sealedValue, SealedSecret.Seal("p@ss-w0rd", Convert.FromBase64String(spki), kid, DeviceId, "DMSAdmin"));

        string[] parts = sealedValue.Split('.');
        parts[4] = new string(parts[4].Reverse().ToArray());
        Assert.ThrowsAny<CryptographicException>(() => SealedSecret.Open(string.Join('.', parts), key, DeviceId, "dmsadmin"));
        Assert.DoesNotContain("p@ss-w0rd", sealedValue);
    }

    [Fact]
    public void Server_key_of_the_wrong_type_is_refused()
    {
        using ECDiffieHellman p384 = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP384);
        Assert.ThrowsAny<CryptographicException>(() => SealedSecret.Seal("x", p384.ExportSubjectPublicKeyInfo(), "abcdef012345", DeviceId, "a"));
    }

    // A blob produced by the server's PHP implementation (App\Services\Identity\LapsCrypto::seal) must open here, and the blob made here
    // (see ToPhpVector) is embedded in the PHP test: both directions of the scheme are pinned.
    private const string PhpPrivatePem = "-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgIeBmxIDEt4ugXxdJ\nwGGzqT3gMUvjSMKM7JSNo33iKmChRANCAASRvPMMTuGjlSWHDG17BriarMouNHbG\nmPzR62Uvm/DfIQGzdXznP7Hqkx7xeyCv3swMNPoFXZFNqJJ9oM0LUgE0\n-----END PRIVATE KEY-----\n";
    private const string PhpSpki = "MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEkbzzDE7ho5Ulhwxtewa4mqzKLjR2xpj80etlL5vw3yEBs3V85z+x6pMe8Xsgr97MDDT6BV2RTaiSfaDNC1IBNA==";
    private const string PhpKid = "9675bb649f27a984";
    private const string PhpSealed = "v1.9675bb649f27a984.MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEeOgkFki6ALP1JMnsRayxbiY7TxdiRi4UcmINved52WQsfCvqqGJ_IR4DyW86FdE-iZYttpqpSXlfDCsPZapCBA.hMDm6POLdSdcuQMN.ZrCWfy0TPrLWOG6914OwXLE.FFGNa2L_mBJjpuSBzqQDUw";

    [Fact]
    public void A_blob_sealed_by_the_php_server_implementation_opens_here()
    {
        using ECDiffieHellman key = ECDiffieHellman.Create();
        key.ImportFromPem(PhpPrivatePem);
        Assert.Equal("Interop-Pass-123!", SealedSecret.Open(PhpSealed, key, DeviceId, "DMSAdmin"));
    }

    [Fact]
    public void Blob_sealed_here_for_the_php_key_can_be_dumped_for_the_php_test()
    {
        string sealedValue = SealedSecret.Seal("Interop-Pass-123!", Convert.FromBase64String(PhpSpki), PhpKid, DeviceId, "DMSAdmin");
        using ECDiffieHellman key = ECDiffieHellman.Create();
        key.ImportFromPem(PhpPrivatePem);
        Assert.Equal("Interop-Pass-123!", SealedSecret.Open(sealedValue, key, DeviceId, "DMSAdmin"));
        string? dump = Environment.GetEnvironmentVariable("DMS_IDENTITY_VECTOR_OUT");
        if (!string.IsNullOrEmpty(dump))
        {
            File.WriteAllText(dump, sealedValue);
        }
    }

    // ---- password generator --------------------------------------------------------------------

    [Theory]
    [InlineData(0, 16)]
    [InlineData(24, 24)]
    [InlineData(500, 64)]
    public void Generated_passwords_have_the_length_and_every_character_class(int asked, int length)
    {
        for (int i = 0; i < 50; i++)
        {
            string p = PasswordGenerator.Generate(asked);
            Assert.Equal(length, p.Length);
            Assert.Contains(p, char.IsLower);
            Assert.Contains(p, char.IsUpper);
            Assert.Contains(p, char.IsDigit);
            Assert.Contains(p, c => "!#$%&*+-=?@^_".Contains(c));
        }

        Assert.NotEqual(PasswordGenerator.Generate(24), PasswordGenerator.Generate(24));
    }

    // ---- rotation --------------------------------------------------------------------------------

    private Dictionary<string, object?> RotatePayload(string spki, string kid, string account = "dmsadmin", int generation = 1) => new()
    {
        ["account"] = account, ["generation"] = generation, ["key_id"] = kid, ["server_public_key"] = spki, ["password_length"] = 24,
    };

    private sealed class FixedProtection(ProtectionSnapshot snapshot) : IProtectionStateSource
    {
        public Task<ProtectionSnapshot> GetSnapshotAsync(TimeSpan maxAge, CancellationToken cancellationToken) => Task.FromResult(snapshot);
    }

    private static ProtectionSnapshot Snap(EffectiveState state, bool maintenance = false) =>
        new(state, ReportSource.Engine, true, true, null, maintenance, state is EffectiveState.Protected, null, false, DateTimeOffset.UtcNow, "0.5.3", null);

    [Fact]
    public void Rotation_is_deferred_on_a_frozen_pc_because_a_restart_would_bring_the_old_password_back()
    {
        var (_, spki, kid) = ServerKey();
        var rt = new IdentityRuntime(new IdentityStore(_dir), _api, () => _now, timerEnabled: false, protection: new FixedProtection(Snap(EffectiveState.Protected)));
        var r = Run(rt, "local_admin_rotate", RotatePayload(spki, kid));

        Assert.Equal("failed", r.Status);
        Assert.Equal(PatchGuard.FrozenSession, r.Result["deferred"]);
        Assert.Equal("state_conflict", r.Result["error_code"]);
        Assert.False(_api.Passwords.ContainsKey("dmsadmin"));

        var thawed = new IdentityRuntime(new IdentityStore(_dir), _api, () => _now, timerEnabled: false, protection: new FixedProtection(Snap(EffectiveState.Protected, maintenance: true)));
        Assert.Equal("success", Run(thawed, "local_admin_rotate", RotatePayload(spki, kid)).Status);
        Assert.True(_api.Passwords.ContainsKey("dmsadmin"));
    }

    [Fact]
    public void Rotation_sets_the_password_and_returns_it_sealed_never_in_clear()
    {
        var (key, spki, kid) = ServerKey();
        var rt = Runtime();
        var r = Run(rt, "local_admin_rotate", RotatePayload(spki, kid, generation: 3));

        Assert.Equal("success", r.Status);
        string password = _api.Passwords["dmsadmin"];
        Assert.Equal(24, password.Length);
        Assert.Equal(3, r.Result["generation"]);
        string sealedValue = (string)r.Result["sealed"]!;
        Assert.Equal(password, SealedSecret.Open(sealedValue, key, DeviceId, "dmsadmin"));
        Assert.DoesNotContain(password, JsonSerializer.Serialize(r.Result));
        Assert.DoesNotContain(password, File.ReadAllText(Path.Combine(_dir, "rotations.json")));
    }

    [Fact]
    public void Repeated_delivery_of_the_same_command_does_not_change_the_password_again()
    {
        var (_, spki, kid) = ServerKey();
        var rt = Runtime();
        var first = Run(rt, "local_admin_rotate", RotatePayload(spki, kid), "cmd-1");
        string password = _api.Passwords["dmsadmin"];
        var again = Run(Runtime(), "local_admin_rotate", RotatePayload(spki, kid), "cmd-1"); // even after a restart

        Assert.Equal(first.Result["sealed"], again.Result["sealed"]);
        Assert.Equal(password, _api.Passwords["dmsadmin"]);
        Assert.Single(_api.Calls, c => c.StartsWith("setpw:"));

        Run(rt, "local_admin_rotate", RotatePayload(spki, kid, generation: 2), "cmd-2");
        Assert.NotEqual(password, _api.Passwords["dmsadmin"]);
    }

    [Fact]
    public void Rotation_refuses_missing_accounts_bad_names_and_unusable_keys_without_touching_anything()
    {
        var (_, spki, kid) = ServerKey();
        var rt = Runtime();
        Assert.Equal("E_ACCOUNT_MISSING", Run(rt, "local_admin_rotate", RotatePayload(spki, kid, "ghost")).Result["error"]);
        Assert.Equal("E_ACCOUNT_FORMAT", Run(rt, "local_admin_rotate", RotatePayload(spki, kid, @"LAB\dmsadmin")).Result["error"]);
        Assert.Equal("E_ACCOUNT_FORMAT", Run(rt, "local_admin_rotate", RotatePayload(spki, kid, "a/b")).Result["error"]);
        Assert.Equal("E_ACCOUNT_FORMAT", Run(rt, "local_admin_rotate", RotatePayload(spki, kid, new string('a', 21))).Result["error"]);
        Assert.Equal("E_SEAL_FAILED", Run(rt, "local_admin_rotate", RotatePayload(Convert.ToBase64String(new byte[] { 1, 2, 3 }), kid)).Result["error"]);
        Assert.Equal("E_PAYLOAD", Run(rt, "local_admin_rotate", new() { ["account"] = "dmsadmin" }).Result["error"]);
        Assert.Equal("E_PAYLOAD", Run(rt, "local_admin_rotate", RotatePayload(spki, "NOT-HEX!")).Result["error"]);
        Assert.Empty(_api.Passwords);
    }

    [Fact]
    public void Rotation_reports_a_windows_failure_and_keeps_no_record()
    {
        var (_, spki, kid) = ServerKey();
        _api.FailSetPassword = true;
        var r = Run(Runtime(), "local_admin_rotate", RotatePayload(spki, kid), "cmd-9");
        Assert.Equal("failed", r.Status);
        Assert.Equal("E_ACCESS_DENIED", r.Result["error"]);
        Assert.False(File.Exists(Path.Combine(_dir, "rotations.json")));
    }

    [Fact]
    public void Only_the_newest_rotation_records_are_kept()
    {
        var (_, spki, kid) = ServerKey();
        var rt = Runtime();
        for (int i = 0; i < LocalAdminRotateHandler.KeepRecords + 5; i++)
        {
            _now = _now.AddMinutes(1);
            Run(rt, "local_admin_rotate", RotatePayload(spki, kid, generation: i + 1), "c" + i);
        }

        Assert.Equal(LocalAdminRotateHandler.KeepRecords, rt.Store.LoadRotations().Count);
    }

    // ---- temporary admin rights -----------------------------------------------------------------

    private static Dictionary<string, object?> GrantPayload(string grantId = "g1", string account = "alice", int minutes = 30) => new() { ["grant_id"] = grantId, ["account"] = account, ["minutes"] = minutes };

    [Fact]
    public void Grant_adds_the_account_to_the_localised_administrators_group_and_persists_the_expiry()
    {
        var rt = Runtime();
        var r = Run(rt, "local_admin_grant", GrantPayload());

        Assert.Equal("success", r.Status);
        Assert.Contains("alice", _api.Admins);
        Assert.Contains("add:Administratoren:alice", _api.Calls);
        var stored = rt.Store.LoadGrants().Single();
        Assert.Equal(_now.AddMinutes(30), stored.ExpiresAt);
        Assert.Equal("active", stored.Status);
        Assert.Equal(_now.AddMinutes(30).ToString("O"), r.Result["expires_at"]);
        rt.Dispose();
    }

    [Fact]
    public void Expiry_is_enforced_by_the_agent_even_after_a_restart_and_without_the_server()
    {
        var rt = Runtime();
        Run(rt, "local_admin_grant", GrantPayload(minutes: 30));
        rt.Dispose();

        _now = _now.AddMinutes(29);
        Assert.Equal(0, Runtime().SweepExpired());
        Assert.Contains("alice", _api.Admins);

        _now = _now.AddMinutes(2);       // "the computer was off, then restarted": a brand new runtime reads the file
        var restarted = Runtime();
        Assert.Equal(1, restarted.SweepExpired());
        Assert.DoesNotContain("alice", _api.Admins);
        Assert.Equal("expired", restarted.Store.LoadGrants().Single().Status);
        Assert.Equal(0, restarted.SweepExpired()); // nothing left to do
    }

    [Fact]
    public void A_failed_removal_is_retried_until_it_works()
    {
        var rt = Runtime();
        Run(rt, "local_admin_grant", GrantPayload(minutes: 5));
        _now = _now.AddMinutes(6);
        _api.FailRemove = true;
        Assert.Equal(0, rt.SweepExpired());
        Assert.Contains("alice", _api.Admins);
        var g = rt.Store.LoadGrants().Single();
        Assert.Equal("active", g.Status);
        Assert.Equal(1, g.RemovalAttempts);

        _api.FailRemove = false;
        Assert.Equal(1, rt.SweepExpired());
        Assert.DoesNotContain("alice", _api.Admins);
    }

    [Fact]
    public void Early_revoke_removes_the_right_and_a_second_revoke_is_harmless()
    {
        var rt = Runtime();
        Run(rt, "local_admin_grant", GrantPayload());
        var r = Run(rt, "local_admin_revoke", new() { ["grant_id"] = "g1" });
        Assert.Equal("success", r.Status);
        Assert.Equal("revoked", r.Result["status"]);
        Assert.DoesNotContain("alice", _api.Admins);

        var again = Run(rt, "local_admin_revoke", new() { ["grant_id"] = "g1" });
        Assert.Equal("success", again.Status);
        Assert.Equal("not_active", again.Result["status"]);
        Assert.Equal("not_active", Run(rt, "local_admin_revoke", new() { ["grant_id"] = "never-seen" }).Result["status"]);
    }

    [Fact]
    public void Revoke_never_demotes_a_standing_administrator_and_grant_refuses_one()
    {
        var rt = Runtime();
        var r = Run(rt, "local_admin_grant", GrantPayload("g2", "standing"));
        Assert.Equal("E_ALREADY_ADMIN", r.Result["error"]);
        Assert.Empty(rt.Store.LoadGrants());

        var revoke = Run(rt, "local_admin_revoke", new() { ["grant_id"] = "g2", ["account"] = "standing" });
        Assert.Equal("not_active", revoke.Result["status"]);
        Assert.Contains("standing", _api.Admins);
    }

    [Fact]
    public void Grant_is_idempotent_for_a_repeated_delivery_and_refuses_ended_ones()
    {
        var rt = Runtime();
        var first = Run(rt, "local_admin_grant", GrantPayload());
        _now = _now.AddMinutes(10);
        var again = Run(rt, "local_admin_grant", GrantPayload());
        Assert.Equal(first.Result["expires_at"], again.Result["expires_at"]); // the clock did not restart
        Assert.Single(_api.Calls, c => c.StartsWith("add:"));

        _now = _now.AddMinutes(60);
        rt.SweepExpired();
        Assert.Equal("E_GRANT_ENDED", Run(rt, "local_admin_grant", GrantPayload()).Result["error"]);
    }

    [Theory]
    [InlineData("Administrator")]
    [InlineData("SYSTEM")]
    [InlineData(@"LAB\Guest")]
    public void Built_in_accounts_cannot_be_granted(string account)
        => Assert.Equal("E_ACCOUNT_REFUSED", Run(Runtime(), "local_admin_grant", GrantPayload(account: account)).Result["error"]);

    [Theory]
    [InlineData("alice@example.org", "E_ACCOUNT_FORMAT")]
    [InlineData("a/b", "E_ACCOUNT_FORMAT")]
    [InlineData("ghost", "E_NO_SUCH_ACCOUNT")]
    public void Grant_validates_the_account(string account, string error)
        => Assert.Equal(error, Run(Runtime(), "local_admin_grant", GrantPayload(account: account)).Result["error"]);

    [Theory]
    [InlineData(4)]
    [InlineData(1441)]
    [InlineData(0)]
    public void Grant_validates_the_duration(int minutes)
        => Assert.Equal("E_PAYLOAD", Run(Runtime(), "local_admin_grant", GrantPayload(minutes: minutes)).Result["error"]);

    [Fact]
    public void Domain_accounts_are_accepted_without_a_local_existence_check_and_a_windows_failure_leaves_no_grant()
    {
        var rt = Runtime();
        Assert.Equal("success", Run(rt, "local_admin_grant", GrantPayload("g5", @"LAB\bob")).Status);
        Assert.Contains(@"LAB\bob", _api.Admins);

        _api.FailAdd = true;
        var r = Run(rt, "local_admin_grant", GrantPayload("g6", "alice"));
        Assert.Equal("failed", r.Status);
        Assert.DoesNotContain(rt.Store.LoadGrants(), g => g.GrantId == "g6"); // nothing for the sweep to "undo"
        rt.Dispose();
    }

    [Fact]
    public void Handlers_have_the_job_types_the_server_sends()
    {
        var types = Runtime().Handlers.Select(h => h.JobType).ToArray();
        Assert.True(types.SequenceEqual(new[] { "local_admin_rotate", "local_admin_grant", "local_admin_revoke" }));
    }

    [Fact]
    public void A_corrupt_state_file_is_set_aside_not_fatal()
    {
        Directory.CreateDirectory(_dir);
        File.WriteAllText(Path.Combine(_dir, "grants.json"), "{ not json");
        var rt = Runtime();
        Assert.Equal(0, rt.SweepExpired());
        Assert.Single(Directory.GetFiles(_dir, "grants.json.corrupt-*"));
    }
}
