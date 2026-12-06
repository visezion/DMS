using System.Text.Json;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Updater;
using Xunit;
using UpdaterBaseline = Dms.Agent.Updater.Baseline.IntegrityBaseline;
using UpdaterRecord = Dms.Agent.Updater.Baseline.IntegrityUpdateRecord;

namespace Dms.Agent.Tests.Hardening;

/// <summary>
/// Finding E-lab-1: the 1.6.2 updater installed 1.7.0, the baseline refresh failed ("Access is denied"), and the new agent's self-heal
/// restored the OLD binaries from the backup. These tests pin the rules: an update refreshes manifest + backup + record; a verified newer
/// version is adopted; self-heal only ever restores files of the SAME version and refuses to downgrade.
/// The files here are text files whose first line is "v&lt;version&gt;" (the version reader is substituted).
/// </summary>
public sealed class IntegrityBaselineTests : IDisposable
{
    private static readonly string[] Names = IntegrityBaseline.CriticalFiles;
    private static readonly DateTimeOffset Now = new(2026, 12, 1, 12, 0, 0, TimeSpan.Zero);

    private readonly TempFolder _folder = new();
    private readonly List<(string Kind, string Detail)> _events = [];
    private readonly List<IReadOnlyList<(string File, string Backup)>> _healScripts = [];

    public void Dispose() => _folder.Dispose();

    private string Install => _folder.Combine("install");

    private string Security => _folder.Combine("Security");

    private static Version? FakeVersion(string path)
    {
        if (!File.Exists(path))
        {
            return null;
        }

        string first = File.ReadLines(path).FirstOrDefault() ?? string.Empty;
        return first.StartsWith('v') ? IntegrityBaseline.ParseVersion(first[1..]) : null;
    }

    private void WriteVersion(string directory, string version, string payload = "")
    {
        Directory.CreateDirectory(directory);
        foreach (string name in Names)
        {
            File.WriteAllText(Path.Combine(directory, name), $"v{version}\n{name}\n{payload}");
        }
    }

    private IntegrityGuard Guard(string runningVersion, string? security = null) => new(
        Install,
        security ?? Security,
        Version.Parse(runningVersion),
        (kind, detail) => _events.Add((kind, detail)),
        reparable =>
        {
            _healScripts.Add(reparable);
            return "self-heal.cmd";
        },
        () => Now,
        FakeVersion);

    /// <summary>A baseline for <paramref name="version"/> as the installer / the first start would leave it.</summary>
    private void Baseline(string version)
    {
        WriteVersion(Install, version);
        IntegrityBaseline.Initialize(Install, Security, Version.Parse(version), Now);
    }

    // ---------------------------------------------------------------- the lab scenario

    [Fact]
    public void AVerifiedNewerVersion_IsAdoptedAsTheNewBaseline_AndNeverHealedBackToTheOldFiles()
    {
        Baseline("1.6.2");
        string stale = _folder.Combine("Security-prerecord");
        IntegrityBaseline.Initialize(Install, stale, new Version(1, 6, 2), Now);

        // The updater installs 1.7.1 and records it (a second Security folder stands in for "the record exists, the manifest is stale").
        WriteVersion(Install, "1.7.1");
        IntegrityUpdateRecord record = IntegrityBaseline.Refresh(Install, stale, new Version(1, 7, 1), new string('a', 64), Now);
        File.Copy(IntegrityBaseline.RecordPath(stale), IntegrityBaseline.RecordPath(Security));
        string newDllBefore = File.ReadAllText(Path.Combine(Install, "Dms.Agent.Core.dll"));

        IntegrityOutcome outcome = Guard("1.7.1").Evaluate();

        Assert.Equal("adopted_update", outcome.Status);
        Assert.Equal(newDllBefore, File.ReadAllText(Path.Combine(Install, "Dms.Agent.Core.dll"))); // untouched: no downgrade
        Assert.Empty(_healScripts);
        Assert.Contains(_events, e => e.Kind == "update_baseline_adopted");
        Assert.DoesNotContain(_events, e => e.Kind.StartsWith("integrity_", StringComparison.Ordinal));
        IntegrityManifest manifest = IntegrityBaseline.LoadManifest(Security);
        Assert.Equal(new Version(1, 7, 1), manifest.AgentVersion);
        Assert.Equal(IntegrityBaseline.HashCriticalFiles(Install), manifest.Files);
        Assert.Equal(new Version(1, 7, 1), FakeVersion(Path.Combine(IntegrityBaseline.BackupPath(Security), "Dms.Agent.Service.dll")));
        Assert.True(record.ChainIsValid());

        // The next start simply verifies.
        Assert.Equal("verified", Guard("1.7.1").Evaluate().Status);
    }

    [Fact]
    public void ANewerVersionWithoutAnUpdateRecord_ALegacySwap_IsAdoptedWithAnExplicitUnverifiedEvent_NotRestored()
    {
        Baseline("1.6.2"); // manifest without a record, as left by the old updater whose refresh failed
        WriteVersion(Install, "1.7.1");

        IntegrityOutcome outcome = Guard("1.7.1").Evaluate();

        Assert.Equal("adopted_update_unverified", outcome.Status);
        Assert.Empty(_healScripts);
        Assert.Equal("v1.7.1", File.ReadLines(Path.Combine(Install, "Dms.Agent.Core.dll")).First());
        Assert.Contains(_events, e => e.Kind == "update_baseline_adopted_unverified");
    }

    [Fact]
    public void ALegacyManifestWithoutAVersion_UsesTheVersionOfTheBackup()
    {
        Baseline("1.6.2");
        // A 1.6.x / 1.7.0 manifest: flat "files", no agent_version.
        IntegrityManifest current = IntegrityBaseline.LoadManifest(Security);
        File.WriteAllText(IntegrityBaseline.ManifestPath(Security), JsonSerializer.Serialize(new { schema = "dms.integrity-manifest.v1", updated_at = "2026-11-01T00:00:00Z", files = current.Files }));
        Assert.Null(IntegrityBaseline.LoadManifest(Security).AgentVersion);
        WriteVersion(Install, "1.7.1");

        Assert.Equal("adopted_update_unverified", Guard("1.7.1").Evaluate().Status);
    }

    [Fact]
    public void TheSelfHeal_RefusesToRestoreAnOlderVersion_AndRaisesACriticalEvent()
    {
        // Baseline 1.7.1; then the old 1.6.2 binaries are put in place and the OLD code is running (what happened on the lab VM).
        Baseline("1.7.1");
        WriteVersion(Install, "1.6.2");

        IntegrityOutcome outcome = Guard("1.6.2").Evaluate();

        Assert.Equal("downgrade_refused", outcome.Status);
        Assert.Contains(_events, e => e.Kind == "integrity_downgrade_refused");
        Assert.Empty(_healScripts);
        Assert.Equal("v1.6.2", File.ReadLines(Path.Combine(Install, "Dms.Agent.Core.dll")).First());
        Assert.Equal("v1.7.1", File.ReadLines(Path.Combine(IntegrityBaseline.BackupPath(Security), "Dms.Agent.Core.dll")).First()); // baseline kept
    }

    [Fact]
    public void ASameVersionTamper_IsRestoredFromTheBackup()
    {
        Baseline("1.7.1");
        string core = Path.Combine(Install, "Dms.Agent.Core.dll");
        string good = File.ReadAllText(core);
        File.WriteAllText(core, good + "tampered");

        IntegrityOutcome outcome = Guard("1.7.1").Evaluate();

        Assert.Equal("repaired", outcome.Status);
        Assert.Equal(good, File.ReadAllText(core));
        Assert.DoesNotContain(_events, e => e.Kind == "integrity_downgrade_refused");
    }

    [Fact]
    public void ATamperAfterAnUpdate_ThatTheUpdateRecordDoesNotExplain_IsReported_NotRestoredFromTheOldBackup()
    {
        Baseline("1.6.2");
        string staleSecurity = _folder.Combine("sec2");
        IntegrityBaseline.Initialize(Install, staleSecurity, new Version(1, 6, 2), Now);
        WriteVersion(Install, "1.7.1");
        IntegrityBaseline.Refresh(Install, staleSecurity, new Version(1, 7, 1), new string('b', 64), Now);
        File.Copy(IntegrityBaseline.RecordPath(staleSecurity), IntegrityBaseline.RecordPath(Security));
        File.AppendAllText(Path.Combine(Install, "Dms.Agent.Core.dll"), "evil"); // not what the updater installed

        IntegrityOutcome outcome = Guard("1.7.1").Evaluate();

        Assert.Equal("tamper_detected", outcome.Status);
        Assert.Empty(_healScripts);
        Assert.EndsWith("evil", File.ReadAllText(Path.Combine(Install, "Dms.Agent.Core.dll")));
    }

    [Fact]
    public void ARecordWhoseChainIsBroken_IsNotTrusted()
    {
        Baseline("1.6.2");
        string staleSecurity = _folder.Combine("sec3");
        IntegrityBaseline.Initialize(Install, staleSecurity, new Version(1, 6, 2), Now);
        WriteVersion(Install, "1.7.1");
        IntegrityBaseline.Refresh(Install, staleSecurity, new Version(1, 7, 1), new string('c', 64), Now);
        string text = File.ReadAllText(IntegrityBaseline.RecordPath(staleSecurity)).Replace("\"seq\": 1", "\"seq\": 7");
        File.WriteAllText(IntegrityBaseline.RecordPath(Security), text);

        IntegrityOutcome outcome = Guard("1.7.1").Evaluate();

        Assert.Equal("adopted_update_unverified", outcome.Status);
        Assert.Contains(_events, e => e.Kind == "integrity_update_record_invalid");
    }

    [Fact]
    public void WithoutAnyVersionInformation_NothingIsRestored()
    {
        Baseline("1.7.1");
        File.AppendAllText(Path.Combine(Install, "Dms.Agent.Core.dll"), "x");
        var guard = new IntegrityGuard(Install, Security, null, (k, d) => _events.Add((k, d)), r => { _healScripts.Add(r); return null; }, () => Now, FakeVersion);

        IntegrityOutcome outcome = guard.Evaluate();

        Assert.Equal("tamper_detected", outcome.Status);
        Assert.Contains(_events, e => e.Kind == "integrity_downgrade_refused");
        Assert.EndsWith("x", File.ReadAllText(Path.Combine(Install, "Dms.Agent.Core.dll")));
    }

    [Fact]
    public void TheRecordChain_LinksToThePreviousRecord_AndRefusesToGoBackwards()
    {
        Baseline("1.6.2");
        WriteVersion(Install, "1.7.0");
        IntegrityUpdateRecord first = IntegrityBaseline.Refresh(Install, Security, new Version(1, 7, 0), new string('1', 64), Now);
        WriteVersion(Install, "1.7.1");
        IntegrityUpdateRecord second = IntegrityBaseline.Refresh(Install, Security, new Version(1, 7, 1), new string('2', 64), Now);

        Assert.Equal(first.Chain, second.PrevChain);
        Assert.Equal(2, second.Seq);
        Assert.True(IntegrityBaseline.LoadRecord(Security)!.ChainIsValid());
        Assert.Throws<InvalidOperationException>(() => IntegrityBaseline.Refresh(Install, Security, new Version(1, 6, 2), string.Empty, Now));
    }

    [Fact]
    public void TheChainHash_EqualsWhatTheLegacyPowerShellInstallerComputes()
    {
        // Vector computed with the exact snippet of agent/installer/windows-service-install.ps1.
        var files = new Dictionary<string, string> { ["Dms.Agent.Service.exe"] = "aa", ["Dms.Agent.Core.dll"] = "bb" };

        Assert.Equal("993c87e384aac0f0aaaa38655d7be05773eba758087bed54c23e2ea0acfce5ef", IntegrityUpdateRecord.ComputeChain(1, "1.7.1", string.Empty, string.Empty, files));
    }

    // ---------------------------------------------------------------- the updater (C#) refreshes the baseline

    private sealed class FakeServices : IServiceControl
    {
        public Action<string>? OnStart { get; set; }

        public bool Exists(string name) => true;

        public void Stop(string name, TimeSpan timeout) { }

        public void Start(string name, TimeSpan timeout) => OnStart?.Invoke(name);
    }

    private (UpdatePlan Plan, DateTimeOffset[] Clock) UpdaterSetup(string oldVersion, string newVersion)
    {
        WriteVersion(Install, oldVersion);
        IntegrityBaseline.Initialize(Install, Security, Version.Parse(oldVersion), Now);
        string source = _folder.Combine("source");
        WriteVersion(source, newVersion);
        var plan = new UpdatePlan
        {
            PendingId = "p1",
            InstallDirectory = Install,
            SourceDirectory = source,
            BackupDirectory = _folder.Combine("previous"),
            HealthPath = _folder.Combine("health.json"),
            ResultPath = _folder.Combine("result.json"),
            RollbackWindowMinutes = 3,
            ServiceNames = ["DMSAgent"],
            TargetSha256 = new string('d', 64),
            SecurityDirectory = Security,
        };
        return (plan, [Now]);
    }

    private UpdaterEngine Engine(IServiceControl services, DateTimeOffset[] clock) => new(services, () => clock[0], span => clock[0] += span)
    {
        StartDelay = TimeSpan.Zero,
        ReadVersion = FakeVersion,
        Restrict = null,
    };

    [Fact]
    public void TheUpdater_RefreshesManifestBackupAndRecord_BeforeTheNewVersionStarts()
    {
        var (plan, clock) = UpdaterSetup("1.6.2", "1.7.1");
        string? manifestVersionAtStart = null;
        var services = new FakeServices
        {
            OnStart = _ =>
            {
                manifestVersionAtStart = IntegrityBaseline.LoadManifest(Security).AgentVersion?.ToString();
                File.WriteAllText(plan.HealthPath, "{\"pending_id\":\"p1\"}");
            },
        };

        string status = Engine(services, clock).Run(plan);

        Assert.Equal("committed", status);
        Assert.Equal("1.7.1", manifestVersionAtStart); // refreshed before the service started
        IntegrityManifest manifest = IntegrityBaseline.LoadManifest(Security);
        Assert.Equal(IntegrityBaseline.HashCriticalFiles(Install), manifest.Files);
        Assert.Equal(new Version(1, 7, 1), FakeVersion(Path.Combine(IntegrityBaseline.BackupPath(Security), "Dms.Agent.Core.dll")));
        IntegrityUpdateRecord record = IntegrityBaseline.LoadRecord(Security)!;
        Assert.True(record.ChainIsValid());
        Assert.Equal("1.7.1", record.Version);
        Assert.Equal(new string('d', 64), record.PackageSha256);
        Assert.Equal(manifest.Files, record.Files);

        // The linked updater copy of the code agrees with the agent's: the very same record verifies there too.
        UpdaterRecord viaUpdater = UpdaterBaseline.LoadRecord(Security)!;
        Assert.True(viaUpdater.ChainIsValid());

        // And the new agent starting up afterwards sees a verified baseline.
        Assert.Equal("verified", Guard("1.7.1").Evaluate().Status);
    }

    [Fact]
    public void ARolledBackUpdate_PutsTheOldBaselineBack()
    {
        var (plan, clock) = UpdaterSetup("1.6.2", "1.7.1");

        string status = Engine(new FakeServices(), clock).Run(plan); // never checks in

        Assert.Equal("rolled_back", status);
        Assert.Equal("v1.6.2", File.ReadLines(Path.Combine(Install, "Dms.Agent.Core.dll")).First());
        IntegrityManifest manifest = IntegrityBaseline.LoadManifest(Security);
        Assert.Equal(new Version(1, 6, 2), manifest.AgentVersion);
        Assert.Equal(IntegrityBaseline.HashCriticalFiles(Install), manifest.Files); // the old agent sees no "tampering"
    }

    [Fact]
    public void TheUpdater_RefusesAPackageOlderThanTheInstalledVersion()
    {
        var (plan, clock) = UpdaterSetup("1.7.1", "1.6.2");

        string status = Engine(new FakeServices(), clock).Run(plan);

        Assert.Equal("rolled_back", status);
        Assert.Contains("downgrade", File.ReadAllText(plan.ResultPath), StringComparison.OrdinalIgnoreCase);
        Assert.Equal("v1.7.1", File.ReadLines(Path.Combine(Install, "Dms.Agent.Core.dll")).First());
    }

    private sealed class StopFailsOnceServices : IServiceControl
    {
        private bool _failed;

        public bool Exists(string name) => true;

        public void Stop(string name, TimeSpan timeout)
        {
            if (!_failed)
            {
                _failed = true;
                throw new InvalidOperationException("the service could not be stopped");
            }
        }

        public void Start(string name, TimeSpan timeout) { }
    }

    [Fact]
    public void AnUpdateThatFailsBeforeTheSwap_DoesNotRestoreTheBackupOfAnEarlierUpdateOverTheInstall()
    {
        var (plan, clock) = UpdaterSetup("1.7.1", "1.8.0");
        WriteVersion(plan.BackupDirectory, "1.0.0"); // the leftover of an update from long ago

        string status = Engine(new StopFailsOnceServices(), clock).Run(plan);

        Assert.Equal("rolled_back", status);
        Assert.Equal("v1.7.1", File.ReadLines(Path.Combine(Install, "Dms.Agent.Core.dll")).First()); // not downgraded to 1.0.0
    }

    // ---------------------------------------------------------------- key safety (the old agent stranded the device)

    [Fact]
    public void AProtectedDeviceKey_IsNeverReplacedByANewOne_EvenWhenTheLegacyFileIsGone()
    {
        string dpapi = _folder.Combine("Security", "device-request-signing.sk.dpapi");
        string legacy = _folder.Combine("device-request-signing.sk.b64");
        var protector = new FakeProtector();
        DeviceKeyStore Store() => new(new SecretFileStore(protector, null), dpapi, legacy);
        byte[] key = Store().GetOrCreate();
        Assert.False(File.Exists(legacy));

        DeviceKeyStore restarted = Store();
        Assert.Equal(key, restarted.GetOrCreate());
        Assert.Equal("existing", restarted.LastAction);

        // An unreadable protected key stops the agent instead of inventing an identity.
        File.WriteAllBytes(dpapi, [.. SecretFileStore.Magic, 1, 2, 3]);
        Assert.ThrowsAny<Exception>(() => Store().GetOrCreate());
        Assert.NotEqual("created", Store().LastAction);
    }
}
