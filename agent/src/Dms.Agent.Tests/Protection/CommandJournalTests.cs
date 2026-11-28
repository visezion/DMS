using System.Text.Json;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Xunit;

namespace Dms.Agent.Tests.Protection;

/// <summary>X-03: a repeated <c>command_id</c> returns the original outcome, also after an agent restart.</summary>
public class CommandJournalTests
{
    private const string Secret = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=";

    private static object Restart(string commandId, int delay = 120) =>
        new { action = "restart", delay_seconds = delay, message = "Restarting for maintenance", command_id = commandId };

    // ----- the journalled handlers -----

    [Fact]
    public async Task PowerAction_RepeatedAfterAnAgentRestart_ReturnsTheOriginalOutcome_AndRestartsOnlyOnce()
    {
        using var env = new TestEnv();
        string commandId = Envelopes.NewId();

        var first = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), Restart(commandId));
        // The agent restarts: a new runtime and new handler objects, nothing in memory. Only the files connect the two runs.
        var again = await HandlerRun.RunAsync(new PowerActionHandler(env.CreateRuntime()), Restart(commandId));

        Assert.Equal("success", first.Status);
        Assert.False(first.Result.Has("replayed"));
        Assert.Equal("success", again.Status);
        Assert.True(again.Result.GetProperty("replayed").GetBoolean());
        Assert.True(again.Result.GetProperty("scheduled").GetBoolean()); // the original outcome
        Assert.Equal("restart", again.Result.Str("action"));
        Assert.True(again.Result.Has("protection")); // a fresh report is attached to the repeat
        Assert.Single(env.Processes.Requests); // shutdown.exe ran once
    }

    [Fact]
    public async Task ADifferentCommandId_OrNone_RunsAgain()
    {
        using var env = new TestEnv();
        var handler = new PowerActionHandler(env.Runtime);

        await HandlerRun.RunAsync(handler, Restart(Envelopes.NewId()));
        await HandlerRun.RunAsync(handler, Restart(Envelopes.NewId()));
        Assert.Equal(2, env.Processes.Requests.Count);

        object noId = new { action = "restart", delay_seconds = 0 };
        await HandlerRun.RunAsync(handler, noId);
        await HandlerRun.RunAsync(handler, noId);
        Assert.Equal(4, env.Processes.Requests.Count); // without a command id nothing is remembered
    }

    [Fact]
    public async Task TheSameCommandId_OnADifferentJobType_IsNotConfusedWithTheFirst()
    {
        using var env = new TestEnv();
        string commandId = Envelopes.NewId();
        env.Wts.Sessions.Add(FakeWts.ActiveUser(2));

        await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), Restart(commandId));
        var notify = await HandlerRun.RunAsync(new NotifyUsersHandler(env.Runtime), new { title = "t", message = "m", command_id = commandId });

        Assert.Equal("success", notify.Status);
        Assert.False(notify.Result.Has("replayed"));
        Assert.Single(env.Wts.Messages);
    }

    [Fact]
    public async Task AFailedCommand_IsForgotten_SoItCanBeSentAgain()
    {
        using var env = new TestEnv();
        string commandId = Envelopes.NewId();
        int calls = 0;
        env.Processes.Handler = _ => ++calls == 1 ? new ProcessResult(5, string.Empty, "Access is denied.") : ProcessResult.Ok();
        var handler = new PowerActionHandler(env.Runtime);

        var first = await HandlerRun.RunAsync(handler, Restart(commandId));
        var retry = await HandlerRun.RunAsync(handler, Restart(commandId));
        var repeat = await HandlerRun.RunAsync(handler, Restart(commandId));

        Assert.Equal("failed", first.Status);
        Assert.Equal("success", retry.Status); // executed again
        Assert.False(retry.Result.Has("replayed"));
        Assert.True(repeat.Result.GetProperty("replayed").GetBoolean()); // and now it is remembered
        Assert.Equal(2, env.Processes.Requests.Count);
    }

    [Fact]
    public async Task AHandlerThatThrows_IsForgotten_TooAndItsFailureIsReported()
    {
        using var env = new TestEnv();
        string commandId = Envelopes.NewId();
        int calls = 0;
        env.Processes.Handler = _ => ++calls == 1 ? throw new InvalidOperationException("boom") : ProcessResult.Ok();
        var handler = new PowerActionHandler(env.Runtime);

        var first = await HandlerRun.RunAsync(handler, Restart(commandId));
        var retry = await HandlerRun.RunAsync(handler, Restart(commandId));

        Assert.Equal("failed", first.Status);
        Assert.Equal("internal_error", first.Result.Str("error_code"));
        Assert.Equal("success", retry.Status);
        Assert.Equal(2, env.Processes.Requests.Count);
    }

    [Fact]
    public async Task ACommandThatWasInterrupted_IsRefusedOnARepeat_NotRunBlindlyAgain()
    {
        using var env = new TestEnv();
        string commandId = Envelopes.NewId();
        using var stopping = new CancellationTokenSource();
        env.Processes.Handler = _ =>
        {
            stopping.Cancel(); // the service is stopped (or the device shuts down) while shutdown.exe is being started
            throw new OperationCanceledException(stopping.Token);
        };
        var interrupted = new PowerActionHandler(env.Runtime);
        await Assert.ThrowsAnyAsync<OperationCanceledException>(
            () => interrupted.ExecuteAsync(Envelopes.Make(interrupted.JobType, Restart(commandId)), stopping.Token));

        // After the restart of the agent the same command arrives again.
        env.Processes.Handler = null;
        var again = await HandlerRun.RunAsync(new PowerActionHandler(env.CreateRuntime()), Restart(commandId));

        Assert.Equal("failed", again.Status);
        Assert.Equal("state_conflict", again.Result.Str("error_code"));
        Assert.True(again.Result.GetProperty("replayed").GetBoolean());
        Assert.Contains("unknown", again.Result.Str("message"));
        Assert.Single(env.Processes.Requests); // only the interrupted attempt ever started a process

        // A new command (new id) is a decision of the operator and runs.
        var fresh = await HandlerRun.RunAsync(new PowerActionHandler(env.CreateRuntime()), Restart(Envelopes.NewId()));
        Assert.Equal("success", fresh.Status);
    }

    [Fact]
    public async Task NotifyUsers_RepeatedAfterARestart_ShowsTheMessageOnce()
    {
        using var env = new TestEnv();
        env.Wts.Sessions.Add(FakeWts.ActiveUser(2));
        object payload = new { title = "Maintenance", message = "Please save your work.", command_id = Envelopes.NewId() };

        await HandlerRun.RunAsync(new NotifyUsersHandler(env.Runtime), payload);
        var again = await HandlerRun.RunAsync(new NotifyUsersHandler(env.CreateRuntime()), payload);

        Assert.True(again.Result.GetProperty("replayed").GetBoolean());
        Assert.Equal(1, again.Result.GetProperty("sessions").GetInt32());
        Assert.Single(env.Wts.Messages);
    }

    [Fact]
    public async Task WakeOnLan_RepeatedAfterARestart_SendsThePacketsOnce()
    {
        using var env = new TestEnv();
        object payload = new
        {
            targets = new object[] { new { device_id = Envelopes.NewId(), mac = "AA-BB-CC-DD-EE-FF", broadcast = "192.168.1.255", port = 9 } },
            command_id = Envelopes.NewId(),
        };

        await HandlerRun.RunAsync(new WakeOnLanHandler(env.Runtime), payload);
        var again = await HandlerRun.RunAsync(new WakeOnLanHandler(env.CreateRuntime()), payload);

        Assert.True(again.Result.GetProperty("replayed").GetBoolean());
        Assert.Equal("sent", again.Result.GetProperty("targets")[0].Str("status"));
        Assert.Single(env.Udp.Sent);
    }

    [Fact]
    public async Task EngineUninstall_RepeatedAfterARestart_RunsTheScriptOnce()
    {
        using var env = new TestEnv(e =>
        {
            e.Engine.SessionThawed = true;
            e.Engine.RequestedMode = RequestedMode.Thawed;
        });
        string installer = Path.Combine(env.Paths.EngineInstallDirectory, "installer");
        Directory.CreateDirectory(installer);
        File.WriteAllText(Path.Combine(installer, "uninstall-engine.ps1"), "# test uninstaller: never executed");
        bool removed = false;
        env.ReportSource = new ScriptedReportSource { Handler = _ => removed ? EngineRelease.ProbeReport(installed: false) : env.Engine.BuildReport() };
        env.RebuildRuntime();
        env.Processes.Handler = _ =>
        {
            removed = true;
            return new ProcessResult(0, "[uninstall] Done.", string.Empty);
        };
        object payload = new { reason = "retire device", command_id = Envelopes.NewId() };

        var first = await HandlerRun.RunAsync(new ProtectionEngineUninstallHandler(env.Runtime), payload);
        var again = await HandlerRun.RunAsync(new ProtectionEngineUninstallHandler(env.CreateRuntime()), payload);

        Assert.Equal("success", first.Status);
        Assert.True(again.Result.GetProperty("replayed").GetBoolean());
        Assert.True(again.Result.GetProperty("engine_removed").GetBoolean());
        Assert.Single(env.Processes.Requests);
    }

    [Fact]
    public async Task TheEngineHandlers_RelyOnTheEnginesOwnIdempotency_AfterARestartToo()
    {
        using var env = new TestEnv();
        string commandId = Envelopes.NewId();
        object thaw = new { mode = "thawed", command_id = commandId };

        await HandlerRun.RunAsync(new ProtectionSetModeHandler(env.Runtime), thaw);
        await HandlerRun.RunAsync(new ProtectionSetModeHandler(env.Runtime), new { mode = "frozen", command_id = Envelopes.NewId() }); // the operator freezes it again
        var replayed = await HandlerRun.RunAsync(new ProtectionSetModeHandler(env.CreateRuntime()), thaw); // the captured thaw arrives again after a restart

        Assert.Equal("success", replayed.Status);
        Assert.True(replayed.Result.GetProperty("replayed").GetBoolean());
        Assert.Equal(RequestedMode.Frozen, env.Engine.RequestedMode); // the repeat did not thaw the device again
        Assert.False(File.Exists(env.Runtime.Journal.FilePath)); // not the journal's job
    }

    [Fact]
    public async Task TheJournalHoldsNeitherTheProtectionReportNorAnySecret_ButARepeatCarriesAFreshReport()
    {
        using var env = new TestEnv(e => e.Engine.RecoveryKey = new RecoveryKeyReport { KeyId = "key-1", SecretB64 = Secret });
        string commandId = Envelopes.NewId();

        var first = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), Restart(commandId));
        var again = await HandlerRun.RunAsync(new PowerActionHandler(env.CreateRuntime()), Restart(commandId));

        string journal = File.ReadAllText(env.Runtime.Journal.FilePath);
        Assert.DoesNotContain(Secret, journal);
        Assert.DoesNotContain("secret_b64", journal);
        Assert.DoesNotContain("recovery_key", journal);
        Assert.DoesNotContain("effective_state", journal); // no report of any kind
        Assert.DoesNotContain(Secret, env.Log.Text);
        // The result that travels to the server (and is acknowledged there) is the one place the key may be.
        Assert.Equal(Secret, first.Result.GetProperty("protection").GetProperty("recovery_key").GetProperty("secret_b64").GetString());
        Assert.Equal("protected", again.Result.GetProperty("protection").GetProperty("effective_state").GetString());
    }

    // ----- the journal itself -----

    [Fact]
    public void TheJournal_IsBoundedInEntries_AndKeepsTheNewest()
    {
        string directory = Path.Combine(Path.GetTempPath(), "dms-journal-tests", Guid.NewGuid().ToString("N"));
        try
        {
            var clock = new FakeClock();
            var journal = new ProtectionCommandJournal(directory, () => clock.Now);
            string[] ids = Enumerable.Range(0, ProtectionCommandJournal.MaxEntries + 60).Select(_ => Envelopes.NewId()).ToArray();
            foreach (string id in ids)
            {
                journal.Begin("power_action", id);
                journal.Complete("power_action", id, "success", 0, new { message = "ok" });
                clock.Advance(TimeSpan.FromSeconds(1));
            }

            using JsonDocument file = JsonDocument.Parse(File.ReadAllText(journal.FilePath));
            Assert.Equal(ProtectionCommandJournal.MaxEntries, file.RootElement.GetProperty("entries").GetArrayLength());
            Assert.NotNull(journal.Find("power_action", ids[^1]));
            Assert.Null(journal.Find("power_action", ids[0])); // the oldest were dropped
            Assert.Empty(Directory.EnumerateFiles(directory, "*.tmp"));
        }
        finally
        {
            TryDelete(directory);
        }
    }

    [Fact]
    public void TheJournal_ForgetsEntriesAfterTheRetentionTime()
    {
        string directory = Path.Combine(Path.GetTempPath(), "dms-journal-tests", Guid.NewGuid().ToString("N"));
        try
        {
            var clock = new FakeClock();
            var journal = new ProtectionCommandJournal(directory, () => clock.Now);
            journal.Begin("power_action", "c1");
            journal.Complete("power_action", "c1", "success", 0, new { message = "ok" });

            clock.Advance(ProtectionCommandJournal.Retention - TimeSpan.FromMinutes(1));
            Assert.NotNull(journal.Find("power_action", "c1"));
            clock.Advance(TimeSpan.FromMinutes(2));
            Assert.Null(journal.Find("power_action", "c1"));
        }
        finally
        {
            TryDelete(directory);
        }
    }

    [Fact]
    public void ADamagedJournal_IsSetAside_AndTreatedAsEmpty()
    {
        string directory = Path.Combine(Path.GetTempPath(), "dms-journal-tests", Guid.NewGuid().ToString("N"));
        try
        {
            Directory.CreateDirectory(directory);
            var journal = new ProtectionCommandJournal(directory);
            File.WriteAllText(journal.FilePath, "{ \"entries\": [ not json");

            Assert.Null(journal.Find("power_action", "c1"));
            journal.Begin("power_action", "c1"); // and it can be written again

            Assert.NotNull(journal.Find("power_action", "c1"));
            Assert.Single(Directory.EnumerateFiles(directory, "journal.damaged-*.json"));
        }
        finally
        {
            TryDelete(directory);
        }
    }

    [Fact]
    public void AnOversizedResult_IsReducedToItsKeyFields()
    {
        JsonElement stored = ProtectionCommandJournal.SafeResult(new Dictionary<string, object?>
        {
            ["message"] = new string('m', 40_000),
            ["action"] = "restart",
            ["bulk"] = new string('x', 40_000),
            ["protection"] = new { effective_state = "protected" },
        });

        Assert.True(stored.GetProperty("truncated").GetBoolean());
        Assert.Equal("restart", stored.GetProperty("action").GetString());
        Assert.Equal(500, stored.GetProperty("message").GetString()!.Length);
        Assert.False(stored.TryGetProperty("bulk", out _));
        Assert.False(stored.TryGetProperty("protection", out _));
    }

    [Fact]
    public void ASmallResult_IsStoredAsItIs_WithoutTheReport_AndWithSecretsMasked()
    {
        JsonElement stored = ProtectionCommandJournal.SafeResult(new Dictionary<string, object?>
        {
            ["message"] = $"set secret_b64={Secret}",
            ["sessions"] = 2,
            ["protection"] = new { recovery_key = new { secret_b64 = Secret } },
        });

        Assert.Equal(2, stored.GetProperty("sessions").GetInt32());
        Assert.False(stored.TryGetProperty("protection", out _));
        Assert.DoesNotContain(Secret, stored.GetRawText());
    }

    [Fact]
    public void TheDirectoryIsHardenedOnce_WhenItWorks_AndAgainWithEachWriteWhenItDoesNot_WithoutEverBreakingTheJournal()
    {
        string directory = Path.Combine(Path.GetTempPath(), "dms-journal-tests", Guid.NewGuid().ToString("N"));
        try
        {
            var working = new List<string>();
            var journal = new ProtectionCommandJournal(directory, null, working.Add);
            journal.Begin("power_action", "c1");
            journal.Begin("power_action", "c2");
            Assert.Equal([directory], working); // done once

            string other = Path.Combine(Path.GetTempPath(), "dms-journal-tests", Guid.NewGuid().ToString("N"));
            try
            {
                var failing = new List<string>();
                var unlucky = new ProtectionCommandJournal(other, null, path =>
                {
                    failing.Add(path);
                    throw new UnauthorizedAccessException("not allowed");
                });
                unlucky.Begin("power_action", "c1");
                unlucky.Begin("power_action", "c2");

                Assert.Equal([other, other], failing); // not given up on: tried again with the next write
                Assert.NotNull(unlucky.Find("power_action", "c2")); // and never in the way of the journal itself
            }
            finally
            {
                TryDelete(other);
            }
        }
        finally
        {
            TryDelete(directory);
        }
    }

    [Fact]
    public async Task AJournalThatCannotBeWritten_DoesNotStopTheCommand()
    {
        using var env = new TestEnv();
        // The state directory is blocked by a file where a folder is needed.
        Directory.CreateDirectory(Path.GetDirectoryName(env.Paths.AgentStateDirectory)!);
        File.WriteAllText(env.Paths.AgentStateDirectory, "in the way");

        var run = await HandlerRun.RunAsync(new PowerActionHandler(env.Runtime), Restart(Envelopes.NewId()));

        Assert.Equal("success", run.Status);
        Assert.Single(env.Processes.Requests);
        Assert.Contains("journal could not be written", env.Log.Text);
    }

    private static void TryDelete(string directory)
    {
        try
        {
            if (Directory.Exists(directory))
            {
                Directory.Delete(directory, recursive: true);
            }
        }
        catch
        {
            // Best effort.
        }
    }
}

public class RedactorTests
{
    private const string Secret = "AAECAwQFBgcICQoLDA0ODxAREhMUFRYXGBkaGxwdHh8=";

    [Theory]
    [InlineData("{\"secret_b64\":\"@@\"}")]
    [InlineData("{ \"recovery_key\": { \"key_id\": \"k1\", \"secret_b64\": \"@@\" } }")]
    [InlineData("secret_b64=@@")]
    [InlineData("secret_b64: @@")]
    [InlineData("SECRET_B64 = @@")]
    [InlineData("\"secret_b64\": \"@@\"")]
    [InlineData("failed with password_hash=@@; retrying")]
    [InlineData("{\"message\":\"saw secret_b64=@@ in the output\"}")] // a key=value pair inside a JSON string: its closing quote must survive
    [InlineData("{\"message\":\"{\\\"secret_b64\\\":\\\"@@\\\"}\"}")] // JSON inside a JSON string (escaped quotes)
    [InlineData("{\"message\":\"secret_b64=@@\"}")] // the secret runs right up to the closing quote of the JSON string
    [InlineData("[\"password_hash: @@\"]")]
    [InlineData("{\"password_hash\":\"@@\",\"x\":1}")]
    public void ASecret_IsMasked_InEveryShapeItAppearsIn(string template)
    {
        string text = template.Replace("@@", Secret);

        string clean = ProtectionLogRedactor.Sanitize(text);

        Assert.DoesNotContain(Secret, clean);
        Assert.Contains(ProtectionLogRedactor.Mask, clean);
        if (text.StartsWith('{') || text.StartsWith('['))
        {
            using JsonDocument parsed = JsonDocument.Parse(clean); // masking never breaks the JSON around it
            Assert.NotNull(parsed);
        }
    }

    [Fact]
    public void OrdinaryTextAndOtherFieldsAreLeftAlone()
    {
        const string text = "{\"key_id\":\"k1\",\"message\":\"Maintenance completed\",\"sessions\":2}";

        Assert.Equal(text, ProtectionLogRedactor.Sanitize(text));
        Assert.Equal(string.Empty, ProtectionLogRedactor.Sanitize(null));
    }

    [Theory]
    [InlineData("secret_b64", true)]
    [InlineData("SECRET_B64", true)]
    [InlineData("password_hash", true)]
    [InlineData("recovery_token", true)]
    [InlineData("session_token", true)]
    [InlineData("key_id", false)]
    [InlineData("message", false)]
    [InlineData(null, false)]
    public void SecretFieldNames_AreRecognised(string? name, bool secret)
    {
        Assert.Equal(secret, ProtectionLogRedactor.IsSecretField(name));
    }

    [Fact]
    public void ALoggerThatRedacts_NeverPassesASecretOn()
    {
        var inner = new CapturingLogger();
        IProtectionLogger logger = new RedactingProtectionLogger(inner);

        logger.Info($"report {{\"secret_b64\":\"{Secret}\"}}");
        logger.Warning($"secret_b64={Secret}", new InvalidOperationException("kept as is"));
        logger.Error($"password_hash: {Secret}");

        Assert.DoesNotContain(Secret, inner.Text);
        Assert.Equal(3, inner.Lines.Count);
    }
}
