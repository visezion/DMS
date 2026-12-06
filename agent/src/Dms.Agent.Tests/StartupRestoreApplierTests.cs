using System;
using System.IO;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Xunit;

namespace Dms.Agent.Tests;

[Collection("EnvironmentSerial")]
public class StartupRestoreApplierTests : IDisposable
{
    private readonly string _tempRoot = Path.Combine(Path.GetTempPath(), "dms-startup-restore-test-" + Guid.NewGuid().ToString("N"));
    private readonly string? _oldProgramData = Environment.GetEnvironmentVariable("ProgramData");
    private readonly string? _oldRestoreToggle = Environment.GetEnvironmentVariable("DMS_RESTORE_STARTUP_APPLY");
    private readonly SignedFixtures _fixtures = new();
    private readonly string _restoreRoot;

    public StartupRestoreApplierTests()
    {
        Directory.CreateDirectory(_tempRoot);
        Environment.SetEnvironmentVariable("ProgramData", _tempRoot);
        Environment.SetEnvironmentVariable("DMS_RESTORE_STARTUP_APPLY", "true");
        _restoreRoot = Path.Combine(_tempRoot, "DMS", "Restore");
        Directory.CreateDirectory(_restoreRoot);
    }

    public void Dispose()
    {
        Environment.SetEnvironmentVariable("ProgramData", _oldProgramData);
        Environment.SetEnvironmentVariable("DMS_RESTORE_STARTUP_APPLY", _oldRestoreToggle);
        try
        {
            if (Directory.Exists(_tempRoot))
            {
                Directory.Delete(_tempRoot, true);
            }
        }
        catch
        {
            // Cleanup best-effort.
        }
    }

    private StartupRestoreApplier NewApplier(string? deviceId = null)
    {
        string resolved = deviceId ?? _fixtures.DeviceId;
        return new StartupRestoreApplier(_fixtures.NewVerifier(), () => resolved, hardenAcl: false);
    }

    private static string RestorePayload(string deletePath)
    {
        return JsonSerializer.Serialize(new
        {
            rules = new object[]
            {
                new { type = "reboot_restore_mode", enforce = true, config = new { cleanup_paths = new[] { deletePath } } },
            },
        });
    }

    private static JsonElement RuleConfig(SignedCommandDto command)
    {
        using JsonDocument doc = JsonDocument.Parse(JsonSerializer.Serialize(command.Envelope.Payload));
        return doc.RootElement.GetProperty("rules")[0].GetProperty("config").Clone();
    }

    private string WriteSigned(string fileName, string deletePath, DateTimeOffset? issuedAt = null)
    {
        SignedCommandDto command = _fixtures.Sign("apply_policy", RestorePayload(deletePath), issuedAt);
        string path = Path.Combine(_restoreRoot, fileName);
        SignedStateFile.Write(path, command, RuleConfig(command));
        return path;
    }

    [Fact]
    public async Task AppliesValidSignedPendingManifestAndArchivesOnSuccess()
    {
        string deleteFile = Path.Combine(_tempRoot, "delete-me.txt");
        await File.WriteAllTextAsync(deleteFile, "x");
        string pendingPath = WriteSigned("pending-restore.json", deleteFile);

        var result = await NewApplier().ApplyPendingAsync(CancellationToken.None);

        Assert.True((bool?)result["applied"] ?? false, JsonSerializer.Serialize(result));
        Assert.False(File.Exists(deleteFile));
        Assert.False(File.Exists(pendingPath));
        Assert.True(Directory.Exists(Path.Combine(_restoreRoot, "archive")));
        Assert.True(File.Exists(Path.Combine(_restoreRoot, "last-apply.json")));
    }

    [Fact]
    public async Task AppliesValidSignedPersistentManifestAndKeepsItForNextBoot()
    {
        string deleteFile = Path.Combine(_tempRoot, "delete-me-persistent.txt");
        await File.WriteAllTextAsync(deleteFile, "x");
        string persistentPath = WriteSigned("persistent-restore.json", deleteFile);

        var result = await NewApplier().ApplyPendingAsync(CancellationToken.None);

        Assert.True((bool?)result["applied"] ?? false, JsonSerializer.Serialize(result));
        Assert.False(File.Exists(deleteFile));
        Assert.True(File.Exists(persistentPath));

        using var doc = JsonDocument.Parse(await File.ReadAllTextAsync(Path.Combine(_restoreRoot, "last-apply.json")));
        Assert.Equal("success", doc.RootElement.GetProperty("status").GetString());
        Assert.True(doc.RootElement.GetProperty("runs").GetArrayLength() >= 1);
    }

    [Fact]
    public async Task RefusesUnsignedPlainManifestAndExecutesNothing()
    {
        string victim = Path.Combine(_tempRoot, "victim.txt");
        await File.WriteAllTextAsync(victim, "x");
        string pendingPath = Path.Combine(_restoreRoot, "pending-restore.json");
        await File.WriteAllTextAsync(pendingPath, JsonSerializer.Serialize(new
        {
            schema = "dms.restore-manifest.v1",
            cleanup_paths = new[] { victim },
            steps = new object[] { new { type = "shell", script = "echo pwned > \"" + Path.Combine(_tempRoot, "pwned.txt") + "\"" } },
        }));

        var result = await NewApplier().ApplyPendingAsync(CancellationToken.None);

        Assert.False((bool?)result["applied"] ?? true);
        Assert.Equal("refused", result["status"]);
        Assert.Equal(1, result["refused"]);
        Assert.True(File.Exists(victim));
        Assert.False(File.Exists(Path.Combine(_tempRoot, "pwned.txt")));
        Assert.True(File.Exists(pendingPath));

        using var doc = JsonDocument.Parse(await File.ReadAllTextAsync(Path.Combine(_restoreRoot, "last-apply.json")));
        Assert.Equal("refused", doc.RootElement.GetProperty("status").GetString());
    }

    [Fact]
    public async Task RefusesManifestWhoseRuleConfigWasTamperedWith()
    {
        string signedTarget = Path.Combine(_tempRoot, "signed-target.txt");
        string victim = Path.Combine(_tempRoot, "victim.txt");
        await File.WriteAllTextAsync(signedTarget, "x");
        await File.WriteAllTextAsync(victim, "x");
        string path = WriteSigned("persistent-restore.json", signedTarget);

        // Attacker swaps the stored rule config for a different delete target but keeps the real signature.
        string json = (await File.ReadAllTextAsync(path)).Replace("signed-target.txt", "victim.txt");
        await File.WriteAllTextAsync(path, json);

        var result = await NewApplier().ApplyPendingAsync(CancellationToken.None);

        Assert.Equal("refused", result["status"]);
        Assert.True(File.Exists(victim));
        Assert.True(File.Exists(signedTarget));
    }

    [Fact]
    public async Task RefusesManifestWhoseSignedPayloadWasTamperedWith()
    {
        string signedTarget = Path.Combine(_tempRoot, "signed-target.txt");
        await File.WriteAllTextAsync(signedTarget, "x");
        SignedCommandDto command = _fixtures.Sign("apply_policy", RestorePayload(signedTarget));
        string path = Path.Combine(_restoreRoot, "persistent-restore.json");
        SignedStateFile.Write(path, command, RuleConfig(command));

        // Tamper the signed payload and the stored config consistently; hash and signature must still fail.
        string json = (await File.ReadAllTextAsync(path)).Replace("signed-target.txt", "other-target.txt");
        await File.WriteAllTextAsync(path, json);

        var result = await NewApplier().ApplyPendingAsync(CancellationToken.None);

        Assert.Equal("refused", result["status"]);
        Assert.True(File.Exists(signedTarget));
    }

    [Fact]
    public async Task RefusesManifestBoundToAnotherDevice()
    {
        string target = Path.Combine(_tempRoot, "target.txt");
        await File.WriteAllTextAsync(target, "x");
        WriteSigned("persistent-restore.json", target);

        var result = await NewApplier(deviceId: Guid.NewGuid().ToString()).ApplyPendingAsync(CancellationToken.None);

        Assert.Equal("refused", result["status"]);
        Assert.True(File.Exists(target));
    }

    [Fact]
    public async Task RefusesManifestOlderThanStoredMaxAge()
    {
        string target = Path.Combine(_tempRoot, "target.txt");
        await File.WriteAllTextAsync(target, "x");
        WriteSigned("persistent-restore.json", target, issuedAt: DateTimeOffset.UtcNow.AddDays(-60));

        var result = await NewApplier().ApplyPendingAsync(CancellationToken.None);

        Assert.Equal("refused", result["status"]);
        Assert.True(File.Exists(target));
    }

    [Fact]
    public async Task RefusesWhenNoTrustedKeysAreAvailable()
    {
        string target = Path.Combine(_tempRoot, "target.txt");
        await File.WriteAllTextAsync(target, "x");
        WriteSigned("persistent-restore.json", target);

        var emptyVerifier = new Dms.Agent.Core.Transport.CommandEnvelopeVerifier(new Dms.Agent.Core.Security.ReplayProtector());
        var result = await new StartupRestoreApplier(emptyVerifier, () => _fixtures.DeviceId, hardenAcl: false).ApplyPendingAsync(CancellationToken.None);

        Assert.Equal("refused", result["status"]);
        Assert.True(File.Exists(target));
    }
}
