using System.Net;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Dms.Freeze.Client;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;

namespace Dms.Agent.Tests.Protection;

/// <summary>Captures every message so that tests can prove a secret never reached a log.</summary>
public sealed class CapturingLogger : IProtectionLogger
{
    private readonly List<string> _lines = [];
    private readonly object _gate = new();

    public IReadOnlyList<string> Lines
    {
        get
        {
            lock (_gate)
            {
                return _lines.ToArray();
            }
        }
    }

    public string Text => string.Join(Environment.NewLine, Lines);

    public void Info(string message) => Add("INFO " + message);

    public void Warning(string message, Exception? exception = null) => Add("WARN " + message + (exception is null ? string.Empty : " | " + exception));

    public void Error(string message, Exception? exception = null) => Add("ERROR " + message + (exception is null ? string.Empty : " | " + exception));

    private void Add(string line)
    {
        lock (_gate)
        {
            _lines.Add(line);
        }
    }
}

/// <summary>A scripted process runner: records every request and answers from a delegate (default: exit code 0).</summary>
public sealed class FakeProcessRunner : IProcessRunner
{
    public List<ProcessRequest> Requests { get; } = [];

    public Func<ProcessRequest, ProcessResult>? Handler { get; set; }

    public Task<ProcessResult> RunAsync(ProcessRequest request, CancellationToken cancellationToken)
    {
        Requests.Add(request);
        return Task.FromResult(Handler?.Invoke(request) ?? ProcessResult.Ok());
    }
}

/// <summary>Fake terminal-services API: nothing is shown on a screen, nobody is logged off.</summary>
public sealed class FakeWts : IWtsApi
{
    public List<WtsSession> Sessions { get; } = [];

    public bool EnumerationFails { get; set; }

    public HashSet<int> FailingSessions { get; } = [];

    public List<(int Session, string Title, string Message, int Timeout)> Messages { get; } = [];

    public List<int> LoggedOff { get; } = [];

    public List<int> Disconnected { get; } = [];

    public IReadOnlyList<WtsSession> EnumerateSessions() =>
        EnumerationFails ? throw new InvalidOperationException("enumeration failed") : Sessions.ToArray();

    public bool SendMessage(int sessionId, string title, string message, int timeoutSeconds)
    {
        Messages.Add((sessionId, title, message, timeoutSeconds));
        return !FailingSessions.Contains(sessionId);
    }

    public bool Logoff(int sessionId)
    {
        LoggedOff.Add(sessionId);
        return !FailingSessions.Contains(sessionId);
    }

    public bool Disconnect(int sessionId)
    {
        Disconnected.Add(sessionId);
        return !FailingSessions.Contains(sessionId);
    }

    public static WtsSession ActiveUser(int id, string name = "alice") => new(id, name, "PC", WtsConnectState.Active);
}

/// <summary>Fake UDP sender: records the datagrams instead of putting them on the network.</summary>
public sealed class FakeUdpSender : IUdpSender
{
    public List<(byte[] Payload, IPEndPoint Destination)> Sent { get; } = [];

    public Func<IPEndPoint, Exception?>? Failure { get; set; }

    public Task SendAsync(byte[] payload, IPEndPoint destination, CancellationToken cancellationToken)
    {
        if (Failure?.Invoke(destination) is { } failure)
        {
            throw failure;
        }

        Sent.Add((payload, destination));
        return Task.CompletedTask;
    }
}

/// <summary>Fake downloader: "downloads" prepared bytes into a temp file (or fails). The measured hash and size can be overridden.</summary>
public sealed class FakeDownloader(string directory) : IArtifactDownloader
{
    public byte[] Content { get; set; } = [];

    public Exception? Failure { get; set; }

    public long? ReportedSize { get; set; }

    public string? ReportedSha256 { get; set; }

    public List<(string Url, string FileName)> Requests { get; } = [];

    public Task<DownloadedArtifact> DownloadAsync(string url, string fileName, CancellationToken cancellationToken)
    {
        Requests.Add((url, fileName));
        if (Failure is not null)
        {
            throw Failure;
        }

        Directory.CreateDirectory(directory);
        string path = Path.Combine(directory, Guid.NewGuid().ToString("N") + "-" + fileName);
        File.WriteAllBytes(path, Content);
        return Task.FromResult(new DownloadedArtifact(
            path,
            ReportedSha256 ?? Convert.ToHexString(SHA256.HashData(Content)).ToLowerInvariant(),
            ReportedSize ?? Content.Length));
    }
}

/// <summary>Report source that answers with whatever the test queues (and counts the calls).</summary>
public sealed class ScriptedReportSource : IProtectionReportSource
{
    public Func<ReportCollectionOptions, ProtectionReport>? Handler { get; set; }

    public int Calls { get; private set; }

    public List<ReportCollectionOptions> Options { get; } = [];

    public Task<ProtectionReport> CollectAsync(ReportCollectionOptions options, CancellationToken cancellationToken)
    {
        Calls++;
        Options.Add(options);
        return Task.FromResult(Handler!(options));
    }
}

/// <summary>Report source that asks the simulated engine (what the real collector does when the engine answers).</summary>
public sealed class EngineBackedReportSource(FakeEngine engine) : IProtectionReportSource
{
    public int Calls { get; private set; }

    public async Task<ProtectionReport> CollectAsync(ReportCollectionOptions options, CancellationToken cancellationToken)
    {
        Calls++;
        return await engine.GetStatusAsync(
            new Dms.Freeze.Core.Engine.StatusRequest { IncludeRecoveryKey = options.IncludeRecoveryKey, IncludeEvents = options.IncludeEvents, MaxEvents = options.MaxEvents },
            cancellationToken);
    }
}

/// <summary>Everything a test needs: a temp ProgramData / Program Files, the simulated engine, fakes and the wired-up runtime.</summary>
public sealed class TestEnv : IDisposable
{
    public TestEnv(Action<TestEnv>? configure = null)
    {
        Root = Path.Combine(Path.GetTempPath(), "dms-protection-tests", Guid.NewGuid().ToString("N"));
        Directory.CreateDirectory(Root);
        Clock = new FakeClock();
        Engine = new FakeEngine(Clock);
        Log = new CapturingLogger();
        Processes = new FakeProcessRunner();
        Wts = new FakeWts();
        Udp = new FakeUdpSender();
        Downloader = new FakeDownloader(Path.Combine(Root, "downloads"));
        Paths = new ProtectionPaths(Path.Combine(Root, "ProgramData"), Path.Combine(Root, "ProgramFiles"), Path.Combine(Root, "System32"));
        Directory.CreateDirectory(Paths.ProgramData);
        Engine.FilesCurrentExclusions = [Paths.AgentStateDirectory];
        configure?.Invoke(this);
        RebuildRuntime();
    }

    public string Root { get; }

    public FakeClock Clock { get; }

    public FakeEngine Engine { get; }

    public CapturingLogger Log { get; }

    public FakeProcessRunner Processes { get; }

    public FakeWts Wts { get; }

    public FakeUdpSender Udp { get; }

    public FakeDownloader Downloader { get; }

    public ProtectionPaths Paths { get; }

    /// <summary>Where reports come from. Defaults to the simulated engine; tests replace it to script probe reports.</summary>
    public IProtectionReportSource ReportSource { get; set; } = null!;

    public bool EnginePipeExists { get; set; } = true;

    public ProtectionReportService Reports { get; private set; } = null!;

    public ProtectionRuntime Runtime { get; private set; } = null!;

    /// <summary>Builds the report service and runtime again (after the test replaced <see cref="ReportSource"/>).</summary>
    public void RebuildRuntime()
    {
        ReportSource ??= new EngineBackedReportSource(Engine);
        Reports = new ProtectionReportService(
            Engine,
            ReportSource,
            Log,
            new ProtectionReportServiceOptions { Clock = () => Clock.Now, EnginePipeExists = () => EnginePipeExists });
        Runtime = CreateRuntime();
    }

    /// <summary>A runtime made only of this environment's fakes (never a real process runner, session API, socket or downloader).</summary>
    public ProtectionRuntime CreateRuntime(
        Func<TimeSpan, CancellationToken, Task>? delay = null,
        IUdpSender? udp = null,
        Action<string>? harden = null,
        Func<ProtectionPaths, string?>? engineVersionOnDisk = null) => new()
    {
        Engine = Engine,
        Reports = Reports,
        Log = Log,
        Processes = Processes,
        Wts = Wts,
        Udp = udp ?? Udp,
        Downloader = Downloader,
        Paths = Paths,
        Clock = () => Clock.Now,
        Delay = delay ?? ((_, _) => Task.CompletedTask),
        HardenDirectory = harden,
        ReadInstalledEngineVersion = engineVersionOnDisk ?? (_ => null), // never the real file system
    };

    /// <summary>All text files under the temp root joined (to prove a secret was never written anywhere).</summary>
    public string AllFileText()
    {
        var text = new StringBuilder();
        foreach (string file in Directory.EnumerateFiles(Root, "*", SearchOption.AllDirectories))
        {
            try
            {
                text.AppendLine(File.ReadAllText(file));
            }
            catch (IOException)
            {
                // Unreadable binary or locked file: not a place a secret would be written as text.
            }
        }

        return text.ToString();
    }

    public void Dispose()
    {
        for (int attempt = 1; attempt <= 5; attempt++)
        {
            try
            {
                if (Directory.Exists(Root))
                {
                    Directory.Delete(Root, recursive: true);
                }

                return;
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                Thread.Sleep(30 * attempt); // a virus scanner may have a file or a folder open for a moment; best effort in the end
            }
        }
    }
}

/// <summary>Builders for envelopes and payloads used by the handler tests.</summary>
public static class Envelopes
{
    public static CommandEnvelopeDto Make(string type, object payload, string? commandId = null)
    {
        string json = JsonSerializer.Serialize(payload);
        var payloadDictionary = JsonSerializer.Deserialize<Dictionary<string, object?>>(json)!;
        return new CommandEnvelopeDto
        {
            Schema = "dms.command.v1",
            CommandId = commandId ?? Guid.NewGuid().ToString(),
            DeviceId = Guid.NewGuid().ToString(),
            Sequence = 1,
            Nonce = Guid.NewGuid().ToString("N"),
            IssuedAt = DateTimeOffset.UtcNow,
            ExpiresAt = DateTimeOffset.UtcNow.AddHours(1),
            Type = type,
            Payload = payloadDictionary,
            // Payload-hash enforcement is the default, so a test envelope carries a correct hash like the server's.
            PayloadSha256 = Convert.ToHexString(System.Security.Cryptography.SHA256.HashData(System.Text.Encoding.UTF8.GetBytes(JsonSerializer.Serialize(payloadDictionary)))).ToLowerInvariant(),
        };
    }

    public static SignedCommandDto Signed(string type, object payload, string? commandId = null) => new()
    {
        Envelope = Make(type, payload, commandId),
        Signature = new SignatureDto { Kid = "test", Alg = "Ed25519", Sig = "AAAA" },
    };

    public static string NewId() => Guid.NewGuid().ToString();

    public static JsonElement Json(object? value) => JsonSerializer.SerializeToElement(value);
}
