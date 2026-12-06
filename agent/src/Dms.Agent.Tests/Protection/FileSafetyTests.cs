using System.Text.Json;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protection.Maintenance;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>
/// The agent keeps security-relevant files under <c>C:\ProgramData</c>, where a standard user can create folders. It never follows a link on
/// the way to them, and it does not take a file that is merely busy (a virus scanner has it open) for a damaged or a missing one.
/// </summary>
public sealed class FileSafetyTests : IDisposable
{
    private readonly string _root = Path.Combine(Path.GetTempPath(), "dms-filesafety-tests", Guid.NewGuid().ToString("N"));
    private readonly List<string> _junctions = [];

    public FileSafetyTests()
    {
        Directory.CreateDirectory(_root);
    }

    private static MaintenanceState NewState() => new()
    {
        MaintenanceId = Envelopes.NewId(),
        CommandId = Envelopes.NewId(),
        SignedCommand = JsonSerializer.SerializeToElement(new { }),
    };

    private string Junction(string link, string target)
    {
        TestLinks.MakeJunction(link, target);
        _junctions.Add(link);
        return link;
    }

    private static string[] FilesUnder(string directory) =>
        Directory.Exists(directory) ? Directory.EnumerateFiles(directory, "*", SearchOption.AllDirectories).ToArray() : [];

    // ----- links -----

    [Fact]
    public void TheStateStore_RefusesAFolderThatIsALink_AndWritesNothingBehindIt()
    {
        string target = Path.Combine(_root, "target");
        string link = Junction(Path.Combine(_root, "state", "maintenance"), target);
        var store = new MaintenanceStateStore(link);

        Assert.Throws<IOException>(() => store.Save(NewState()));

        Assert.Empty(FilesUnder(target));
    }

    [Fact]
    public void TheStateStore_RefusesAFolderBelowALink_UpToTheFourthLevel()
    {
        string target = Path.Combine(_root, "target");
        string link = Junction(Path.Combine(_root, "Agent"), target);
        var store = new MaintenanceStateStore(Path.Combine(link, "state", "maintenance"));

        Assert.Throws<IOException>(() => store.Save(NewState()));

        Assert.Empty(FilesUnder(target));
    }

    [Fact]
    public void TheStateStore_WorksInAnOrdinaryFolder()
    {
        var store = new MaintenanceStateStore(Path.Combine(_root, "DMS", "Agent", "state", "maintenance"));
        MaintenanceState state = NewState();

        store.Save(state);

        Assert.Equal(state.MaintenanceId, store.Load()!.MaintenanceId);
    }

    [Fact]
    public void TheJournal_RefusesAFolderThatIsALink_AndWritesNothingBehindIt()
    {
        string target = Path.Combine(_root, "target");
        string link = Junction(Path.Combine(_root, "state", "commands"), target);
        var journal = new ProtectionCommandJournal(link);

        Assert.Throws<IOException>(() => journal.Begin("power_action", "c1"));

        Assert.Empty(FilesUnder(target));
    }

    [Fact]
    public async Task APowerAction_WhoseJournalFolderIsALink_StillRuns_SaysSoInTheLog_AndWritesNothingBehindTheLink()
    {
        using var env = new TestEnv();
        string victim = Path.Combine(env.Root, "victim");
        Junction(Path.Combine(env.Paths.AgentStateDirectory, "commands"), victim);

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "restart", delay_seconds = 60, command_id = Envelopes.NewId() });

        Assert.Equal("success", run.Status);
        Assert.Single(env.Processes.Requests);
        Assert.Contains("could not be written", env.Log.Text);
        Assert.Empty(FilesUnder(victim));
    }

    // ----- busy files -----

    [Fact]
    public void ABusyStateFile_IsTriedAgain_AndNotMistakenForADamagedOne()
    {
        string directory = Path.Combine(_root, "busy");
        var store = new MaintenanceStateStore(directory);
        MaintenanceState state = NewState();
        store.Save(state);

        MaintenanceState? loaded = WhileHeldOpen(store.FilePath, FileShare.None, TimeSpan.FromMilliseconds(70), store.Load); // a scanner has the file open for a moment

        Assert.NotNull(loaded);
        Assert.Equal(state.MaintenanceId, loaded.MaintenanceId);
        Assert.Empty(Directory.EnumerateFiles(directory, "*.damaged-*"));
    }

    [Fact]
    public void AStateFileThatStaysBusy_SurfacesAsAnIOException_NeitherSetAsideNorTakenForNoState()
    {
        string directory = Path.Combine(_root, "busy-for-good");
        var store = new MaintenanceStateStore(directory);
        MaintenanceState state = NewState();
        store.Save(state);

        using (new FileStream(store.FilePath, FileMode.Open, FileAccess.Read, FileShare.None))
        {
            Assert.Throws<IOException>(() => store.Load());
            Assert.True(File.Exists(store.FilePath)); // not moved away
        }

        Assert.Empty(Directory.EnumerateFiles(directory, "*.damaged-*"));
        Assert.Equal(state.MaintenanceId, store.Load()!.MaintenanceId); // intact once it is free again
    }

    [Fact]
    public void AJournalThatStaysBusy_IsNotTreatedAsEmpty_SoACommandIsNotRunAgainJustBecauseItsRecordCouldNotBeRead()
    {
        string directory = Path.Combine(_root, "journal-busy");
        var journal = new ProtectionCommandJournal(directory);
        journal.Begin("power_action", "c1");
        journal.Complete("power_action", "c1", "success", 0, new { message = "done" });

        using (new FileStream(journal.FilePath, FileMode.Open, FileAccess.Read, FileShare.None))
        {
            Assert.Throws<IOException>(() => journal.Find("power_action", "c1"));
        }

        Assert.Empty(Directory.EnumerateFiles(directory, "*.damaged-*"));
        Assert.Equal(JournalEntry.Succeeded, journal.Find("power_action", "c1")!.State);
    }

    [Fact]
    public async Task ACommandWhoseJournalCannotBeReadAtTheMoment_IsNotRun_AndFailsWithAnErrorTheServerCanRetry()
    {
        using var env = new TestEnv();
        string commandId = Envelopes.NewId();
        env.Runtime.Journal.Begin("power_action", "someone-else"); // creates the file
        using var held = new FileStream(env.Runtime.Journal.FilePath, FileMode.Open, FileAccess.Read, FileShare.None);

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), new { action = "restart", delay_seconds = 60, command_id = commandId });

        Assert.Equal("failed", run.Status);
        Assert.Equal("internal_error", run.Result.Str("error_code"));
        Assert.Empty(env.Processes.Requests); // a restart that may already have been scheduled is not scheduled blindly again
    }

    // ----- a file that a scanner has open for a moment -----

    /// <summary>
    /// Runs <paramref name="action"/> while the file is held open, the way a scanner or an indexer does (reading, and not allowing the file to be
    /// deleted or replaced), and lets go of it after <paramref name="holdFor"/>. The file is released by a thread of its own: the pool threads may all be
    /// busy with other tests, and the retries of the code under test only last for a fraction of a second.
    /// </summary>
    private static T WhileHeldOpen<T>(string path, FileShare share, TimeSpan holdFor, Func<T> action)
    {
        var held = new FileStream(path, FileMode.Open, FileAccess.Read, share);
        var releasing = new Thread(() =>
        {
            Thread.Sleep(holdFor);
            held.Dispose();
        })
        {
            IsBackground = true,
        };
        releasing.Start();
        try
        {
            return action();
        }
        finally
        {
            Assert.True(releasing.Join(TimeSpan.FromSeconds(10)), "the file was never released");
        }
    }

    [Fact]
    public void ReplacingAFileThatIsBusyForAMoment_IsTriedAgain()
    {
        Directory.CreateDirectory(_root);
        string destination = Path.Combine(_root, "target.json");
        string source = Path.Combine(_root, "new.tmp");
        File.WriteAllText(destination, "old");
        File.WriteAllText(source, "new");

        WhileHeldOpen(destination, FileShare.Read, TimeSpan.FromMilliseconds(120), () =>
        {
            SafeFile.ReplaceWithRetry(source, destination);
            return 0;
        });

        Assert.Equal("new", File.ReadAllText(destination));
        Assert.False(File.Exists(source));
    }

    [Fact]
    public void ReplacingAFileThatStaysBusy_FailsInTheEnd_AndLeavesTheNewFileForTheCallerToClean()
    {
        Directory.CreateDirectory(_root);
        string destination = Path.Combine(_root, "target.json");
        string source = Path.Combine(_root, "new.tmp");
        File.WriteAllText(destination, "old");
        File.WriteAllText(source, "new");

        Exception? failure;
        using (new FileStream(destination, FileMode.Open, FileAccess.Read, FileShare.Read))
        {
            failure = Record.Exception(() => SafeFile.ReplaceWithRetry(source, destination));
        }

        Assert.True(failure is IOException or UnauthorizedAccessException, $"unexpected: {failure}");
        Assert.Equal("old", File.ReadAllText(destination)); // never half replaced
        Assert.True(File.Exists(source));
    }

    [Fact]
    public void TheStateStore_SavesWhileAScannerHoldsTheFile_AndTheJournalToo()
    {
        var store = new MaintenanceStateStore(Path.Combine(_root, "state"));
        MaintenanceState state = NewState();
        store.Save(state);
        state.Phase = MaintenancePhases.Executing;
        WhileHeldOpen(store.FilePath, FileShare.Read, TimeSpan.FromMilliseconds(100), () =>
        {
            store.Save(state);
            return 0;
        });
        Assert.Equal(MaintenancePhases.Executing, store.Load()!.Phase);
        Assert.Empty(Directory.EnumerateFiles(Path.Combine(_root, "state"), "*.tmp"));

        var journal = new ProtectionCommandJournal(Path.Combine(_root, "commands"));
        journal.Begin("power_action", "c1");
        WhileHeldOpen(journal.FilePath, FileShare.Read, TimeSpan.FromMilliseconds(100), () =>
        {
            journal.Complete("power_action", "c1", "success", 0, new { message = "done" });
            return 0;
        });
        Assert.Equal(JournalEntry.Succeeded, journal.Find("power_action", "c1")!.State);
        Assert.Empty(Directory.EnumerateFiles(Path.Combine(_root, "commands"), "*.tmp"));
    }

    [Fact]
    public void DeletingTheState_WhileAScannerHoldsTheFile_IsTriedAgain_AndAMissingFileIsNoProblem()
    {
        var store = new MaintenanceStateStore(Path.Combine(_root, "state"));
        store.Delete(); // nothing there
        store.Save(NewState());

        WhileHeldOpen(store.FilePath, FileShare.Read, TimeSpan.FromMilliseconds(100), () =>
        {
            store.Delete();
            return 0;
        });

        Assert.False(store.Exists);
    }

    [Fact]
    public void ACleanUpThatCannotDeleteABusyFile_SaysNothing()
    {
        Directory.CreateDirectory(_root);
        string leftover = Path.Combine(_root, "left.tmp");
        File.WriteAllText(leftover, "x");

        using (new FileStream(leftover, FileMode.Open, FileAccess.Read, FileShare.Read))
        {
            SafeFile.TryDelete(leftover); // must not throw
            SafeFile.TryDelete(Path.Combine(_root, "missing.tmp"));
        }

        Assert.True(File.Exists(leftover));
    }

    // ----- Wake-on-LAN -----

    [Fact]
    public async Task AWakeOnLanResultWithManyTargets_IsKeptWholeInTheJournal_AndReplayedAfterARestart()
    {
        using var env = new TestEnv();
        string commandId = Envelopes.NewId();
        object[] targets = Enumerable.Range(1, 600)
            .Select(i => (object)new { device_id = Guid.NewGuid().ToString(), mac = $"AA-BB-CC-DD-{i / 256:X2}-{i % 256:X2}", broadcast = "192.168.1.255", port = 9 })
            .ToArray();

        var first = await HandlerRun.RunAsync(new WakeOnLanHandler(env.Runtime), new { targets, command_id = commandId });
        var again = await HandlerRun.RunAsync(new WakeOnLanHandler(env.CreateRuntime()), new { targets, command_id = commandId }); // a new agent process

        Assert.Equal("success", first.Status);
        Assert.Equal("success", again.Status);
        Assert.True(again.Result.GetProperty("replayed").GetBoolean());
        Assert.Equal(600, env.Udp.Sent.Count); // no packet was sent a second time
        Assert.False(again.Result.Has("truncated"));
        JsonElement rows = again.Result.GetProperty("targets");
        Assert.Equal(600, rows.GetArrayLength());
        Assert.Equal(
            first.Result.GetProperty("targets").EnumerateArray().Select(r => r.Str("device_id")).ToArray(),
            rows.EnumerateArray().Select(r => r.Str("device_id")).ToArray());
        Assert.All(rows.EnumerateArray(), r => Assert.Equal("sent", r.Str("status")));
    }

    public void Dispose()
    {
        foreach (string link in _junctions)
        {
            try
            {
                TestLinks.RemoveJunction(link);
            }
            catch
            {
                // Best effort.
            }
        }

        try
        {
            if (Directory.Exists(_root))
            {
                Directory.Delete(_root, recursive: true);
            }
        }
        catch
        {
            // Best effort.
        }
    }
}
