using System.Text.Json;
using System.Text.Json.Nodes;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Maintenance;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Dms.Freeze.Client;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Exclusions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Xunit;
using AgentErrors = Dms.Agent.Core.Protocol.ErrorCodes;
using FreezeErrors = Dms.Freeze.Core.ErrorCodes;

namespace Dms.Agent.Tests.Protection;

public class UwfSupportTests
{
    [Theory]
    [InlineData("Enterprise", true)]
    [InlineData("EnterpriseN", true)]
    [InlineData("Education", true)]
    [InlineData("EducationN", true)]
    [InlineData("IoTEnterprise", true)]
    [InlineData("IoTEnterpriseS", true)]
    [InlineData("EnterpriseS", true)]
    [InlineData("EnterpriseSN", true)]
    [InlineData("enterprise", true)] // the registry value's case is not significant
    [InlineData(" Enterprise ", true)]
    [InlineData("Professional", false)]
    [InlineData("Core", false)]
    [InlineData("ProfessionalEducation", false)] // a substring match on "Education" would wrongly accept it
    [InlineData("ProfessionalWorkstation", false)]
    [InlineData("EnterpriseEval", false)]
    [InlineData("ServerStandard", false)]
    [InlineData("Enterprise2", false)]
    [InlineData("", false)]
    [InlineData(null, false)]
    public void TheEditionDecides_ByExactMatch_NotByTheFactThatItIsWindows(string? editionId, bool supported)
    {
        Assert.Equal(supported, UwfSupport.IsSupported(editionId, isWindows: true));
        Assert.False(UwfSupport.IsSupported(editionId, isWindows: false)); // never on another OS
    }

    [Fact]
    public void ThisMachine_IsWindows10Pro_SoUwfIsNotSupported_WhichTheOldCheckGotWrong()
    {
        // The old code said "supported" for every Windows machine. Whatever this machine is, the answer must follow its real EditionID.
        string? edition = UwfSupport.ReadEditionId();
        Dictionary<string, object?> diagnostics = UwfSupport.NewDiagnostics(edition, isWindows: true);

        Assert.Equal(UwfEditionPolicy_IsSupported(edition), diagnostics["uwf_supported"]);
        if (string.Equals(edition, "Professional", StringComparison.OrdinalIgnoreCase))
        {
            Assert.Equal(false, diagnostics["uwf_supported"]);
        }
    }

    private static bool UwfEditionPolicy_IsSupported(string? edition) => Dms.Freeze.Core.Providers.Uwf.UwfEditionPolicy.IsSupported(edition);

    [Fact]
    public void TheDiagnosticsSeed_KeepsEveryLegacyKey_AndAddsTheEditionThatDecided()
    {
        Dictionary<string, object?> pro = UwfSupport.NewDiagnostics("Professional", isWindows: true);
        Dictionary<string, object?> enterprise = UwfSupport.NewDiagnostics("Enterprise", isWindows: true);

        foreach (string key in new[]
        {
            "uwf_supported", "uwf_feature_enabled", "uwf_tool_available", "uwf_filter_enabled", "uwf_filter_next_enabled",
            "uwf_volume_c_protected", "uwf_volume_c_next_protected",
        })
        {
            Assert.True(pro.ContainsKey(key), key);
            Assert.True(enterprise.ContainsKey(key), key);
        }

        Assert.Equal(false, pro["uwf_supported"]);
        Assert.Equal(true, enterprise["uwf_supported"]);
        Assert.Equal("Professional", pro["uwf_edition_id"]);
        Assert.Equal(false, pro["uwf_feature_enabled"]);
        Assert.Null(pro["uwf_filter_enabled"]);
    }
}

// These tests point the process-wide ProgramData variable at a temp folder, like the other environment tests: they must not run beside them.
[Collection("EnvironmentSerial")]
public class RebootRestoreProfileAliasTests
{
    [Theory]
    [InlineData("lab_fast", "lab_fast")]
    [InlineData("school_fast", "school_fast")]
    [InlineData("full_restore_fast", "full_restore_fast")]
    [InlineData("unknown_profile", "unknown_profile")]
    public void ProfileNames_AreCanonicalised(string name, string canonical)
    {
        Assert.Equal(canonical, RebootRestoreProfiles.Canonicalize(name));
    }

    [Fact]
    public void TheLegacyName_IsAnAliasOfTheNeutralName()
    {
        Assert.Equal("full_restore_fast", RebootRestoreProfiles.Canonicalize(RebootRestoreProfiles.LegacyFullRestoreAlias));
        Assert.Equal("full_restore_fast", RebootRestoreProfiles.Canonicalize(RebootRestoreProfiles.LegacyFullRestoreAlias.ToUpperInvariant()));
        Assert.True(RebootRestoreProfiles.IsSupported(RebootRestoreProfiles.Canonicalize(RebootRestoreProfiles.LegacyFullRestoreAlias)));
        Assert.False(RebootRestoreProfiles.IsSupported("not_a_profile"));
        // The wire value of the alias is what stored policies contain: pin it.
        Assert.Equal("deepfreeze_fast", RebootRestoreProfiles.LegacyFullRestoreAlias);
        Assert.DoesNotContain("deep", RebootRestoreProfiles.FullRestoreFast);
    }

    [Theory]
    [InlineData("full_restore_fast")]
    [InlineData(RebootRestoreProfiles.LegacyFullRestoreAlias)] // the legacy alias, as an existing policy would carry it
    public async Task BothNames_GenerateTheSameRestoreManifest(string profile)
    {
        string root = Path.Combine(Path.GetTempPath(), "dms-profile-tests", Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(root);
        string? oldProgramData = Environment.GetEnvironmentVariable("ProgramData");
        Environment.SetEnvironmentVariable("ProgramData", root);
        try
        {
            var handler = new PolicyApplyHandler();
            var envelope = Envelopes.Make("apply_policy", new
            {
                rules = new object[]
                {
                    new
                    {
                        type = "reboot_restore_mode",
                        config = new { enabled = true, persistent = true, profile, clean_downloads = true, clean_user_temp = true, clean_windows_temp = true, clean_dms_staging = true, reboot_now = false },
                        enforce = true,
                    },
                },
            });

            // The persistent manifest is only stored together with the server-signed command that carried it (SignedStateFile).
            Dms.Agent.Core.Security.SignedCommandContext.Current = new SignedCommandDto { Envelope = envelope, Signature = new SignatureDto { Kid = "test", Alg = "Ed25519", Sig = "AAAA" } };
            (string status, int exit, object? result) = await handler.ExecuteAsync(envelope, CancellationToken.None);
            Dms.Agent.Core.Security.SignedCommandContext.Current = null;

            Assert.True(status == "success", JsonSerializer.Serialize(result));
            Assert.Equal(0, exit);
            string manifestPath = Path.Combine(root, "DMS", "Restore", "persistent-restore.json");
            using JsonDocument stored = JsonDocument.Parse(await File.ReadAllTextAsync(manifestPath));
            Assert.Equal(profile, stored.RootElement.GetProperty("rule_config").GetProperty("profile").GetString());
            // At boot the manifest is re-derived from that config.
            JsonObject manifest = PolicyApplyHandler.BuildRestoreManifest(stored.RootElement.GetProperty("rule_config"), root);
            Assert.Equal("full_restore_fast", manifest["generated_from_profile"]!.GetValue<string>());
            Assert.True(manifest["steps"]!.AsArray().Count > 0);
        }
        finally
        {
            Environment.SetEnvironmentVariable("ProgramData", oldProgramData);
            try
            {
                Directory.Delete(root, recursive: true);
            }
            catch
            {
                // Best effort.
            }
        }
    }

    [Fact]
    public async Task AnUnknownProfileWithoutActions_IsStillRejected()
    {
        string root = Path.Combine(Path.GetTempPath(), "dms-profile-tests", Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(root);
        string? oldProgramData = Environment.GetEnvironmentVariable("ProgramData");
        Environment.SetEnvironmentVariable("ProgramData", root);
        try
        {
            var handler = new PolicyApplyHandler();
            var envelope = Envelopes.Make("apply_policy", new
            {
                rules = new object[] { new { type = "reboot_restore_mode", config = new { enabled = true, persistent = true, profile = "nonsense" }, enforce = true } },
            });

            (string status, _, _) = await handler.ExecuteAsync(envelope, CancellationToken.None);

            Assert.Equal("non_compliant", status);
        }
        finally
        {
            Environment.SetEnvironmentVariable("ProgramData", oldProgramData);
            try
            {
                Directory.Delete(root, recursive: true);
            }
            catch
            {
                // Best effort.
            }
        }
    }
}

public class CommandEnvelopeVerifierProtectionTests
{
    private static CommandEnvelopeVerifier Verifier(TestSigner signer)
    {
        var verifier = new CommandEnvelopeVerifier(new ReplayProtector());
        verifier.UpdateKeys([signer.KeysetKey]);
        return verifier;
    }

    [Fact]
    public void VerifySignatureOnly_AcceptsAValidSignature_EvenForAnExpiredEnvelope_AndRepeatedly()
    {
        var signer = new TestSigner();
        CommandEnvelopeDto envelope = Envelopes.Make("protection_maintenance", new { maintenance_id = Guid.NewGuid().ToString() });
        SignedCommandDto old = signer.Sign(new CommandEnvelopeDto
        {
            Schema = envelope.Schema, CommandId = envelope.CommandId, DeviceId = envelope.DeviceId, Sequence = 5, Nonce = envelope.Nonce,
            IssuedAt = DateTimeOffset.UtcNow.AddDays(-3), ExpiresAt = DateTimeOffset.UtcNow.AddDays(-2), Type = envelope.Type, Payload = envelope.Payload,
        });
        CommandEnvelopeVerifier verifier = Verifier(signer);

        verifier.VerifySignatureOnly(old);
        verifier.VerifySignatureOnly(old); // no replay bookkeeping

        // The full verification does enforce the expiry window and the replay set.
        Assert.Throws<InvalidOperationException>(() => verifier.Verify(old));
    }

    [Fact]
    public void VerifySignatureOnly_RejectsATamperedPayload_AnUnknownKey_AndAWrongSchema()
    {
        var signer = new TestSigner();
        CommandEnvelopeVerifier verifier = Verifier(signer);
        SignedCommandDto signed = signer.Sign(Envelopes.Make("protection_maintenance", new { maintenance_id = "x", tasks = new object[] { new { job_type = "run_command", payload = new { script = "echo ok" } } } }));
        verifier.VerifySignatureOnly(signed);

        // Rewrite a task script in the (persisted) payload.
        string json = JsonSerializer.Serialize(signed).Replace("echo ok", "calc.exe");
        SignedCommandDto tampered = JsonSerializer.Deserialize<SignedCommandDto>(json)!;
        Assert.Equal(AgentErrors.SigInvalid, Assert.Throws<InvalidOperationException>(() => verifier.VerifySignatureOnly(tampered)).Message);

        var other = new TestSigner("other-key");
        SignedCommandDto foreign = other.Sign(Envelopes.Make("protection_maintenance", new { maintenance_id = "x" }));
        Assert.Equal(AgentErrors.SigUnknownKid, Assert.Throws<InvalidOperationException>(() => verifier.VerifySignatureOnly(foreign)).Message);

        SignedCommandDto wrongSchema = new() { Envelope = new CommandEnvelopeDto { Schema = "other.v9" }, Signature = signed.Signature };
        Assert.Equal(AgentErrors.Schema, Assert.Throws<InvalidOperationException>(() => verifier.VerifySignatureOnly(wrongSchema)).Message);
    }

    [Fact]
    public void ARoundTripThroughJson_KeepsTheSignatureValid()
    {
        // The orchestrator persists the signed command as JSON and verifies the deserialised copy after a restart.
        var signer = new TestSigner();
        CommandEnvelopeVerifier verifier = Verifier(signer);
        SignedCommandDto signed = signer.Sign(Envelopes.Make("protection_maintenance", new
        {
            maintenance_id = Guid.NewGuid().ToString(),
            duration_minutes = 120,
            notify = new { title = "Scheduled maintenance", message = "This computer will restart for maintenance." },
            tasks = new object[] { new { job_type = "install_msi", payload = new { download_url = "https://x/y?a=1&b=2", sha256 = new string('a', 64) }, continue_on_error = false } },
        }));

        SignedCommandDto copy = JsonSerializer.Deserialize<SignedCommandDto>(JsonSerializer.SerializeToElement(signed).GetRawText())!;

        verifier.VerifySignatureOnly(copy);
    }

    [Fact]
    public void TheBypassFlag_IsExposed_ForTheProtectionRefusal()
    {
        // The environment of the test run does not enable the bypass; the property mirrors DMS_SIGNATURE_BYPASS read once at start-up.
        Assert.Equal(
            string.Equals(Environment.GetEnvironmentVariable("DMS_SIGNATURE_BYPASS"), "true", StringComparison.OrdinalIgnoreCase),
            CommandEnvelopeVerifier.SignatureBypassActive);
    }
}

public class MaintenanceRequestTests
{
    private static MaintenanceRequest Parse(object payload) => MaintenanceRequest.Parse(PayloadReader.From(Envelopes.Make("protection_maintenance", payload)));

    private static object Valid(Action<Dictionary<string, object?>>? change = null)
    {
        var payload = new Dictionary<string, object?>
        {
            ["maintenance_id"] = Guid.NewGuid().ToString(),
            ["duration_minutes"] = 120,
            ["lock_users"] = false,
            ["require_no_users"] = true,
            ["restart_delay_seconds"] = 90,
            ["notify"] = new { title = "T", message = "M" },
            ["on_failure"] = "refreeze",
            ["tasks"] = new object[]
            {
                new { job_type = "install_msi", payload = new { package_id = "p" }, continue_on_error = false },
                new { job_type = "run_command", payload = new { script = "echo" }, continue_on_error = true },
            },
            ["command_id"] = "cmd-1",
        };
        change?.Invoke(payload);
        return payload;
    }

    [Fact]
    public void AValidPayload_IsParsed()
    {
        MaintenanceRequest request = Parse(Valid());

        Assert.Equal(120, request.DurationMinutes);
        Assert.True(request.RequireNoUsers);
        Assert.False(request.LockUsers);
        Assert.Equal(90, request.RestartDelaySeconds);
        Assert.Equal("T", request.NotifyTitle);
        Assert.Equal("cmd-1", request.ServerCommandId);
        Assert.Equal(["install_msi", "run_command"], request.Tasks.Select(t => t.JobType));
        Assert.Equal([false, true], request.Tasks.Select(t => t.ContinueOnError));
    }

    [Theory]
    [InlineData("install_package")]
    [InlineData("uninstall_package")]
    [InlineData("install_msi")]
    [InlineData("uninstall_msi")]
    [InlineData("install_exe")]
    [InlineData("uninstall_exe")]
    [InlineData("install_archive")]
    [InlineData("uninstall_archive")]
    [InlineData("install_custom")]
    [InlineData("reconcile_software_inventory")]
    [InlineData("run_command")]
    public void TheContractsTaskTypes_AreAllowed(string jobType)
    {
        MaintenanceRequest request = Parse(Valid(p => p["tasks"] = new object[] { new { job_type = jobType, payload = new { x = 1 } } }));

        Assert.Equal(jobType, Assert.Single(request.Tasks).JobType);
    }

    [Theory]
    [InlineData("apply_policy")]
    [InlineData("uninstall_agent")]
    [InlineData("update_agent")]
    [InlineData("protection_engine_install")]
    [InlineData("protection_set_mode")]
    [InlineData("power_action")]
    [InlineData("create_snapshot")]
    [InlineData("restore_snapshot")]
    [InlineData("nonsense")]
    public void AnyOtherJobType_IsRejected(string jobType)
    {
        var ex = Assert.Throws<PayloadException>(() => Parse(Valid(p => p["tasks"] = new object[] { new { job_type = jobType, payload = new { } } })));

        Assert.Contains("not allowed", ex.Message);
    }

    [Fact]
    public void MalformedPayloads_AreRejected()
    {
        Assert.Throws<PayloadException>(() => Parse(Valid(p => p.Remove("maintenance_id"))));
        Assert.Throws<PayloadException>(() => Parse(Valid(p => p["maintenance_id"] = "not-a-uuid")));
        Assert.Throws<PayloadException>(() => Parse(Valid(p => p.Remove("duration_minutes"))));
        Assert.Throws<PayloadException>(() => Parse(Valid(p => p["duration_minutes"] = 0)));
        Assert.Throws<PayloadException>(() => Parse(Valid(p => p["duration_minutes"] = 1441)));
        Assert.Throws<PayloadException>(() => Parse(Valid(p => p["restart_delay_seconds"] = 4000)));
        Assert.Throws<PayloadException>(() => Parse(Valid(p => p["on_failure"] = "continue")));
        Assert.Throws<PayloadException>(() => Parse(Valid(p => p["tasks"] = new object[] { new { job_type = "install_msi" } }))); // no payload object
        Assert.Throws<PayloadException>(() => Parse(Valid(p => p["tasks"] = Enumerable.Range(0, 51).Select(_ => (object)new { job_type = "install_msi", payload = new { } }).ToArray())));
    }

    [Fact]
    public void LockUsers_IsReadAsGiven_NotSilentlyDropped()
    {
        Assert.True(Parse(Valid(p => p["lock_users"] = true)).LockUsers);
        Assert.False(Parse(Valid(p => p.Remove("lock_users"))).LockUsers);
    }
}

public class PayloadAndErrorMappingTests
{
    [Fact]
    public void PayloadReader_ReadsTypedValues_AndRejectsWrongTypes()
    {
        var reader = PayloadReader.From(Envelopes.Make("x", new { s = "text", i = 5, b = true, o = new { a = 1 }, list = new object[] { new { n = 1 } }, restart = new { when = "if_no_users", delay_seconds = 30, message = "bye" } }));

        Assert.Equal("text", reader.GetString("s"));
        Assert.Equal(5, reader.GetInt("i"));
        Assert.True(reader.GetBool("b"));
        Assert.NotNull(reader.GetObject("o"));
        Assert.Single(reader.GetObjectArray("list"));
        Assert.Null(reader.GetString("missing"));
        RestartRequest restart = reader.GetRestart()!;
        Assert.Equal(RestartWhen.IfNoUsers, restart.When);
        Assert.Equal(30, restart.DelaySeconds);
        Assert.Equal("bye", restart.Message);
        Assert.Throws<PayloadException>(() => reader.GetInt("s"));
        Assert.Throws<PayloadException>(() => reader.GetString("i"));
        Assert.Throws<PayloadException>(() => reader.GetBool("s"));
        Assert.Throws<PayloadException>(() => reader.GetObject("s"));
        Assert.Throws<PayloadException>(() => reader.RequireString("missing"));
    }

    [Theory]
    [InlineData("later", 0)]
    [InlineData("now", 3601)]
    [InlineData("now", -1)]
    public void Restart_IsValidated(string when, int delay)
    {
        var reader = PayloadReader.From(Envelopes.Make("x", new { restart = new { when, delay_seconds = delay } }));

        Assert.Throws<PayloadException>(() => reader.GetRestart());
    }

    [Fact]
    public void Restart_DefaultsToNone_AndAbsentIsNull()
    {
        Assert.Null(PayloadReader.From(Envelopes.Make("x", new { })).GetRestart());
        Assert.Equal(RestartWhen.None, PayloadReader.From(Envelopes.Make("x", new { restart = new { } })).GetRestart()!.When);
    }

    [Fact]
    public void ErrorMapping_UsesTheEnginesCode_AndKeepsDetails()
    {
        (string code, string message, IReadOnlyDictionary<string, object?>? details, bool restart) =
            FreezeErrorMapper.Map(new FreezeApiException("exclusion_denied", "no", new Dictionary<string, object?> { ["rule"] = "windows" }));
        Assert.Equal("exclusion_denied", code);
        Assert.Equal("no", message);
        Assert.Equal("windows", details!["rule"]);
        Assert.False(restart);

        Assert.True(FreezeErrorMapper.Map(new FreezeApiException("restart_required", "restart")).RestartRequired);
        Assert.Equal("timeout", FreezeErrorMapper.Map(new FreezeTimeoutException("slow")).Code);
        Assert.Equal("invalid_request", FreezeErrorMapper.Map(new PayloadException("bad")).Code);
        Assert.Equal("internal_error", FreezeErrorMapper.Map(new IOException("disk")).Code);
        Assert.Equal("state_conflict", FreezeErrorMapper.Map(new FreezeException("state_conflict", "core")).Code);
        Assert.All(
            new Exception[] { new FreezeEngineUnavailableException("x"), new FreezeNotElevatedException("x"), new FreezeUnauthorizedException("x"), new FreezeUnsupportedApiVersionException("x") },
            ex => Assert.True(FreezeErrors.IsKnown(FreezeErrorMapper.Map(ex).Code)));
    }
}

/// <summary>The agent's state location and the engine's exclusion preset have to agree: this is what keeps the maintenance state across restarts.</summary>
public class AgentStateAndPresetTests
{
    private sealed class TestPlatform : IPlatform
    {
        public bool IsWindows => true;
        public string WindowsDirectory => @"C:\Windows";
        public string SystemDirectory => @"C:\Windows\System32";
        public string SystemDrive => "C:";
        public string ProgramDataDirectory => @"C:\ProgramData";
        public string? GetKnownVariable(string name) => null;
    }

    [Fact]
    public void TheMaintenanceStateDirectory_IsCoveredByTheDmsAgentStatePreset()
    {
        var paths = new ProtectionPaths(@"C:\ProgramData", @"C:\Program Files", @"C:\Windows\System32");
        IReadOnlyList<PresetEntry> preset = ExclusionPresets.Resolve(ExclusionPresets.DmsAgentState, new TestPlatform());

        string[] excluded = preset.Where(e => e.Kind == ExclusionKind.File).Select(e => e.Path.TrimEnd('\\')).ToArray();

        Assert.Contains(excluded, e => paths.MaintenanceStateDirectory.StartsWith(e + "\\", StringComparison.OrdinalIgnoreCase) || paths.MaintenanceStateDirectory.Equals(e, StringComparison.OrdinalIgnoreCase));
        Assert.Equal(@"C:\ProgramData\DMS\Agent\state\maintenance", paths.MaintenanceStateDirectory);
        // Never the binaries, never the security data, never what the agent executes (SR-13).
        Assert.DoesNotContain(excluded, e => e.Contains("Security", StringComparison.OrdinalIgnoreCase));
        Assert.DoesNotContain(excluded, e => e.Contains("Restore", StringComparison.OrdinalIgnoreCase));
        Assert.DoesNotContain(excluded, e => e.Contains("Program Files", StringComparison.OrdinalIgnoreCase));
    }

    [Fact]
    public void TheEngineDirectories_AreOutsideEverythingTheAgentDeletes()
    {
        var paths = new ProtectionPaths(@"C:\ProgramData", @"C:\Program Files", @"C:\Windows\System32");

        Assert.Equal(@"C:\ProgramData\DMS\Freeze", paths.EngineDataDirectory);
        Assert.Equal(@"C:\Program Files\DMS Freeze", paths.EngineInstallDirectory);
        Assert.DoesNotContain(AgentUninstallScript.AgentDataDirectories, d => d.Equals("Freeze", StringComparison.OrdinalIgnoreCase));
        Assert.True(AgentUninstallScript.IsWithin(paths.EngineDataDirectory, paths.DmsDirectory));
        Assert.False(AgentUninstallScript.Overlaps(@"C:\Program Files\DMS Agent", paths.EngineInstallDirectory));
    }
}
