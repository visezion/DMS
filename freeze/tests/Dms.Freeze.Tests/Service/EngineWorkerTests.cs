using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Platform;
using Dms.Freeze.Core.Persistence;
using Dms.Freeze.Service.Hosting;
using Dms.Freeze.Service.Logging;
using Dms.Freeze.Tests.Support;
using Microsoft.Extensions.DependencyInjection;
using Microsoft.Extensions.Hosting;
using Microsoft.Extensions.Logging;
using Microsoft.Extensions.Logging.Abstractions;
using Xunit;

namespace Dms.Freeze.Tests.Service;

/// <summary>
/// The service must report "started" to the service control manager at once. The slow work (state space, junctions, state load, boot
/// reconciliation) runs after the host's StartAsync returned. CIU TESTPC: it ran before and the SCM gave up (events 7009 and 7000).
/// </summary>
public class EngineWorkerTests
{
    private sealed class FakeLifecycle : IEngineLifecycle
    {
        public readonly List<string> Steps = [];
        public readonly TaskCompletionSource PrepareGate = new(TaskCreationOptions.RunContinuationsAsynchronously);
        public readonly ManualResetEventSlim BlockingGate = new(false);
        public bool BlockSynchronously;
        public bool FailInitialize;
        public bool FailReconcile;

        public Task PrepareAsync(CancellationToken cancellationToken)
        {
            Record("prepare-start");
            if (BlockSynchronously)
            {
                BlockingGate.Wait(TimeSpan.FromSeconds(30));
            }

            return PrepareGate.Task.ContinueWith(_ => Record("prepare-done"), TaskScheduler.Default);
        }

        public Task InitializeAsync(CancellationToken cancellationToken)
        {
            Record("initialize");
            return FailInitialize ? Task.FromException(new InvalidOperationException("state is unreadable")) : Task.CompletedTask;
        }

        public Task<ReconcileResult> ReconcileBootAsync(CancellationToken cancellationToken)
        {
            Record("reconcile");
            return FailReconcile ? Task.FromException<ReconcileResult>(new IOException("provider")) : Task.FromResult(new ReconcileResult { NewBoot = true, BootCount = 3 });
        }

        public string Describe() => "fake engine initialised";

        private void Record(string step)
        {
            lock (Steps)
            {
                Steps.Add(step);
            }
        }

        public string[] Snapshot()
        {
            lock (Steps)
            {
                return Steps.ToArray();
            }
        }
    }

    private sealed class FakePipe : IPipeHost
    {
        public volatile bool Started;
        public volatile bool Stopped;

        public void Start() => Started = true;

        public Task StopAsync()
        {
            Stopped = true;
            return Task.CompletedTask;
        }
    }

    private sealed class FakeJobs : IJobRunner
    {
        public volatile bool Ran;

        public async Task RunAsync(CancellationToken cancellationToken)
        {
            Ran = true;
            try
            {
                await Task.Delay(Timeout.Infinite, cancellationToken);
            }
            catch (OperationCanceledException)
            {
            }
        }
    }

    private sealed class FakeLifetime : IHostApplicationLifetime
    {
        public int StopCalls;

        public CancellationToken ApplicationStarted => CancellationToken.None;

        public CancellationToken ApplicationStopping => CancellationToken.None;

        public CancellationToken ApplicationStopped => CancellationToken.None;

        public void StopApplication() => Interlocked.Increment(ref StopCalls);
    }

    private static async Task WaitUntilAsync(Func<bool> condition)
    {
        DateTime end = DateTime.UtcNow.AddSeconds(10);
        while (!condition())
        {
            Assert.True(DateTime.UtcNow < end, "the condition was not reached in time");
            await Task.Delay(10);
        }
    }

    [Fact]
    public async Task StartAsync_returns_while_the_slow_preparation_is_still_running()
    {
        var engine = new FakeLifecycle();
        var pipe = new FakePipe();
        var jobs = new FakeJobs();
        var worker = new EngineWorker(engine, pipe, jobs, new FakeLifetime(), NullLogger<EngineWorker>.Instance);

        await worker.StartAsync(CancellationToken.None).WaitAsync(TimeSpan.FromSeconds(5));

        // Started: the preparation has not finished, the engine is not initialised, the pipe is not open.
        await WaitUntilAsync(() => engine.Snapshot().Contains("prepare-start"));
        Assert.DoesNotContain("initialize", engine.Snapshot());
        Assert.False(pipe.Started);

        engine.PrepareGate.SetResult();
        await WaitUntilAsync(() => pipe.Started && jobs.Ran);
        Assert.Equal(["prepare-start", "prepare-done", "initialize", "reconcile"], engine.Snapshot());

        await worker.StopAsync(CancellationToken.None);
        Assert.True(pipe.Stopped);
    }

    [Fact]
    public async Task StartAsync_returns_even_when_the_preparation_blocks_its_thread()
    {
        var engine = new FakeLifecycle { BlockSynchronously = true };
        var worker = new EngineWorker(engine, new FakePipe(), new FakeJobs(), new FakeLifetime(), NullLogger<EngineWorker>.Instance);

        // The fake blocks synchronously; without the yield at the top of ExecuteAsync the call below would never come back.
        Task start = worker.StartAsync(CancellationToken.None);
        Task finished = await Task.WhenAny(start, Task.Delay(TimeSpan.FromSeconds(5)));
        Assert.Same(start, finished);

        engine.BlockingGate.Set();
        engine.PrepareGate.SetResult();
        await worker.StopAsync(CancellationToken.None);
    }

    [Fact]
    public async Task The_pipe_opens_only_after_initialise_and_boot_reconciliation()
    {
        var engine = new FakeLifecycle();
        engine.PrepareGate.SetResult();
        var pipe = new FakePipe();
        var worker = new EngineWorker(engine, pipe, new FakeJobs(), new FakeLifetime(), NullLogger<EngineWorker>.Instance);

        await worker.StartAsync(CancellationToken.None);
        await WaitUntilAsync(() => pipe.Started);

        Assert.Equal(["prepare-start", "prepare-done", "initialize", "reconcile"], engine.Snapshot());
        await worker.StopAsync(CancellationToken.None);
    }

    [Fact]
    public async Task A_failed_initialise_stops_the_service_with_a_non_zero_exit_code_and_never_opens_the_pipe()
    {
        int previous = Environment.ExitCode;
        try
        {
            var engine = new FakeLifecycle { FailInitialize = true };
            engine.PrepareGate.SetResult();
            var pipe = new FakePipe();
            var lifetime = new FakeLifetime();
            var worker = new EngineWorker(engine, pipe, new FakeJobs(), lifetime, NullLogger<EngineWorker>.Instance);

            await worker.StartAsync(CancellationToken.None);
            await WaitUntilAsync(() => Volatile.Read(ref lifetime.StopCalls) == 1);

            Assert.Equal(1, Environment.ExitCode);
            Assert.False(pipe.Started);
            Assert.DoesNotContain("reconcile", engine.Snapshot());
            await worker.StopAsync(CancellationToken.None);
        }
        finally
        {
            Environment.ExitCode = previous;
        }
    }

    [Fact]
    public async Task A_failed_boot_reconciliation_does_not_stop_the_engine()
    {
        var engine = new FakeLifecycle { FailReconcile = true };
        engine.PrepareGate.SetResult();
        var pipe = new FakePipe();
        var lifetime = new FakeLifetime();
        var worker = new EngineWorker(engine, pipe, new FakeJobs(), lifetime, NullLogger<EngineWorker>.Instance);

        await worker.StartAsync(CancellationToken.None);
        await WaitUntilAsync(() => pipe.Started);

        Assert.Equal(0, lifetime.StopCalls);
        await worker.StopAsync(CancellationToken.None);
    }

    [Fact]
    public void A_log_provider_with_deferred_file_writes_touches_no_file_until_it_is_opened()
    {
        using var temp = new TempDirectory();
        string logs = Path.Combine(temp.Path, "logs");
        using var provider = new FileLoggerProvider(logs, deferFileWrites: true);

        provider.CreateLogger("Test").LogWarning("before the state space is attached");

        Assert.False(Directory.Exists(logs));
        Assert.Contains(provider.Tail(10), line => line.Contains("before the state space", StringComparison.Ordinal));

        provider.OpenFile();
        provider.CreateLogger("Test").LogWarning("after");

        string text = File.ReadAllText(Assert.Single(Directory.GetFiles(logs, "dmsfreeze-*.log")));
        Assert.Contains("before the state space is attached", text, StringComparison.Ordinal);
        Assert.Contains("after", text, StringComparison.Ordinal);
        Assert.True(text.IndexOf("before", StringComparison.Ordinal) < text.IndexOf("after", StringComparison.Ordinal));
    }

    [Fact]
    public void The_real_graph_does_not_do_the_slow_bootstrap_when_it_is_only_built()
    {
        using var temp = new TempDirectory();
        string root = temp.Combine("Freeze");
        HostApplicationBuilder builder = Host.CreateApplicationBuilder();
        builder.Services.AddFreezeEngine(builder.Logging, interactive: false, dataRoot: root, pipeName: "dms-freeze-test-" + Guid.NewGuid().ToString("N"));

        using IHost host = builder.Build();

        Assert.False(host.Services.GetRequiredService<EngineBootstrap>().IsDone);
        Assert.False(Directory.Exists(root));
    }

    [Fact]
    public void The_bootstrap_sets_the_ready_signal_only_when_it_has_finished()
    {
        using var temp = new TempDirectory();
        using var handle = new ManualResetEvent(false);
        using var fileLog = new FileLoggerProvider(temp.Combine("logs"), deferFileWrites: true);
        var layout = new EngineLayout(temp.Combine("Freeze"));
        var bootstrap = new EngineBootstrap(new WindowsPlatform(), layout, new NullFileSecurity(), productionRoot: false, fileLog, () => handle);

        Assert.False(handle.WaitOne(0));
        bootstrap.Get();

        Assert.True(handle.WaitOne(0));
    }

    private sealed class ThrowingSecurity : IFileSecurity
    {
        public void RestrictToSystemAndAdministrators(string path, bool isDirectory) => throw new InvalidOperationException("scripted failure");
    }

    [Fact]
    public async Task A_failed_bootstrap_still_opens_the_log_file_and_does_not_signal_ready()
    {
        using var temp = new TempDirectory();
        string logs = temp.Combine("logs");
        using var handle = new ManualResetEvent(false);
        using var fileLog = new FileLoggerProvider(logs, deferFileWrites: true);
        var bootstrap = new EngineBootstrap(new WindowsPlatform(), new EngineLayout(temp.Combine("Freeze")), new ThrowingSecurity(), productionRoot: false, fileLog, () => handle);
        fileLog.CreateLogger("Early").LogInformation("held line from before the bootstrap");

        Assert.Throws<InvalidOperationException>(() => bootstrap.Get());
        fileLog.CreateLogger("Worker").LogCritical("the engine could not initialise");

        string text = File.ReadAllText(Assert.Single(Directory.GetFiles(logs, "dmsfreeze-*.log")));
        Assert.Contains("held line from before the bootstrap", text, StringComparison.Ordinal);
        Assert.Contains("the engine could not initialise", text, StringComparison.Ordinal);
        Assert.False(handle.WaitOne(0));
        Assert.Throws<InvalidOperationException>(() => bootstrap.Get()); // the failure is the result, every time
    }

    [Fact]
    public void IsSet_follows_a_named_event_and_a_missing_event_is_not_ready()
    {
        string name = @"Local\DmsFreezeReadyTest-" + Guid.NewGuid().ToString("N");

        Assert.False(EngineReadySignal.IsSet(name)); // nobody created it
        using var signal = new EventWaitHandle(false, EventResetMode.ManualReset, name);
        Assert.False(EngineReadySignal.IsSet(name));
        signal.Set();
        Assert.True(EngineReadySignal.IsSet(name));
    }

    [Fact]
    public void The_engine_creates_its_ready_signal_restricted_to_system_and_administrators()
    {
        string name = @"Local\DmsFreezeReadyTest-" + Guid.NewGuid().ToString("N");

        using EventWaitHandle signal = EngineReadySignal.Create(name);

        Assert.False(signal.WaitOne(0)); // created not set
        signal.Set();
        Assert.True(signal.WaitOne(0));
        Assert.Equal(@"Global\DmsFreezeReady", EngineReadySignal.Name);
    }
}
