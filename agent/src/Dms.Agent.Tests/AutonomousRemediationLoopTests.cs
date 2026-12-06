using System;
using System.IO;
using System.Text.Json;
using System.Threading;
using System.Threading.Tasks;
using Dms.Agent.Core.Runtime;
using Xunit;

namespace Dms.Agent.Tests;

[Collection("EnvironmentSerial")]
public class AutonomousRemediationLoopTests : IDisposable
{
    private readonly string _tempRoot = Path.Combine(Path.GetTempPath(), "dms-remediation-test-" + Guid.NewGuid().ToString("N"));
    private readonly string? _oldProgramData = Environment.GetEnvironmentVariable("ProgramData");
    private readonly string? _oldEnabled = Environment.GetEnvironmentVariable("DMS_AUTONOMOUS_REMEDIATION");
    private readonly string? _oldFile = Environment.GetEnvironmentVariable("DMS_AUTONOMOUS_REMEDIATION_FILE");
    private readonly SignedFixtures _fixtures = new();
    private readonly string _rulesPath;
    private readonly string _marker;

    public AutonomousRemediationLoopTests()
    {
        Directory.CreateDirectory(_tempRoot);
        Environment.SetEnvironmentVariable("ProgramData", _tempRoot);
        Environment.SetEnvironmentVariable("DMS_AUTONOMOUS_REMEDIATION", "true");
        _rulesPath = Path.Combine(_tempRoot, "autonomous-remediation.json");
        Environment.SetEnvironmentVariable("DMS_AUTONOMOUS_REMEDIATION_FILE", _rulesPath);
        _marker = Path.Combine(_tempRoot, "ran.txt");
    }

    public void Dispose()
    {
        Environment.SetEnvironmentVariable("ProgramData", _oldProgramData);
        Environment.SetEnvironmentVariable("DMS_AUTONOMOUS_REMEDIATION", _oldEnabled);
        Environment.SetEnvironmentVariable("DMS_AUTONOMOUS_REMEDIATION_FILE", _oldFile);
        try
        {
            Directory.Delete(_tempRoot, true);
        }
        catch
        {
            // Cleanup best-effort.
        }
    }

    private string RulesPayload()
    {
        return JsonSerializer.Serialize(new
        {
            rules = new object[]
            {
                new { id = "r1", condition = "always", command = "echo ran> \"" + _marker + "\"" },
            },
        });
    }

    [Fact]
    public async Task DisabledByDefaultDoesNothing()
    {
        Environment.SetEnvironmentVariable("DMS_AUTONOMOUS_REMEDIATION", null);
        var result = await new AutonomousRemediationLoop(_fixtures.NewVerifier(), () => _fixtures.DeviceId).RunOnceAsync(CancellationToken.None);
        Assert.Equal(false, result["enabled"]);
    }

    [Fact]
    public async Task RefusesUnsignedLocalRulesFile()
    {
        await File.WriteAllTextAsync(_rulesPath, RulesPayload());

        var result = await new AutonomousRemediationLoop(_fixtures.NewVerifier(), () => _fixtures.DeviceId).RunOnceAsync(CancellationToken.None);

        Assert.Equal("refused_unsigned_or_invalid", result["skipped"]);
        Assert.Equal(0, result["executed"]);
        Assert.False(File.Exists(_marker));
    }

    [Fact]
    public async Task RefusesTamperedSignedRules()
    {
        var command = _fixtures.Sign("autonomous_remediation_rules", RulesPayload());
        SignedStateFile.Write(_rulesPath, command, null);
        string json = (await File.ReadAllTextAsync(_rulesPath)).Replace("echo ran", "echo pwned");
        await File.WriteAllTextAsync(_rulesPath, json);

        var result = await new AutonomousRemediationLoop(_fixtures.NewVerifier(), () => _fixtures.DeviceId).RunOnceAsync(CancellationToken.None);

        Assert.Equal("refused_unsigned_or_invalid", result["skipped"]);
        Assert.False(File.Exists(_marker));
    }

    [Fact]
    public async Task ExecutesValidSignedRules()
    {
        var command = _fixtures.Sign("autonomous_remediation_rules", RulesPayload());
        SignedStateFile.Write(_rulesPath, command, null);

        var result = await new AutonomousRemediationLoop(_fixtures.NewVerifier(), () => _fixtures.DeviceId).RunOnceAsync(CancellationToken.None);

        Assert.Equal(1, result["executed"]);
        Assert.True(File.Exists(_marker));
    }

    [Fact]
    public async Task RefusesSignedRulesForAnotherDevice()
    {
        var command = _fixtures.Sign("autonomous_remediation_rules", RulesPayload());
        SignedStateFile.Write(_rulesPath, command, null);

        var result = await new AutonomousRemediationLoop(_fixtures.NewVerifier(), () => Guid.NewGuid().ToString()).RunOnceAsync(CancellationToken.None);

        Assert.Equal("refused_unsigned_or_invalid", result["skipped"]);
        Assert.False(File.Exists(_marker));
    }
}
