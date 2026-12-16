using System.Text.Json;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Maintenance;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>
/// On a PC protected by the vhdx or native provider the ENGINE turns <c>C:\ProgramData\DMS\Agent\state</c> into a junction into the host
/// volume. The agent accepts exactly that link, and only while the engine reports it durable and the junction and its target are admin-only,
/// local folders; everything else on the path stays refused (a standard user can plant a junction under ProgramData).
/// </summary>
public sealed class TrustedStateLinkTests : IDisposable
{
    private const string System = "S-1-5-18";
    private const string Admins = "S-1-5-32-544";
    private const string Users = "S-1-5-32-545";
    private const int FullControl = 0x1F01FF;
    private const int ReadOnly = 0x1200A9;
    private const int Write = 0x2 | 0x4;

    private readonly string _root = Path.Combine(Path.GetTempPath(), "dms-statelink-tests", Guid.NewGuid().ToString("N"));
    private readonly List<string> _junctions = [];

    public TrustedStateLinkTests()
    {
        Directory.CreateDirectory(_root);
    }

    private string StateDirectory => Path.Combine(_root, "DMS", "Agent", "state");

    private string PersistTarget => Path.Combine(_root, "persist", "agent", "state");

    private static StateAcl AdminOnly() => new(Admins, true, [new StateAclEntry(System, FullControl), new StateAclEntry(Admins, FullControl), new StateAclEntry("S-1-3-0", FullControl)]);

    private static StateAcl With(string sid, int mask, string owner = Admins) =>
        new(owner, true, [new StateAclEntry(System, FullControl), new StateAclEntry(Admins, FullControl), new StateAclEntry(sid, mask)]);

    private void MakeEngineLink(string link, string target)
    {
        TestLinks.MakeJunction(link, target);
        _junctions.Add(link);
    }

    private TrustedStateLink Policy(IReadOnlyList<string>? durable, FakeLinkSystem? system = null) =>
        new(StateDirectory, () => durable, system ?? new FakeLinkSystem(AdminOnly(), AdminOnly()));

    private static MaintenanceState NewState() => new()
    {
        MaintenanceId = Envelopes.NewId(),
        CommandId = Envelopes.NewId(),
        SignedCommand = JsonSerializer.SerializeToElement(new { }),
    };

    private static string[] FilesUnder(string directory) =>
        Directory.Exists(directory) ? Directory.EnumerateFiles(directory, "*", SearchOption.AllDirectories).ToArray() : [];

    [Fact]
    public void TheEngineMadeStateLink_ReportedDurableAndAdminOnly_LetsTheMaintenanceStateAndTheJournalWrite()
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        TrustedStateLink policy = Policy([StateDirectory]);

        var store = new MaintenanceStateStore(Path.Combine(StateDirectory, "maintenance"), null, policy.Allows);
        MaintenanceState state = NewState();
        store.Save(state);
        var journal = new ProtectionCommandJournal(Path.Combine(StateDirectory, "commands"), null, null, policy.Allows);
        journal.Begin("power_action", "c1");

        Assert.Equal(state.MaintenanceId, store.Load()!.MaintenanceId);
        Assert.NotNull(journal.Find("power_action", "c1"));
        Assert.True(File.Exists(Path.Combine(PersistTarget, "maintenance", "active.json"))); // it really went to the persist folder
        Assert.True(File.Exists(Path.Combine(PersistTarget, "commands", "journal.json")));
    }

    [Fact]
    public void ADurableFolderAboveTheStateDirectory_CoversIt()
    {
        MakeEngineLink(StateDirectory, PersistTarget);

        Assert.True(Policy([Path.Combine(_root, "DMS")]).Allows(new DirectoryInfo(StateDirectory)));
        Assert.False(Policy([StateDirectory + "x"]).Allows(new DirectoryInfo(StateDirectory))); // a longer name is not a parent
        Assert.False(Policy([Path.Combine(_root, "DMS", "Agent", "state", "maintenance")]).Allows(new DirectoryInfo(StateDirectory))); // a child does not cover it
    }

    [Theory]
    [InlineData(false)]
    [InlineData(true)]
    public void ALinkTheEngineDoesNotReportDurable_IsRefused_AndNothingIsWrittenBehindIt(bool reportAbsent)
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        TrustedStateLink policy = Policy(reportAbsent ? null : [Path.Combine(_root, "somewhere", "else")]);

        var store = new MaintenanceStateStore(Path.Combine(StateDirectory, "maintenance"), null, policy.Allows);
        IOException refused = Assert.Throws<IOException>(() => store.Save(NewState()));
        Assert.Contains("durable_paths_current", refused.Message); // the job result says which condition failed
        var journal = new ProtectionCommandJournal(Path.Combine(StateDirectory, "commands"), null, null, policy.Allows);
        Assert.Throws<IOException>(() => journal.Begin("power_action", "c1"));

        Assert.Empty(FilesUnder(PersistTarget));
    }

    [Theory]
    [InlineData("link-users-write", true)]
    [InlineData("target-users-write", false)]
    public void ADurableLinkWhoseJunctionOrTargetLetsUsersChangeIt_IsRefused_WhenTheLinkCannotBeLocked(string name, bool onLink)
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        StateAcl bad = With(Users, name.Contains("link") ? 0x10000 /* delete */ : Write);
        var system = onLink ? new FakeLinkSystem(bad, AdminOnly()) { CanLock = false } : new FakeLinkSystem(AdminOnly(), bad);
        TrustedStateLink policy = Policy([StateDirectory], system);

        var store = new MaintenanceStateStore(Path.Combine(StateDirectory, "maintenance"), null, policy.Allows);

        IOException refused = Assert.Throws<IOException>(() => store.Save(NewState()));
        Assert.Contains(onLink ? "could not be locked" : "target", refused.Message);
        Assert.Empty(FilesUnder(PersistTarget));
        Assert.Equal(onLink, system.Locks > 0); // a link whose target is not admin-only is never touched
    }

    [Theory]
    [InlineData(0x2 | 0x4 | 0x10 | 0x100)] // what C:\ProgramData passes on to Users: write data, append, write EA, write attributes (found on TESTPC)
    [InlineData(0x10000)] // delete
    public void TheEngineMadeLink_WithTheRulesItInheritedFromProgramData_IsLocked_ThenAccepted(int usersRights)
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        var system = new FakeLinkSystem(With(Users, usersRights), AdminOnly());
        TrustedStateLink policy = Policy([StateDirectory], system);

        new MaintenanceStateStore(Path.Combine(StateDirectory, "maintenance"), null, policy.Allows).Save(NewState());

        Assert.Equal(1, system.Locks);
        Assert.NotEmpty(FilesUnder(PersistTarget));
    }

    [Fact]
    public void ALinkNotOwnedByAnAdministrator_IsNeverLocked_OrAccepted()
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        var system = new FakeLinkSystem(With(Users, Write, owner: Users), AdminOnly());

        Assert.Contains("not owned", Policy([StateDirectory], system).Refusal(new DirectoryInfo(StateDirectory)));
        Assert.Equal(0, system.Locks);
    }

    [Fact]
    public void TheLinkIsLockedBeforeItsTargetIsRead_SoTheCheckedTargetIsTheOneWritesGoTo()
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        var system = new FakeLinkSystem(With(Users, Write), AdminOnly());

        Assert.Null(Policy([StateDirectory], system).Refusal(new DirectoryInfo(StateDirectory)));

        int locked = system.Calls.IndexOf("lock");
        int targetRead = system.Calls.FindIndex(c => c.Equals(PersistTarget, StringComparison.OrdinalIgnoreCase));
        Assert.True(locked >= 0 && targetRead > locked, string.Join(", ", system.Calls));
    }

    [Theory]
    [InlineData(0)] // C:\ProgramData\DMS\Agent
    [InlineData(1)] // C:\ProgramData\DMS
    public void AParentFolderThatSomeoneElseOwnsOrCanSwapEntriesIn_IsRefused_AndTheLinkIsNeverLocked(int level)
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        string parent = level == 0 ? Path.GetDirectoryName(StateDirectory)! : Path.GetDirectoryName(Path.GetDirectoryName(StateDirectory))!;
        foreach (StateAcl bad in new[] { With(Admins, FullControl, owner: Users), With(Users, 0x40 /* delete child */), With(Users, 0x40000 /* change permissions */) })
        {
            var system = new FakeLinkSystem(With(Users, Write), AdminOnly());
            system.ByPath[parent] = bad;

            Assert.Contains(parent, Policy([StateDirectory], system).Refusal(new DirectoryInfo(StateDirectory)));
            Assert.Equal(0, system.Locks);
        }

        var fine = new FakeLinkSystem(AdminOnly(), AdminOnly());
        fine.ByPath[parent] = With(Users, Write); // creating new entries (what C:\ProgramData lets Users do) cannot replace the link
        Assert.True(Policy([StateDirectory], fine).Allows(new DirectoryInfo(StateDirectory)));
    }

    [Fact]
    public void ALinkToAnAdminOnlyFolderThatIsNotTheEnginesAgentStateFolder_IsRefused()
    {
        MakeEngineLink(StateDirectory, Path.Combine(_root, "persist", "something", "else"));

        Assert.Contains("agent", Policy([StateDirectory]).Refusal(new DirectoryInfo(StateDirectory)));
    }

    [Fact]
    public void ALinkTheEngineDoesNotReportDurable_IsNeverLocked()
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        var system = new FakeLinkSystem(With(Users, Write), AdminOnly());

        Assert.False(Policy(null, system).Allows(new DirectoryInfo(StateDirectory)));
        Assert.Equal(0, system.Locks);
    }

    [Fact]
    public void RightsThatOnlyReadOrThatBelongToAdministrators_AreFine_ButAnOwnerThatIsNotAnAdministratorIsNot()
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        var directory = new DirectoryInfo(StateDirectory);

        Assert.True(Policy([StateDirectory], new FakeLinkSystem(AdminOnly(), With(Users, ReadOnly))).Allows(directory));
        Assert.False(Policy([StateDirectory], new FakeLinkSystem(With(Users, Write), AdminOnly()) { CanLock = false }).Allows(directory)); // write data on the link itself can re-aim it
        Assert.False(Policy([StateDirectory], new FakeLinkSystem(AdminOnly(), With(Users, 0x40000000 /* generic write */))).Allows(directory));
        Assert.False(Policy([StateDirectory], new FakeLinkSystem(AdminOnly(), With(Users, 0x10000000 /* generic all */))).Allows(directory));
        Assert.False(Policy([StateDirectory], new FakeLinkSystem(AdminOnly(), With(Users, 0x40000 /* change permissions */))).Allows(directory));
        Assert.False(Policy([StateDirectory], new FakeLinkSystem(AdminOnly(), With(Users, 0x80000 /* take ownership */))).Allows(directory));
        Assert.False(Policy([StateDirectory], new FakeLinkSystem(AdminOnly(), With(Admins, FullControl, owner: Users))).Allows(directory));
        Assert.False(Policy([StateDirectory], new FakeLinkSystem(AdminOnly(), new StateAcl(Admins, HasDacl: false, []))).Allows(directory)); // no DACL = everybody
        Assert.False(Policy([StateDirectory], new FakeLinkSystem(AdminOnly(), null)).Allows(directory)); // unreadable
    }

    [Fact]
    public void ALinkAtAnyOtherLevel_IsRefused_EvenWhenTheEngineReportsEverythingDurable()
    {
        string everything = _root;

        // below the state directory
        MakeEngineLink(Path.Combine(StateDirectory, "maintenance"), Path.Combine(_root, "t1"));
        TrustedStateLink policy = Policy([everything]);
        Assert.Throws<IOException>(() => new MaintenanceStateStore(Path.Combine(StateDirectory, "maintenance"), null, policy.Allows).Save(NewState()));
        Assert.Throws<IOException>(() => SafeFolder.EnsureNoLinks(Path.Combine(StateDirectory, "maintenance"), 4, policy.Allows));
        Assert.Empty(FilesUnder(Path.Combine(_root, "t1")));

        // above it: C:\ProgramData\DMS\Agent, even though the state directory itself is the accepted link
        string agent = Path.Combine(_root, "other", "DMS", "Agent");
        string otherState = Path.Combine(agent, "state");
        MakeEngineLink(agent, Path.Combine(_root, "t2"));
        var otherPolicy = new TrustedStateLink(otherState, () => [everything], new FakeLinkSystem(AdminOnly(), AdminOnly()));
        Assert.Throws<IOException>(() => SafeFolder.EnsureNoLinks(Path.Combine(otherState, "commands"), 4, otherPolicy.Allows));
        Assert.Empty(FilesUnder(Path.Combine(_root, "t2")));
    }

    [Theory]
    [InlineData(@"C:\persist\agent\state", true)]
    [InlineData(@"\??\C:\persist\agent\state", true)]
    [InlineData(@"\\?\C:\persist\agent\state", true)]
    [InlineData(@"\\?\Volume{1b2c3d4e-0000-4000-8000-0123456789ab}\DMSNative\persist\agent\state", true)]
    [InlineData(@"\??\Volume{1b2c3d4e-0000-4000-8000-0123456789ab}\DMSNative\persist\agent\state", true)]
    [InlineData(@"Volume{1b2c3d4e-0000-4000-8000-0123456789ab}\DMSNative\persist\agent\state", true)]
    [InlineData(@"Volume{not-a-guid}\x", false)]
    [InlineData(@"\\server\share\agent\state", false)]
    [InlineData(@"\\?\UNC\server\share\agent\state", false)]
    [InlineData(@"\??\UNC\server\share\agent\state", false)]
    [InlineData(@"\\.\PhysicalDrive0", false)]
    [InlineData(@"\\?\GLOBALROOT\Device\HarddiskVolume3\persist", false)]
    [InlineData(@"\Device\HarddiskVolume3\persist", false)]
    [InlineData(@"\\?\Volume{not-a-guid}\x", false)]
    [InlineData(@"\\?\Volume{1b2c3d4e-0000-4000-8000-0123456789ab}\", false)]
    [InlineData(@"persist\agent\state", false)]
    [InlineData(@"C:", false)]
    public void OnlyALocalDriveOrAVolumeGuidPath_IsALocalTarget(string target, bool local)
    {
        Assert.Equal(local, TrustedStateLink.TryLocalTarget(target, out _, out _));
    }

    [Fact]
    public void AJunctionToAVolumeGuidPath_AsTheVhdxProviderMakesIt_IsReadAsThatLocalFolder()
    {
        // The vhdx provider runs mklink /J <state> \\?\Volume{guid}\DMSNative\persist\agent\state; DirectoryInfo.LinkTarget then returns
        // "Volume{guid}\..." without any prefix (found on TESTPC, where the link was refused because of it).
        Directory.CreateDirectory(PersistTarget);
        string root = Path.GetPathRoot(Path.GetFullPath(PersistTarget))!;
        var volume = new global::System.Text.StringBuilder(64);
        Assert.True(GetVolumeNameForVolumeMountPoint(root, volume, volume.Capacity), "the test drive has no volume GUID path");
        string volumeTarget = volume.ToString() + PersistTarget[root.Length..];
        MakeEngineLink(StateDirectory, volumeTarget);

        string? raw = new DirectoryInfo(StateDirectory).LinkTarget;
        Assert.NotNull(raw);
        Assert.True(TrustedStateLink.TryLocalTarget(raw!, out string path, out string? driveRoot), $"'{raw}' was not read as a local target");
        Assert.Null(driveRoot);
        Assert.StartsWith(@"\\?\Volume{", path, StringComparison.OrdinalIgnoreCase);
        Assert.True(Directory.Exists(path));
        Assert.True(Policy([StateDirectory]).Allows(new DirectoryInfo(StateDirectory)));
    }

    [global::System.Runtime.InteropServices.DllImport("kernel32.dll", CharSet = global::System.Runtime.InteropServices.CharSet.Unicode, SetLastError = true, EntryPoint = "GetVolumeNameForVolumeMountPointW")]
    [return: System.Runtime.InteropServices.MarshalAs(global::System.Runtime.InteropServices.UnmanagedType.Bool)]
    private static extern bool GetVolumeNameForVolumeMountPoint(string mountPoint, global::System.Text.StringBuilder volumeName, int length);

    [Fact]
    public void ALinkToANetworkOrRemovableDrive_IsRefused()
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        var system = new FakeLinkSystem(AdminOnly(), AdminOnly()) { FixedDrive = false };

        Assert.False(Policy([StateDirectory], system).Allows(new DirectoryInfo(StateDirectory)));
    }

    [Fact]
    public void ALinkWhoseTargetIsMissingOrIsAnotherLink_IsRefused()
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        Directory.Delete(PersistTarget, recursive: true);
        Assert.False(Policy([StateDirectory]).Allows(new DirectoryInfo(StateDirectory)));

        string chain = Path.Combine(_root, "chain", "state");
        string second = Path.Combine(_root, "second");
        MakeEngineLink(Path.Combine(_root, "DMS2", "Agent", "state"), chain);
        Directory.Delete(chain);
        MakeEngineLink(chain, second);
        var policy = new TrustedStateLink(Path.Combine(_root, "DMS2", "Agent", "state"), () => [_root], new FakeLinkSystem(AdminOnly(), AdminOnly()));
        Assert.False(policy.Allows(new DirectoryInfo(Path.Combine(_root, "DMS2", "Agent", "state"))));
    }

    [Fact]
    public void WithoutAnyLink_NothingChanges_AndNoPolicyIsConsulted()
    {
        bool asked = false;
        string directory = Path.Combine(_root, "DMS", "Agent", "state", "maintenance");
        var store = new MaintenanceStateStore(directory, null, _ => { asked = true; return true; });
        MaintenanceState state = NewState();

        store.Save(state);
        new ProtectionCommandJournal(Path.Combine(_root, "DMS", "Agent", "state", "commands")).Begin("power_action", "c1");
        SafeFolder.EnsureNoLinks(directory, 4);

        Assert.Equal(state.MaintenanceId, store.Load()!.MaintenanceId);
        Assert.False(asked);
    }

    [Fact]
    public void AFolderThatIsALink_WithNoPolicy_IsStillRefused()
    {
        MakeEngineLink(StateDirectory, PersistTarget);

        Assert.Throws<IOException>(() => SafeFolder.EnsureNoLinks(Path.Combine(StateDirectory, "maintenance"), 4));
        Assert.Throws<IOException>(() => SafeFolder.EnsureNoLinks(Path.Combine(StateDirectory, "maintenance"), 4, null));
        Assert.Throws<IOException>(() => SafeFolder.EnsureNoLinks(Path.Combine(StateDirectory, "maintenance"), 4, _ => false));
    }

    [Fact]
    public void TheWindowsSystem_ReadsTheOwnerAndTheAccessRulesOfARealFolder_AndOfAJunctionItself()
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        var system = new WindowsStateLinkSystem();

        StateAcl? target = system.ReadAcl(PersistTarget, openLinkItself: false);
        StateAcl? link = system.ReadAcl(StateDirectory, openLinkItself: true);

        Assert.NotNull(target);
        Assert.NotNull(link);
        Assert.False(string.IsNullOrEmpty(target.OwnerSid));
        Assert.True(target.HasDacl);
        Assert.NotEmpty(target.Allowed);
        Assert.Null(system.ReadAcl(Path.Combine(_root, "missing"), openLinkItself: false));
        Assert.True(system.IsFixedDrive(Path.GetPathRoot(_root)!) || !Directory.Exists(_root));
    }

    [Fact]
    public void TheWindowsSystem_LocksTheRulesOfAJunctionItself_AndLeavesItsTargetAlone()
    {
        MakeEngineLink(StateDirectory, PersistTarget);
        var system = new WindowsStateLinkSystem();
        StateAcl targetBefore = system.ReadAcl(PersistTarget, openLinkItself: false)!;

        Assert.True(system.LockLink(StateDirectory));

        StateAcl link = system.ReadAcl(StateDirectory, openLinkItself: true)!;
        Assert.Equal(["S-1-5-18", "S-1-5-32-544", "S-1-5-32-545"], link.Allowed.Select(e => e.Sid).Order().ToArray());
        Assert.All(link.Allowed.Where(e => e.Sid == "S-1-5-32-545"), e => Assert.Equal(0, e.AccessMask & (0x2 | 0x4 | 0x10 | 0x40 | 0x100 | 0x10000 | 0x40000 | 0x80000)));
        StateAcl targetAfter = system.ReadAcl(PersistTarget, openLinkItself: false)!;
        Assert.Equal(targetBefore.Allowed, targetAfter.Allowed);
        Assert.True(Directory.Exists(StateDirectory)); // the link still resolves
    }

    public void Dispose()
    {
        foreach (string junction in _junctions)
        {
            try
            {
                TestLinks.RemoveJunction(junction);
            }
            catch (Exception)
            {
                // best effort
            }
        }

        try
        {
            Directory.Delete(_root, recursive: true);
        }
        catch (Exception)
        {
            // best effort
        }
    }

    /// <summary>The ACLs are decided by the test: first the junction itself, then the folder it resolves to.</summary>
    private sealed class FakeLinkSystem(StateAcl? link, StateAcl? target) : IStateLinkSystem
    {
        private StateAcl? _link = link;

        public bool FixedDrive { get; init; } = true;

        /// <summary>Whether <see cref="LockLink"/> works (it then gives the link admin-only rules).</summary>
        public bool CanLock { get; init; } = true;

        public int Locks { get; private set; }

        /// <summary>ACLs of other folders (the link's parents), by full path; everything not listed reads as the target's.</summary>
        public Dictionary<string, StateAcl?> ByPath { get; } = new(StringComparer.OrdinalIgnoreCase);

        /// <summary>What was asked, in order ("lock", "link", or the path read).</summary>
        public List<string> Calls { get; } = [];

        public StateAcl? ReadAcl(string path, bool openLinkItself)
        {
            Calls.Add(openLinkItself ? "link" : path);
            return openLinkItself ? _link : ByPath.TryGetValue(path, out StateAcl? acl) ? acl : target;
        }

        public bool IsFixedDrive(string root) => FixedDrive;

        public bool LockLink(string path)
        {
            Locks++;
            Calls.Add("lock");
            if (CanLock)
            {
                _link = AdminOnly();
            }

            return CanLock;
        }
    }
}
