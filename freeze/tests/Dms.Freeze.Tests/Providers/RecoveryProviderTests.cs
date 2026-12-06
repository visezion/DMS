using Dms.Freeze.Console;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Recovery;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Core.Providers.Vhdx.Install;
using Dms.Freeze.Tests.Cli;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

public sealed class FakeRecoveryHost : IRecoveryHost
{
    public sealed record Entry(string? Text, long Length, string Sha);

    public Dictionary<string, Entry> Files { get; } = new(StringComparer.OrdinalIgnoreCase);

    public HashSet<string> Dirs { get; } = new(StringComparer.OrdinalIgnoreCase);

    public List<string> Writes { get; } = new();

    public void Put(string path, string sha, long length = 1000, string? text = null) => Files[path] = new Entry(text, length, sha);

    public bool FileExists(string path) => Files.ContainsKey(path);

    public bool DirectoryExists(string path) => Dirs.Contains(path);

    public string? CreateDirectory(string path)
    {
        Dirs.Add(path);
        return null;
    }

    public string? ReadText(string path) => Files.TryGetValue(path, out Entry? e) ? e.Text : null;

    public string? WriteText(string path, string text)
    {
        Writes.Add(path);
        Files[path] = new Entry(text, text.Length, "text");
        return null;
    }

    public string? DeleteFile(string path)
    {
        Files.Remove(path);
        return null;
    }

    public string? CopyFile(string source, string target)
    {
        if (!Files.TryGetValue(source, out Entry? e))
        {
            return "source missing: " + source;
        }

        Files[target] = e;
        return null;
    }

    public string? MoveFile(string source, string target)
    {
        if (!Files.TryGetValue(source, out Entry? e))
        {
            return "source missing: " + source;
        }

        if (Files.ContainsKey(target))
        {
            return "target exists: " + target;
        }

        Files.Remove(source);
        Files[target] = e;
        return null;
    }

    public string? CopyDirectory(string source, string target)
    {
        string prefix = source.TrimEnd('\\') + "\\";
        string[] keys = Files.Keys.Where(k => k.StartsWith(prefix, StringComparison.OrdinalIgnoreCase)).ToArray();
        if (keys.Length == 0 && !Dirs.Contains(source))
        {
            return "folder not found: " + source;
        }

        foreach (string key in keys)
        {
            Files[target.TrimEnd('\\') + "\\" + key[prefix.Length..]] = Files[key];
        }

        Dirs.Add(target);
        return null;
    }

    public string? DeleteDirectory(string path)
    {
        string prefix = path.TrimEnd('\\') + "\\";
        foreach (string key in Files.Keys.Where(k => k.StartsWith(prefix, StringComparison.OrdinalIgnoreCase)).ToArray())
        {
            Files.Remove(key);
        }

        Dirs.Remove(path);
        return null;
    }

    public long? FileLength(string path) => Files.TryGetValue(path, out Entry? e) ? e.Length : null;

    public Task<(string? Sha256, string? Error)> Sha256Async(string path, CancellationToken cancellationToken) =>
        Task.FromResult<(string?, string?)>(Files.TryGetValue(path, out Entry? e) ? (e.Sha, null) : (null, "not found"));

    public IReadOnlyList<string> ListFiles(string directory, string pattern)
    {
        string prefix = directory.TrimEnd('\\') + "\\";
        string start = pattern.Split('*')[0];
        string end = pattern.Split('*')[^1];
        return Files.Keys.Where(k => k.StartsWith(prefix, StringComparison.OrdinalIgnoreCase) && !k[prefix.Length..].Contains('\\')
            && k[prefix.Length..].StartsWith(start, StringComparison.OrdinalIgnoreCase) && k.EndsWith(end, StringComparison.OrdinalIgnoreCase)).ToArray();
    }
}

public sealed class FakeBitLockerController : IBitLockerController
{
    public List<string> Calls { get; } = new();

    public string? FailSuspend { get; set; }

    public string? FailResume { get; set; }

    public Func<bool>? OnSuspend { get; set; }

    public bool? BootSequenceEmptyAtSuspend { get; private set; }

    public Task<string?> SuspendForOneRebootAsync(string volume, CancellationToken cancellationToken)
    {
        Calls.Add("suspend " + volume);
        BootSequenceEmptyAtSuspend = OnSuspend?.Invoke();
        return Task.FromResult(FailSuspend);
    }

    public Task<string?> ResumeAsync(string volume, CancellationToken cancellationToken)
    {
        Calls.Add("resume " + volume);
        return Task.FromResult(FailResume);
    }
}

public sealed class FakeRecoveryEntryWriter : IRecoveryBootEntryWriter
{
    private readonly FakeBootConfigurationStore _store;

    public FakeRecoveryEntryWriter(FakeBootConfigurationStore store) => _store = store;

    public string? Fail { get; set; }

    public int Calls { get; private set; }

    public RecoveryEntrySpec? LastSpec { get; private set; }

    public Task<(string? Id, string? Error)> EnsureEntryAsync(RecoveryEntrySpec spec, string? existingId, CancellationToken cancellationToken)
    {
        Calls++;
        LastSpec = spec;
        if (Fail is not null)
        {
            return Task.FromResult<(string?, string?)>((null, Fail));
        }

        string? id = existingId;
        if (id is null)
        {
            id = _store.AddLoader(spec.Description, $"ramdisk=[{spec.Volume}]{spec.WimBcdPath},{{ramdiskoptions}}", path: @"\windows\system32\winload.efi");
            _store.DisplayOrder.RemoveAll(i => BcdIds.Equal(i, id)); // hidden from the menu
        }

        return Task.FromResult<(string?, string?)>((id, null));
    }
}

public sealed class FakeShadowCopyService : IShadowCopyService
{
    public List<string> Calls { get; } = new();

    public Task<(ShadowCopy? Copy, string? Error)> CreateAsync(string volume, string linkPath, CancellationToken cancellationToken)
    {
        Calls.Add("create " + volume);
        return Task.FromResult<(ShadowCopy?, string?)>((new ShadowCopy("shadow-1", @"\\?\GLOBALROOT\Device\HarddiskVolumeShadowCopy1", linkPath), null));
    }

    public Task<string?> DeleteAsync(string shadowId, string? linkPath, CancellationToken cancellationToken)
    {
        Calls.Add("delete " + shadowId);
        return Task.FromResult<string?>(null);
    }
}

public sealed class FakeRecoveryImaging : IImagingService
{
    private readonly FakeRecoveryHost _host;

    public FakeRecoveryImaging(FakeRecoveryHost host) => _host = host;

    public string? Fail { get; set; }

    public string? CapturedFrom { get; private set; }

    public Task<string?> CaptureAsync(string sourceDirectory, string wimPath, string imageName, Action<int> percent, CancellationToken cancellationToken)
    {
        CapturedFrom = sourceDirectory;
        if (Fail is not null)
        {
            return Task.FromResult<string?>(Fail);
        }

        _host.Put(wimPath, "captured-sha", 5_000_000_000);
        return Task.FromResult<string?>(null);
    }

    public Task<string?> ApplyAsync(string wimPath, int index, string targetDirectory, Action<int> percent, CancellationToken cancellationToken) => Task.FromResult<string?>(null);

    public Task<(IReadOnlyList<WimImageInfo>? Images, string? Error)> GetInfoAsync(string wimPath, CancellationToken cancellationToken) =>
        Task.FromResult<(IReadOnlyList<WimImageInfo>?, string?)>((null, "not used"));
}

/// <summary>The recovery provider over fakes: a Windows 11 style host (UEFI, Secure Boot on, BitLocker off) with WinPE and one baseline in place.</summary>
public sealed class RecoveryRig
{
    public const string WinPeSha = "aa11aa11aa11aa11aa11";
    public const string BaselineSha = "bb22bb22bb22bb22bb22";
    public const string Adk = @"C:\Program Files (x86)\Windows Kits\10\Assessment and Deployment Kit";
    public const string Runner = @"C:\runner\dms-recovery-runner.ps1";

    public RecoveryRig(bool withWinPe = true, bool withBaseline = true)
    {
        Clock = new FakeClock();
        SystemInfo = new FakeSystemInfo(Clock);
        Platform = new FakePlatform();
        Runner_ = new FakeProcessRunner { Default = ProcessResult.Ok() };
        Bcd = new FakeBootConfigurationStore();
        WindowsEntry = Bcd.AddLoader("Windows 11", "partition=C:");
        Writer = new FakeRecoveryEntryWriter(Bcd);
        BitLocker = new FakeBitLockerController();
        Shadow = new FakeShadowCopyService();
        Imaging = new FakeRecoveryImaging(Host);
        Manager = new RecoveryManager(Host, Bcd, Writer, BitLocker, SystemInfo, Platform, Clock, Runner_, Shadow, Imaging,
            new RecoveryOptions { RunnerScriptPath = Runner }, "0.6.0-preview");
        if (withWinPe)
        {
            AddWinPe();
        }

        if (withBaseline)
        {
            AddBaseline("base1");
        }
    }

    public FakeClock Clock { get; }

    public FakeSystemInfo SystemInfo { get; }

    public FakePlatform Platform { get; }

    public FakeProcessRunner Runner_ { get; }

    public FakeRecoveryHost Host { get; } = new();

    public FakeBootConfigurationStore Bcd { get; }

    public string WindowsEntry { get; }

    public FakeRecoveryEntryWriter Writer { get; }

    public FakeBitLockerController BitLocker { get; }

    public FakeShadowCopyService Shadow { get; }

    public FakeRecoveryImaging Imaging { get; }

    public RecoveryManager Manager { get; }

    public RecoveryPaths Paths => Manager.Paths;

    public void AddAdk()
    {
        string pe = Adk + @"\Windows Preinstallation Environment\amd64";
        Host.Put(pe + @"\en-us\winpe.wim", "adk-winpe");
        Host.Put(pe + @"\Media\Boot\boot.sdi", "sdi");
        Host.Put(Adk + @"\Deployment Tools\amd64\DISM\dism.exe", "dism");
        foreach (string package in WinPeBuilder.Packages)
        {
            Host.Put(pe + @"\WinPE_OCs\" + package + ".cab", package);
            Host.Put(pe + @"\WinPE_OCs\en-us\" + package + "_en-us.cab", package);
        }

        Host.Put(Runner, "runner-sha");
        Host.Put(Loader, "loader-sha");
    }

    public const string Loader = @"C:\runner\dms-recovery-loader.ps1";

    public void AddWinPe(string sha = WinPeSha)
    {
        Host.Put(Paths.WinPeWim, sha, 400_000_000);
        Host.Put(Paths.BootSdi, "sdi", 3_000_000);
        Host.Put(Paths.WinPeManifest, "m", text: FreezeJson.Serialize(new WinPeManifest { Sha256 = WinPeSha, BuiltAt = Clock.UtcNow, SizeBytes = 400_000_000 }));
    }

    public void AddBaseline(string id, string imageSha = BaselineSha, string manifestSha = BaselineSha, DateTimeOffset? created = null)
    {
        Host.Put(Paths.ImagePath(id), imageSha, 9_000_000_000);
        Host.Put(Paths.ImageManifestPath(id), "m", text: FreezeJson.Serialize(new BaselineManifest { Id = id, Sha256 = manifestSha, CreatedAt = created ?? Clock.UtcNow, SizeBytes = 9_000_000_000 }));
    }

    public PendingOp? Pending => Manager.ReadPending();
}

public sealed class RecoveryProviderTests
{
    [Fact]
    public async Task The_provider_is_operation_only_reports_its_readiness_and_never_claims_protection()
    {
        var rig = new RecoveryRig();
        var provider = new RecoveryProtectionProvider(rig.Manager);

        ProviderCapability capability = await provider.DetectAsync(CancellationToken.None);

        Assert.Equal("recovery", provider.Id);
        Assert.False(capability.Available);
        Assert.Equal(ProviderReason.OperationOnly, capability.Reason);
        Assert.Equal("operation_only", capability.Reason.ToWire());
        Assert.Equal(true, capability.Details["implemented"]);
        Assert.Equal(true, capability.Details["operation_only"]);
        Assert.Equal(true, capability.Details["can_reimage"]);
        Assert.Equal(true, capability.Details["winpe_hash_ok"]);
        Assert.Equal(ProviderFeatures.None, capability.Features);

        ProviderState state = await provider.ReadStateAsync(["C:"], CancellationToken.None);
        Assert.Equal(ProbeOutcome.Failed, state.Outcome);
        ProviderOpResult refused = await provider.ConfigureNextSessionAsync(new NextSessionRequest(true, new Dictionary<string, bool> { ["C:"] = true }), CancellationToken.None);
        Assert.False(refused.Success);
        Assert.Equal(ErrorCodes.ProviderUnavailable, refused.ErrorCode);
        Assert.False((await provider.SafeRestartAsync(CancellationToken.None)).Success);
    }

    [Fact]
    public async Task Selecting_the_recovery_provider_explicitly_never_makes_it_the_active_protection_provider()
    {
        var rig = new RecoveryRig();
        var selector = new ProviderSelector([new FakeProvider("uwf"), new RecoveryProtectionProvider(rig.Manager)]);

        ProviderSelection selection = await selector.SelectAsync("recovery", CancellationToken.None);

        Assert.Null(selection.Active);
        Assert.Equal(ProviderReason.OperationOnly, selection.FailureReason);
    }

    [Fact]
    public async Task Preflight_of_an_empty_host_blocks_reimage_and_says_what_is_missing()
    {
        var rig = new RecoveryRig(withWinPe: false, withBaseline: false);

        RecoveryPreflight pre = await rig.Manager.PreflightAsync(CancellationToken.None);

        Assert.False(pre.CanReimage);
        Assert.False(pre.CanBuildWinPe); // no ADK
        Assert.Contains(pre.Checks, c => c.Id == "winpe_present" && c.Status == "fail");
        Assert.Contains(pre.Checks, c => c.Id == "baseline_present" && c.Status == "fail");
        Assert.Contains(pre.Checks, c => c.Id == "adk" && c.Status == "fail" && c.Detail.Contains("DMS never ships", StringComparison.Ordinal));
        Assert.Equal("off", pre.BitLocker);
    }

    [Fact]
    public async Task Preflight_with_everything_in_place_allows_reimage_and_a_changed_file_blocks_it()
    {
        var rig = new RecoveryRig();
        Assert.True((await rig.Manager.PreflightAsync(CancellationToken.None)).CanReimage);

        rig.Host.Put(rig.Paths.WinPeWim, "tampered");
        RecoveryPreflight tamperedWinPe = await rig.Manager.PreflightAsync(CancellationToken.None);
        Assert.False(tamperedWinPe.CanReimage);
        Assert.Equal(false, tamperedWinPe.WinPeHashOk);

        rig.AddWinPe();
        rig.Host.Put(rig.Paths.ImagePath("base1"), "tampered");
        RecoveryPreflight tamperedImage = await rig.Manager.PreflightAsync(CancellationToken.None);
        Assert.False(tamperedImage.CanReimage);
        Assert.Contains(tamperedImage.Checks, c => c.Id == "baseline_hash" && c.Status == "fail");
    }

    [Fact]
    public async Task Preflight_refuses_legacy_bios_and_a_non_elevated_process()
    {
        var rig = new RecoveryRig();
        rig.SystemInfo.Facts = new SystemFacts { Firmware = FirmwareType.Bios, SecureBoot = false, Build = "22631" };
        rig.SystemInfo.Elevated = false;

        RecoveryPreflight pre = await rig.Manager.PreflightAsync(CancellationToken.None);

        Assert.False(pre.CanReimage);
        Assert.Contains(pre.Checks, c => c.Id == "uefi" && c.Status == "fail");
        Assert.Contains(pre.Checks, c => c.Id == "elevated" && c.Status == "fail");
        Assert.Contains(pre.Checks, c => c.Id == "secure_boot" && c.Status == "warn");
    }

    [Fact]
    public async Task Reimage_dry_run_plans_the_steps_and_changes_nothing()
    {
        var rig = new RecoveryRig();
        int writes = rig.Host.Writes.Count;

        RecoveryOperationResult result = await rig.Manager.ReimageAsync(new ReimageRequest { DryRun = true }, CancellationToken.None);

        Assert.True(result.Ok);
        Assert.True(result.DryRun);
        Assert.All(result.Steps, s => Assert.NotEqual("ok", s.Status));
        Assert.Equal(writes, rig.Host.Writes.Count);
        Assert.Null(rig.Pending);
        Assert.Empty(rig.Bcd.BootSequence);
        Assert.Equal(0, rig.Writer.Calls);
        Assert.Empty(rig.BitLocker.Calls);
    }

    [Fact]
    public async Task Reimage_with_bitlocker_off_arms_a_one_time_boot_and_writes_the_pending_request()
    {
        var rig = new RecoveryRig();

        RecoveryOperationResult result = await rig.Manager.ReimageAsync(new ReimageRequest { RequestedBy = "admin", KeepPaths = ["Persistent"] }, CancellationToken.None);

        Assert.True(result.Ok, result.Error);
        Assert.True(result.RestartRequired);
        PendingOp pending = rig.Pending!;
        Assert.Equal("reimage", pending.Op);
        Assert.Equal("base1", pending.BaselineId);
        Assert.Equal(RecoveryRig.BaselineSha, pending.BaselineSha256);
        Assert.Equal(RecoveryRig.WinPeSha, pending.WinPeSha256);
        Assert.Equal("purge_in_place", pending.Mode);
        Assert.Equal(new[] { "DMSRecovery", "Persistent" }, pending.KeepPaths.ToArray());
        Assert.Equal(32, pending.Nonce.Length);
        Assert.False(pending.BitLocker.Suspended);
        Assert.Equal(new[] { pending.EntryId }, rig.Bcd.BootSequence.ToArray());
        Assert.Equal(@"\DMSRecovery\winpe\boot.wim", rig.Writer.LastSpec!.WimBcdPath);
        Assert.Equal(rig.WindowsEntry, rig.Bcd.DefaultId); // the default entry is never changed
        Assert.DoesNotContain(pending.EntryId!, rig.Bcd.DisplayOrder); // and the menu is untouched
        Assert.Empty(rig.BitLocker.Calls);
    }

    [Fact]
    public async Task Reimage_records_the_host_volume_serial_so_the_runner_can_refuse_another_volume()
    {
        var rig = new RecoveryRig();
        rig.Runner_.When(r => r.FileName == "fsutil.exe", ProcessResult.Ok("Volume Name : \r\nVolume Serial Number : 0xA1B2C3D4\r\nMax Component Length : 255\r\n"));

        RecoveryOperationResult result = await rig.Manager.ReimageAsync(new ReimageRequest { RequestedBy = "admin" }, CancellationToken.None);

        Assert.True(result.Ok, result.Error);
        Assert.Equal("a1b2c3d4", rig.Pending!.HostVolumeSerial);
    }

    [Fact]
    public async Task Reimage_without_a_readable_volume_serial_still_arms_with_the_field_empty()
    {
        var rig = new RecoveryRig();

        RecoveryOperationResult result = await rig.Manager.ReimageAsync(new ReimageRequest { RequestedBy = "admin" }, CancellationToken.None);

        Assert.True(result.Ok, result.Error);
        Assert.Null(rig.Pending!.HostVolumeSerial);
    }

    [Fact]
    public async Task Reimage_on_a_bitlocker_volume_needs_a_confirmed_key_escrow_and_suspends_before_arming()
    {
        var rig = new RecoveryRig();
        rig.SystemInfo.BitLocker = new Dictionary<string, string> { ["C:"] = "on" };
        rig.BitLocker.OnSuspend = () => rig.Bcd.BootSequence.Count == 0;

        RecoveryOperationResult refused = await rig.Manager.ReimageAsync(new ReimageRequest(), CancellationToken.None);
        Assert.False(refused.Ok);
        Assert.Equal("key_escrow_not_confirmed", refused.Details!["reason"]);
        Assert.Null(rig.Pending);
        Assert.Empty(rig.BitLocker.Calls);
        Assert.Empty(rig.Bcd.BootSequence);

        RecoveryOperationResult result = await rig.Manager.ReimageAsync(new ReimageRequest { KeyEscrowConfirmed = true }, CancellationToken.None);

        Assert.True(result.Ok, result.Error);
        Assert.Equal(new[] { "suspend C:" }, rig.BitLocker.Calls.ToArray());
        Assert.True(rig.BitLocker.BootSequenceEmptyAtSuspend); // suspended first, armed second
        Assert.True(rig.Pending!.BitLocker.Suspended);
        Assert.Equal("on", rig.Pending.BitLocker.State);
        Assert.Single(rig.Bcd.BootSequence);
    }

    [Fact]
    public async Task A_failed_bitlocker_suspension_leaves_nothing_armed()
    {
        var rig = new RecoveryRig();
        rig.SystemInfo.BitLocker = new Dictionary<string, string> { ["C:"] = "on" };
        rig.BitLocker.FailSuspend = "manage-bde exited with 1";

        RecoveryOperationResult result = await rig.Manager.ReimageAsync(new ReimageRequest { KeyEscrowConfirmed = true }, CancellationToken.None);

        Assert.False(result.Ok);
        Assert.Equal(ErrorCodes.VerificationFailed, result.ErrorCode);
        Assert.Null(rig.Pending);
        Assert.Empty(rig.Bcd.BootSequence);
    }

    [Fact]
    public async Task A_boot_sequence_that_cannot_be_set_undoes_the_pending_file_and_the_bitlocker_suspension()
    {
        var rig = new RecoveryRig();
        rig.SystemInfo.BitLocker = new Dictionary<string, string> { ["C:"] = "on" };
        rig.Bcd.FailNext = "bcdedit failed";

        RecoveryOperationResult result = await rig.Manager.ReimageAsync(new ReimageRequest { KeyEscrowConfirmed = true }, CancellationToken.None);

        Assert.False(result.Ok);
        Assert.Null(rig.Pending);
        Assert.Equal(new[] { "suspend C:", "resume C:" }, rig.BitLocker.Calls.ToArray());
        Assert.Empty(rig.Bcd.BootSequence);
    }

    [Fact]
    public async Task A_recovery_boot_entry_that_cannot_be_created_refuses_before_anything_is_written()
    {
        var rig = new RecoveryRig();
        rig.Writer.Fail = "bcdedit /create failed";

        RecoveryOperationResult result = await rig.Manager.ReimageAsync(new ReimageRequest(), CancellationToken.None);

        Assert.False(result.Ok);
        Assert.Null(rig.Pending);
        Assert.Empty(rig.Bcd.BootSequence);
    }

    [Fact]
    public async Task Reimage_is_refused_when_a_hash_does_not_match_a_request_is_pending_or_input_is_invalid()
    {
        var rig = new RecoveryRig();
        rig.Host.Put(rig.Paths.ImagePath("base1"), "tampered");
        RecoveryOperationResult tampered = await rig.Manager.ReimageAsync(new ReimageRequest(), CancellationToken.None);
        Assert.False(tampered.Ok);
        Assert.Equal("baseline_hash", ((string[])tampered.Details!["failed_checks"]!).Single());
        Assert.Null(rig.Pending);

        rig = new RecoveryRig();
        Assert.True((await rig.Manager.ReimageAsync(new ReimageRequest(), CancellationToken.None)).Ok);
        RecoveryOperationResult second = await rig.Manager.ReimageAsync(new ReimageRequest(), CancellationToken.None);
        Assert.Equal("operation_pending", second.Details!["reason"]);

        rig = new RecoveryRig();
        Assert.Equal("volume_not_supported", (await rig.Manager.ReimageAsync(new ReimageRequest { Volume = "D:" }, CancellationToken.None)).Details!["reason"]);
        Assert.Equal("invalid_keep_path", (await rig.Manager.ReimageAsync(new ReimageRequest { KeepPaths = [@"..\Windows"] }, CancellationToken.None)).Details!["reason"]);
        Assert.Equal("invalid_baseline_id", (await rig.Manager.ReimageAsync(new ReimageRequest { BaselineId = @"..\x" }, CancellationToken.None)).Details!["reason"]);
        Assert.Equal("baseline_not_available", (await rig.Manager.ReimageAsync(new ReimageRequest { BaselineId = "nope" }, CancellationToken.None)).Details!["reason"]);
        Assert.Equal("invalid_bitlocker_unlock", (await rig.Manager.ReimageAsync(new ReimageRequest { BitLockerUnlock = "maybe" }, CancellationToken.None)).Details!["reason"]);
        Assert.Null(rig.Pending);
    }

    [Fact]
    public async Task Cancel_clears_only_the_recovery_boot_sequence_removes_the_request_and_resumes_bitlocker()
    {
        var rig = new RecoveryRig();
        rig.SystemInfo.BitLocker = new Dictionary<string, string> { ["C:"] = "on" };
        await rig.Manager.ReimageAsync(new ReimageRequest { KeyEscrowConfirmed = true }, CancellationToken.None);

        RecoveryOperationResult cancel = await rig.Manager.CancelAsync(CancellationToken.None);

        Assert.True(cancel.Ok);
        Assert.Empty(rig.Bcd.BootSequence);
        Assert.Null(rig.Pending);
        Assert.Contains("resume C:", rig.BitLocker.Calls);

        // a foreign boot sequence (the vhdx service-os one-time boot) is left alone
        rig.Bcd.BootSequence.Add(rig.WindowsEntry);
        RecoveryOperationResult again = await rig.Manager.CancelAsync(CancellationToken.None);
        Assert.True(again.Ok);
        Assert.Equal(new[] { rig.WindowsEntry }, rig.Bcd.BootSequence.ToArray());
    }

    [Fact]
    public async Task Boot_once_needs_only_a_verified_winpe_and_never_touches_bitlocker()
    {
        var rig = new RecoveryRig(withBaseline: false);
        rig.SystemInfo.BitLocker = new Dictionary<string, string> { ["C:"] = "on" };

        RecoveryOperationResult result = await rig.Manager.BootOnceAsync(new RecoveryBootOnceRequest { RequestedBy = "admin" }, CancellationToken.None);

        Assert.True(result.Ok, result.Error);
        Assert.Equal("boot_once", rig.Pending!.Op);
        Assert.Equal("recovery_key", rig.Pending.BitLocker.Unlock);
        Assert.Single(rig.Bcd.BootSequence);
        Assert.Empty(rig.BitLocker.Calls);

        var broken = new RecoveryRig(withBaseline: false);
        broken.Host.Put(broken.Paths.WinPeWim, "tampered");
        Assert.False((await broken.Manager.BootOnceAsync(new RecoveryBootOnceRequest(), CancellationToken.None)).Ok);
        Assert.Null(broken.Pending);
    }

    [Fact]
    public async Task Status_shows_the_armed_request_and_the_runner_result_is_reported_once()
    {
        var rig = new RecoveryRig();
        await rig.Manager.ReimageAsync(new ReimageRequest(), CancellationToken.None);

        RecoveryStatus armed = await rig.Manager.StatusAsync(CancellationToken.None);
        Assert.True(armed.BootSequenceArmed);
        Assert.Equal("reimage", armed.Pending!.Op);
        Assert.Single(armed.Baselines);
        Assert.Empty(armed.Problems);

        // the WinPE ran: one boot sequence consumed, result written with the request's nonce
        rig.Bcd.BootSequence.Clear();
        rig.Host.Put(rig.Paths.Result, "r", text: FreezeJson.Serialize(new RecoveryResult { Op = "reimage", Nonce = armed.Pending.Nonce, Ok = true, Message = "baseline applied", BaselineId = "base1", FinishedAt = rig.Clock.UtcNow }));
        RecoveryStatus done = await rig.Manager.StatusAsync(CancellationToken.None);
        Assert.False(done.BootSequenceArmed);
        Assert.True(done.LastResult!.Ok);
        Assert.Empty(done.Problems);

        RecoveryResult? first = rig.Manager.ConsumeResult();
        Assert.True(first!.Ok);
        Assert.Null(rig.Pending);
        Assert.Null(rig.Manager.ConsumeResult()); // reported once
        Assert.NotNull(rig.Manager.ReadResult()!.ReportedAt);
    }

    [Fact]
    public async Task A_failed_result_and_a_consumed_boot_sequence_are_reported_as_problems()
    {
        var rig = new RecoveryRig();
        await rig.Manager.ReimageAsync(new ReimageRequest(), CancellationToken.None);
        rig.Bcd.BootSequence.Clear(); // consumed, no result: the runner never ran or died

        RecoveryStatus status = await rig.Manager.StatusAsync(CancellationToken.None);
        Assert.Contains(status.Problems, p => p.Contains("not armed", StringComparison.Ordinal));

        rig.Host.Put(rig.Paths.Result, "r", text: FreezeJson.Serialize(new RecoveryResult { Op = "reimage", Ok = false, Message = "baseline image hash mismatch" }));
        Assert.Contains((await rig.Manager.StatusAsync(CancellationToken.None)).Problems, p => p.Contains("hash mismatch", StringComparison.Ordinal));
    }

    [Fact]
    public async Task Capture_dry_run_plans_and_a_real_capture_writes_image_hash_and_manifest_and_removes_the_snapshot()
    {
        var rig = new RecoveryRig(withBaseline: false);

        RecoveryOperationResult dry = await rig.Manager.CaptureAsync(new CaptureRequest { BaselineId = "gold1", DryRun = true }, CancellationToken.None);
        Assert.True(dry.Ok);
        Assert.Contains(dry.Steps, s => s.Name == "dism_capture" && s.Detail.Contains("\\DMSRecovery", StringComparison.Ordinal));
        Assert.Empty(rig.Shadow.Calls);

        RecoveryOperationResult result = await rig.Manager.CaptureAsync(new CaptureRequest { BaselineId = "gold1", RequestedBy = "admin" }, CancellationToken.None);

        Assert.True(result.Ok, result.Error);
        Assert.Equal(new[] { "create C:", "delete shadow-1" }, rig.Shadow.Calls.ToArray());
        BaselineManifest manifest = Assert.Single(rig.Manager.ListBaselines());
        Assert.Equal("gold1", manifest.Id);
        Assert.Equal("captured-sha", manifest.Sha256);
        Assert.Equal("C:", manifest.SourceVolume);
        Assert.Equal("0.6.0-preview", manifest.EngineVersion);

        RecoveryOperationResult duplicate = await rig.Manager.CaptureAsync(new CaptureRequest { BaselineId = "gold1" }, CancellationToken.None);
        Assert.Equal("baseline_exists", duplicate.Details!["reason"]);
        Assert.Equal("invalid_baseline_id", (await rig.Manager.CaptureAsync(new CaptureRequest { BaselineId = "a b" }, CancellationToken.None)).Details!["reason"]);
    }

    [Fact]
    public async Task A_failed_capture_removes_the_partial_image_and_still_deletes_the_snapshot()
    {
        var rig = new RecoveryRig(withBaseline: false);
        rig.Imaging.Fail = "DISM exited with 5";

        RecoveryOperationResult result = await rig.Manager.CaptureAsync(new CaptureRequest { BaselineId = "gold1" }, CancellationToken.None);

        Assert.False(result.Ok);
        Assert.Contains("delete shadow-1", rig.Shadow.Calls);
        Assert.Empty(rig.Manager.ListBaselines());
        Assert.False(rig.Host.FileExists(rig.Paths.ImagePath("gold1")));
    }

    [Fact]
    public async Task Build_winpe_refuses_without_an_adk_and_plans_the_documented_package_order_with_one()
    {
        var rig = new RecoveryRig(withWinPe: false);
        RecoveryOperationResult none = await rig.Manager.BuildWinPeAsync(true, null, null, CancellationToken.None);
        Assert.False(none.Ok);
        Assert.Equal("adk_not_installed", none.Details!["reason"]);

        rig.AddAdk();
        RecoveryOperationResult plan = await rig.Manager.BuildWinPeAsync(true, null, null, CancellationToken.None);
        Assert.True(plan.Ok, plan.Error);
        string[] added = plan.Steps.Where(s => s.Name.StartsWith("add_WinPE", StringComparison.Ordinal) && !s.Name.EndsWith("_en_us", StringComparison.Ordinal)).Select(s => s.Name).ToArray();
        Assert.Equal(new[] { "add_WinPE-WMI", "add_WinPE-NetFX", "add_WinPE-Scripting", "add_WinPE-PowerShell", "add_WinPE-StorageWMI", "add_WinPE-DismCmdlets", "add_WinPE-SecureStartup" }, added);
        Assert.True(Array.IndexOf(added, "add_WinPE-NetFX") > Array.IndexOf(added, "add_WinPE-WMI"));
        Assert.Contains(plan.Steps, s => s.Name == "unmount_commit");
        Assert.Empty(rig.Runner_.Requests); // a dry run runs nothing
    }

    [Fact]
    public async Task Build_winpe_runs_dism_through_the_process_runner_and_records_the_hash_of_the_result()
    {
        var rig = new RecoveryRig(withWinPe: false);
        rig.AddAdk();

        RecoveryOperationResult result = await rig.Manager.BuildWinPeAsync(false, "admin", null, CancellationToken.None);

        Assert.True(result.Ok, result.Error);
        string[] dism = rig.Runner_.Requests.Select(r => r.Describe()).ToArray();
        Assert.Contains(dism, d => d.Contains("/Mount-Image", StringComparison.Ordinal));
        Assert.Contains(dism, d => d.Contains("/Unmount-Image", StringComparison.Ordinal) && d.Contains("/Commit", StringComparison.Ordinal));
        Assert.All(rig.Runner_.Requests, r => Assert.StartsWith(RecoveryRig.Adk, r.FileName, StringComparison.OrdinalIgnoreCase)); // only the customer's ADK dism, nothing downloaded
        WinPeManifest manifest = rig.Manager.ReadWinPeManifest()!;
        Assert.Equal("adk-winpe", manifest.Sha256); // the fake host copies the ADK file; the manifest holds its hash
        Assert.Equal("admin", manifest.BuiltBy);
        Assert.Equal(WinPeBuilder.Packages, manifest.Packages);
        Assert.True(rig.Host.FileExists(rig.Paths.BootSdi));
        Assert.Contains("dms-recovery-loader.ps1", rig.Host.Files[Path.Combine(rig.Platform.ProgramDataDirectory, "DMS", "Freeze", "recovery-build", "mount", "Windows", "System32", "startnet.cmd")].Text);
        string dmsDir = Path.Combine(rig.Platform.ProgramDataDirectory, "DMS", "Freeze", "recovery-build", "mount", "Windows", "System32", "DMS");
        Assert.True(rig.Host.FileExists(Path.Combine(dmsDir, "dms-recovery-loader.ps1")));
        Assert.True(rig.Host.FileExists(Path.Combine(dmsDir, "dms-recovery-runner.ps1")));
    }

    [Fact]
    public async Task A_failing_dism_step_unmounts_and_discards_the_image()
    {
        var rig = new RecoveryRig(withWinPe: false);
        rig.AddAdk();
        rig.Runner_.When(r => r.Describe().Contains("WinPE-PowerShell.cab", StringComparison.Ordinal), new ProcessResult(50, "failed", string.Empty));

        RecoveryOperationResult result = await rig.Manager.BuildWinPeAsync(false, null, null, CancellationToken.None);

        Assert.False(result.Ok);
        Assert.Contains(result.Steps, s => s.Name == "unmount_discard");
        Assert.Contains(rig.Runner_.Requests, r => r.Describe().Contains("/Unmount-Image", StringComparison.Ordinal) && r.Describe().Contains("/Discard", StringComparison.Ordinal));
        Assert.False(rig.Host.FileExists(rig.Paths.WinPeManifest));
    }

    [Fact]
    public void The_runner_script_template_and_the_catalog_entry_exist()
    {
        Assert.Equal(ProviderStability.Experimental, ProviderCatalog.Find("recovery")!.Stability);
        Assert.False(ProviderCatalog.Find("recovery")!.AutoEligible);
        string? dir = AppContext.BaseDirectory;
        string? root = null;
        while (dir is not null && root is null)
        {
            if (File.Exists(Path.Combine(dir, "Dms.Freeze.sln")))
            {
                root = dir;
            }

            dir = Path.GetDirectoryName(dir);
        }

        Assert.NotNull(root);
        string script = File.ReadAllText(Path.Combine(root!, "recovery", "winpe", "dms-recovery-runner.ps1"));
        Assert.Contains("PILOT", script, StringComparison.Ordinal);
        Assert.Contains("Apply-Image", script, StringComparison.Ordinal);
        Assert.Contains("Invoke-Personalize", script, StringComparison.Ordinal);
        string loader = File.ReadAllText(Path.Combine(root!, "recovery", "winpe", "dms-recovery-loader.ps1"));
        Assert.Contains("runner_sha256", loader, StringComparison.Ordinal);
    }
}

public sealed class ConsoleRecoveryOpsTests
{
    private static (ConsoleApp App, FakeConsoleIo Io, RecoveryRig Rig) Create()
    {
        var rig = new RecoveryRig();
        var io = new FakeConsoleIo();
        return (new ConsoleApp(io, null, null, null, () => rig.Manager), io, rig);
    }

    private static Task<int> Run(ConsoleApp app, params string[] args) => app.RunAsync(args, CancellationToken.None);

    [Fact]
    public async Task Preflight_prints_the_checks_and_json()
    {
        (ConsoleApp app, FakeConsoleIo io, _) = Create();

        Assert.Equal(0, await Run(app, "recovery", "preflight"));
        Assert.Contains("[pass   ] winpe_hash", io.Output, StringComparison.Ordinal);
        Assert.Contains("Re-image: possible", io.Output, StringComparison.Ordinal);
        Assert.Contains("Experimental, lab only", io.Output, StringComparison.Ordinal);

        Assert.Equal(0, await Run(app, "recovery", "preflight", "--json"));
        Assert.Contains("\"can_reimage\": true", io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Golden_image_verbs_import_and_arm_with_the_personalization_and_answer_in_json()
    {
        (ConsoleApp app, FakeConsoleIo io, RecoveryRig rig) = Create();
        string sha = new('c', 64);
        rig.Host.Put(@"C:\stage\g.wim", sha, 5_000_000_000);
        rig.Host.Put(RecoveryRig.Runner, "runner-sha");
        rig.Host.Put(@"C:\stage\unattend.xml", "u", text: "<unattend/>");
        rig.Host.Put(@"C:\stage\boot\imaging-bootstrap.ps1", "b");

        int imported = await Run(app, "recovery", "import-image", "--file", @"C:\stage\g.wim", "--id", "g7", "--sha256", sha, "--index", "2", "--generalized", "--json");
        Assert.True(imported == 0, io.Output + io.Errors);
        Assert.Contains("\"ok\": true", io.Output, StringComparison.Ordinal);

        int armed = await Run(app, "recovery", "reimage", "--baseline", "g7", "--unattend", @"C:\stage\unattend.xml", "--bootstrap", @"C:\stage\boot",
            "--bootex", "--marker", "image_id=img-1;version=7", "--require-bitlocker-off", "--json");
        Assert.True(armed == 0, io.Output + io.Errors);
        PendingOp pending = rig.Pending!;
        Assert.True(pending.Personalize!.BootEx);
        Assert.Equal("7", pending.Personalize.Marker["version"]);
        Assert.Equal(2, pending.ImageIndex);

        Assert.NotEqual(0, await Run(app, "recovery", "import-image", "--file", @"C:\stage\none.wim", "--id", "g8", "--sha256", sha, "--json"));
        Assert.Contains("\"ok\": false", io.Output, StringComparison.Ordinal);
    }

    [Fact]
    public async Task Reimage_dry_run_prints_the_plan_exits_zero_and_changes_nothing()
    {
        (ConsoleApp app, FakeConsoleIo io, RecoveryRig rig) = Create();

        Assert.Equal(0, await Run(app, "recovery", "reimage", "--dry-run"));

        Assert.Contains("DRY RUN: nothing is changed.", io.Output, StringComparison.Ordinal);
        Assert.Contains("[planned ] arm_boot_sequence", io.Output, StringComparison.Ordinal);
        Assert.Null(rig.Pending);
        Assert.Empty(rig.Bcd.BootSequence);
    }

    [Fact]
    public async Task Reimage_arms_status_shows_it_and_cancel_undoes_it()
    {
        (ConsoleApp app, FakeConsoleIo io, RecoveryRig rig) = Create();

        Assert.Equal(0, await Run(app, "recovery", "reimage"));
        Assert.Contains("ARMED", io.Output, StringComparison.Ordinal);
        Assert.NotNull(rig.Pending);

        Assert.Equal(0, await Run(app, "recovery", "status"));
        Assert.Contains("one-time boot ARMED", io.Output, StringComparison.Ordinal);

        Assert.Equal(0, await Run(app, "recovery", "cancel"));
        Assert.Null(rig.Pending);
        Assert.Empty(rig.Bcd.BootSequence);
    }

    [Fact]
    public async Task Refusals_exit_with_the_refused_code_and_unknown_options_are_usage_errors()
    {
        (ConsoleApp app, FakeConsoleIo io, RecoveryRig rig) = Create();
        rig.SystemInfo.BitLocker = new Dictionary<string, string> { ["C:"] = "on" };

        Assert.Equal(1, await Run(app, "recovery", "reimage"));
        Assert.Contains("key escrow", io.Errors, StringComparison.Ordinal);
        Assert.Equal(2, await Run(app, "recovery", "reimage", "--wipe-everything"));
        Assert.Equal(2, await Run(app, "recovery", "capture"));
        Assert.Equal(0, await Run(app, "recovery", "capture", "gold2", "--dry-run"));
    }

    [Fact]
    public async Task The_existing_challenge_and_redeem_subcommands_keep_working_and_help_lists_the_new_ones()
    {
        (ConsoleApp app, FakeConsoleIo io, _) = Create();

        Assert.Equal(0, await Run(app, "help", "recovery"));
        Assert.Contains("recovery build-winpe", io.Output, StringComparison.Ordinal);
        Assert.Contains("recovery challenge <purpose>", io.Output, StringComparison.Ordinal);
        Assert.Equal(2, await Run(app, "recovery"));
    }
}
