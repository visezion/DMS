using Dms.Agent.Core.Protection;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>
/// Which changes are discarded at the next restart. With the native provider only the frozen volumes revert: a frozen data volume (E:) leaves the
/// system volume writable, so engine installs, software installs and the agent's own removal are not lost (seen on the lab VM, 2026-11-30, where
/// an engine upgrade was refused although only E: was frozen).
/// </summary>
public class ProtectionSnapshotTests
{
    private static readonly string SystemDrive = (Path.GetPathRoot(Environment.SystemDirectory) ?? "C:\\").TrimEnd('\\');

    private static ProtectionSnapshot Snapshot(EffectiveState state, params VolumeReport[] volumes) =>
        ProtectionSnapshot.From(new ProtectionReport { EffectiveState = state, Volumes = volumes.ToList() }, DateTimeOffset.UnixEpoch);

    [Fact]
    public void A_frozen_data_volume_does_not_discard_changes_on_the_system_volume()
    {
        ProtectionSnapshot snapshot = Snapshot(EffectiveState.Protected,
            new VolumeReport { Volume = SystemDrive, ProtectedCurrent = false, IsSystem = true },
            new VolumeReport { Volume = "E:", ProtectedCurrent = true, IsSystem = false });

        Assert.True(snapshot.ProtectedInCurrentSession);
        Assert.False(snapshot.SystemVolumeChangesDiscarded);
    }

    [Fact]
    public void A_frozen_system_volume_discards_its_changes()
    {
        ProtectionSnapshot snapshot = Snapshot(EffectiveState.Protected,
            new VolumeReport { Volume = SystemDrive, ProtectedCurrent = true, IsSystem = true });

        Assert.True(snapshot.SystemVolumeChangesDiscarded);
    }

    [Fact]
    public void Without_is_system_the_system_drive_letter_identifies_the_system_volume()
    {
        ProtectionSnapshot snapshot = Snapshot(EffectiveState.Partial,
            new VolumeReport { Volume = SystemDrive, ProtectedCurrent = false },
            new VolumeReport { Volume = "E:", ProtectedCurrent = true });

        Assert.False(snapshot.SystemVolumeChangesDiscarded);
    }

    [Fact]
    public void When_the_system_volume_is_not_reported_the_answer_stays_conservative()
    {
        Assert.True(Snapshot(EffectiveState.Protected).SystemVolumeChangesDiscarded);
        Assert.True(Snapshot(EffectiveState.Protected, new VolumeReport { Volume = "E:", ProtectedCurrent = true }).SystemVolumeChangesDiscarded);
        Assert.True(Snapshot(EffectiveState.Protected, new VolumeReport { Volume = SystemDrive, ProtectedCurrent = null }).SystemVolumeChangesDiscarded);
        Assert.False(Snapshot(EffectiveState.Unprotected, new VolumeReport { Volume = SystemDrive, ProtectedCurrent = false }).SystemVolumeChangesDiscarded);
    }

    // ----- the vhdx provider: the layout Windows runs from decides what is protected, whatever is configured -----

    private static ProtectionReport VhdxReport(string session, bool? systemProtected, EffectiveState state) => new()
    {
        EffectiveState = state,
        ActiveProvider = "vhdx",
        RequestedMode = null, // never configured
        Volumes = [new VolumeReport { Volume = SystemDrive, ProtectedCurrent = systemProtected, ProtectedNext = systemProtected, IsSystem = true }],
        Boot = new BootReport { BootedFrom = session == "frozen" ? "child_a" : session == "transition" ? "transition" : "thaw", Session = session },
    };

    [Theory]
    [InlineData("frozen")]
    [InlineData("transition")]
    public void An_unconfigured_device_booted_from_a_dms_frozen_or_transition_disk_discards_system_changes(string session)
    {
        ProtectionSnapshot snapshot = ProtectionSnapshot.From(VhdxReport(session, true, EffectiveState.Protected), DateTimeOffset.UnixEpoch);

        Assert.True(snapshot.SystemVolumeChangesDiscarded);
        Assert.Null(snapshot.RequestedMode);
        Assert.False(snapshot.MaintenanceActive);
    }

    [Fact]
    public void A_dms_thaw_session_keeps_system_changes_so_an_engine_install_is_allowed_there()
    {
        ProtectionSnapshot snapshot = ProtectionSnapshot.From(VhdxReport("thaw", false, EffectiveState.Unprotected), DateTimeOffset.UnixEpoch);
        Assert.False(snapshot.SystemVolumeChangesDiscarded);
    }
}
