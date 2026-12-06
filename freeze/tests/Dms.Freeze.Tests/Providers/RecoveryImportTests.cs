using Dms.Freeze.Core;
using Dms.Freeze.Core.Providers.Recovery;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Providers;

/// <summary>
/// Golden images on the engine side: importing a centrally built image or WinPE (verified against the signed hash and pinned), the
/// personalization a generalized image needs, the staged runner, and the physical host volume of a PC that boots from a VHDX.
/// </summary>
public sealed class RecoveryImportTests
{
    private static readonly string Sha = new('a', 64);
    private static readonly string OtherSha = new('b', 64);

    private static RecoveryOperationResult Import(RecoveryRig rig, string id, string sha, string? fileSha = null, bool generalized = true)
    {
        string source = @"C:\Program Files\DMS Agent\imaging-staging\" + id + ".wim";
        rig.Host.Put(source, fileSha ?? sha, 6_000_000_000);
        return rig.Manager.ImportImageAsync(new ImportImageRequest { Id = id, SourcePath = source, Sha256 = sha, ImageIndex = 3, ImageName = "Windows 11 Education", Generalized = generalized }, CancellationToken.None).Result;
    }

    private static PersonalizeRequest Personalize(RecoveryRig rig, bool withBootstrap = true)
    {
        rig.Host.Put(@"C:\Program Files\DMS Agent\imaging-staging\unattend.xml", "u", text: "<unattend/>");
        if (withBootstrap)
        {
            rig.Host.Put(@"C:\Program Files\DMS Agent\imaging-staging\bootstrap\imaging-bootstrap.ps1", "b");
            rig.Host.Put(@"C:\Program Files\DMS Agent\imaging-staging\bootstrap\agent.msi", "msi");
        }

        rig.Host.Put(@"C:\Program Files\DMS Agent\imaging-staging\drivers\net\e1d.inf", "inf");
        return new PersonalizeRequest
        {
            UnattendPath = @"C:\Program Files\DMS Agent\imaging-staging\unattend.xml",
            BootstrapDirectory = @"C:\Program Files\DMS Agent\imaging-staging\bootstrap",
            DriversDirectory = @"C:\Program Files\DMS Agent\imaging-staging\drivers",
            BootEx = true,
            Marker = new Dictionary<string, string> { ["image_id"] = "img-1", ["version"] = "4", ["bad key!"] = "dropped" },
        };
    }

    [Fact]
    public void An_imported_image_is_moved_verified_pinned_and_described()
    {
        var rig = new RecoveryRig(withBaseline: false);
        RecoveryOperationResult result = Import(rig, "g4", Sha);

        Assert.True(result.Ok, result.Error);
        Assert.True(rig.Host.FileExists(rig.Paths.ImagePath("g4")));
        Assert.False(rig.Host.FileExists(@"C:\Program Files\DMS Agent\imaging-staging\g4.wim"));
        BaselineManifest manifest = rig.Manager.ListBaselines().Single();
        Assert.True(manifest.Generalized);
        Assert.Equal("import", manifest.Origin);
        Assert.Equal(3, manifest.ImageIndex);
        Assert.Equal(Sha, rig.Manager.ReadPins().Images["g4"]);
    }

    [Fact]
    public void An_image_that_does_not_match_the_signed_hash_is_deleted_and_refused()
    {
        var rig = new RecoveryRig(withBaseline: false);
        RecoveryOperationResult result = Import(rig, "g4", Sha, fileSha: OtherSha);

        Assert.False(result.Ok);
        Assert.Equal(ErrorCodes.VerificationFailed, result.ErrorCode);
        Assert.False(rig.Host.FileExists(rig.Paths.ImagePath("g4")));
        Assert.Empty(rig.Manager.ListBaselines());
        Assert.Empty(rig.Manager.ReadPins().Images);
    }

    [Fact]
    public void Importing_again_is_idempotent_and_another_hash_under_the_same_id_is_refused()
    {
        var rig = new RecoveryRig(withBaseline: false);
        Assert.True(Import(rig, "g4", Sha).Ok);
        Assert.True(Import(rig, "g4", Sha).Ok);

        RecoveryOperationResult conflict = Import(rig, "g4", OtherSha);
        Assert.False(conflict.Ok);
        Assert.Equal("baseline_exists", conflict.Details!["reason"]);
    }

    [Fact]
    public void A_new_import_replaces_the_older_imported_image_but_never_a_capture()
    {
        var rig = new RecoveryRig(withBaseline: false);
        rig.AddBaseline("mycapture");
        Assert.True(Import(rig, "g3", Sha).Ok);
        rig.Clock.Advance(TimeSpan.FromMinutes(5));
        Assert.True(Import(rig, "g4", OtherSha).Ok);

        Assert.False(rig.Host.FileExists(rig.Paths.ImagePath("g3")));
        Assert.True(rig.Host.FileExists(rig.Paths.ImagePath("g4")));
        Assert.True(rig.Host.FileExists(rig.Paths.ImagePath("mycapture")));
        Assert.False(rig.Manager.ReadPins().Images.ContainsKey("g3"));
    }

    [Fact]
    public async Task A_manifest_rewritten_next_to_its_file_does_not_beat_the_pin()
    {
        var rig = new RecoveryRig(withBaseline: false);
        Assert.True(Import(rig, "g4", Sha).Ok);
        // Someone with write access to \DMSRecovery swaps the image and rewrites its manifest to match.
        rig.AddBaseline("g4", imageSha: OtherSha, manifestSha: OtherSha);

        RecoveryPreflight pre = await rig.Manager.PreflightAsync(CancellationToken.None);
        Assert.False(pre.CanReimage);
        Assert.Contains(pre.Checks, c => c.Id == "baseline_hash" && c.Blocking && c.Detail.Contains("pinned", StringComparison.Ordinal));
    }

    [Fact]
    public async Task A_generalized_image_needs_its_personalization_and_a_capture_refuses_one()
    {
        var rig = new RecoveryRig(withBaseline: false);
        Assert.True(Import(rig, "g4", Sha).Ok);

        RecoveryOperationResult missing = await rig.Manager.ReimageAsync(new ReimageRequest { BaselineId = "g4" }, CancellationToken.None);
        Assert.Equal("personalize_required", missing.Details!["reason"]);

        RecoveryOperationResult noBootstrap = await rig.Manager.ReimageAsync(new ReimageRequest { BaselineId = "g4", Personalize = Personalize(rig, withBootstrap: false) }, CancellationToken.None);
        Assert.Equal("bootstrap_missing", noBootstrap.Details!["reason"]);

        rig.AddBaseline("mycapture");
        RecoveryOperationResult capture = await rig.Manager.ReimageAsync(new ReimageRequest { BaselineId = "mycapture", Personalize = Personalize(rig) }, CancellationToken.None);
        Assert.Equal("personalize_not_allowed", capture.Details!["reason"]);
        Assert.Null(rig.Pending);
    }

    [Fact]
    public async Task A_golden_image_request_stages_the_personalization_and_the_current_runner()
    {
        var rig = new RecoveryRig(withBaseline: false);
        rig.Host.Put(RecoveryRig.Runner, "runner-sha");
        Assert.True(Import(rig, "g4", Sha).Ok);

        RecoveryOperationResult result = await rig.Manager.ReimageAsync(new ReimageRequest { BaselineId = "g4", Personalize = Personalize(rig), RequireBitLockerOff = true }, CancellationToken.None);

        Assert.True(result.Ok, result.Error);
        PendingOp pending = rig.Pending!;
        Assert.Equal(Sha, pending.BaselineSha256);
        Assert.Equal(3, pending.ImageIndex);
        Assert.Equal("runner-sha", pending.RunnerSha256);
        Assert.True(rig.Host.FileExists(rig.Paths.RunnerScript));
        Assert.Equal(@"stage\unattend.xml", pending.Personalize!.Unattend);
        Assert.Equal(@"stage\bootstrap", pending.Personalize.Bootstrap);
        Assert.Equal(@"stage\drivers", pending.Personalize.Drivers);
        Assert.True(pending.Personalize.BootEx);
        Assert.Equal(new[] { "image_id", "version" }, pending.Personalize.Marker.Keys.OrderBy(k => k));
        Assert.True(rig.Host.FileExists(rig.Paths.StageDirectory + @"\unattend.xml"));
        Assert.True(rig.Host.FileExists(rig.Paths.StageDirectory + @"\bootstrap\imaging-bootstrap.ps1"));
        Assert.True(rig.Host.FileExists(rig.Paths.StageDirectory + @"\drivers\net\e1d.inf"));

        // Cancel removes the request and the stage (it holds the offline domain join data).
        RecoveryOperationResult cancel = await rig.Manager.CancelAsync(CancellationToken.None);
        Assert.True(cancel.Ok, cancel.Error);
        Assert.Null(rig.Pending);
        Assert.False(rig.Host.FileExists(rig.Paths.StageDirectory + @"\unattend.xml"));
    }

    [Fact]
    public async Task Without_the_current_runner_a_golden_image_request_fails_and_leaves_nothing_behind()
    {
        var rig = new RecoveryRig(withBaseline: false);
        Assert.True(Import(rig, "g4", Sha).Ok);

        RecoveryOperationResult result = await rig.Manager.ReimageAsync(new ReimageRequest { BaselineId = "g4", Personalize = Personalize(rig) }, CancellationToken.None);

        Assert.False(result.Ok);
        Assert.Equal("stage_runner", result.Details!["reason"]);
        Assert.Null(rig.Pending);
        Assert.False(rig.Host.FileExists(rig.Paths.StageDirectory + @"\unattend.xml"));
        Assert.Empty(rig.Bcd.BootSequence);
    }

    [Fact]
    public async Task BitLocker_must_be_off_when_the_request_says_so()
    {
        var rig = new RecoveryRig(withBaseline: false);
        rig.Host.Put(RecoveryRig.Runner, "runner-sha");
        Assert.True(Import(rig, "g4", Sha).Ok);
        rig.SystemInfo.BitLocker = new Dictionary<string, string> { ["C:"] = "on" };

        RecoveryOperationResult result = await rig.Manager.ReimageAsync(new ReimageRequest { BaselineId = "g4", Personalize = Personalize(rig), RequireBitLockerOff = true }, CancellationToken.None);

        Assert.Equal("bitlocker_on", result.Details!["reason"]);
        Assert.Null(rig.Pending);
    }

    [Fact]
    public async Task A_winpe_from_the_server_is_verified_and_pinned_and_never_swapped_under_an_armed_boot()
    {
        var rig = new RecoveryRig(withWinPe: false);
        rig.Host.Put(@"C:\staging\boot.wim", Sha, 450_000_000);
        rig.Host.Put(@"C:\staging\boot.sdi", OtherSha, 3_000_000);

        RecoveryOperationResult wrong = await rig.Manager.ImportWinPeAsync(new ImportWinPeRequest { WimPath = @"C:\staging\boot.wim", WimSha256 = OtherSha, SdiPath = @"C:\staging\boot.sdi", SdiSha256 = OtherSha }, CancellationToken.None);
        Assert.False(wrong.Ok);

        RecoveryOperationResult ok = await rig.Manager.ImportWinPeAsync(new ImportWinPeRequest { WimPath = @"C:\staging\boot.wim", WimSha256 = Sha, SdiPath = @"C:\staging\boot.sdi", SdiSha256 = OtherSha }, CancellationToken.None);
        Assert.True(ok.Ok, ok.Error);
        Assert.Equal(Sha, rig.Manager.ReadWinPeManifest()!.Sha256);
        Assert.Equal(Sha, rig.Manager.ReadPins().WinPeSha256);

        Assert.True((await rig.Manager.BootOnceAsync(new RecoveryBootOnceRequest(), CancellationToken.None)).Ok);
        rig.Host.Put(@"C:\staging\boot2.wim", OtherSha);
        rig.Host.Put(@"C:\staging\boot2.sdi", OtherSha);
        RecoveryOperationResult busy = await rig.Manager.ImportWinPeAsync(new ImportWinPeRequest { WimPath = @"C:\staging\boot2.wim", WimSha256 = OtherSha, SdiPath = @"C:\staging\boot2.sdi", SdiSha256 = OtherSha }, CancellationToken.None);
        Assert.Equal("operation_pending", busy.Details!["reason"]);
    }

    [Fact]
    public void On_a_pc_that_boots_from_a_vhdx_the_recovery_folder_lives_on_the_physical_host_volume()
    {
        var rig = new RecoveryRig(withWinPe: false, withBaseline: false);
        rig.Host.Put(@"D:\DMSNative\provision.json", "p", text: "{\"host_volume\":\"C:\"}");
        var manager = new RecoveryManager(rig.Host, rig.Bcd, rig.Writer, rig.BitLocker, rig.SystemInfo, rig.Platform, rig.Clock, rig.Runner_, rig.Shadow, rig.Imaging);

        Assert.Equal("D:", manager.Paths.HostVolume);
        Assert.Equal(@"D:\DMSRecovery\pending-op.json", manager.Paths.PendingOp);
    }
}
