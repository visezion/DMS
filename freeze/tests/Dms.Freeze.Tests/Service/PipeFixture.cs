using System.IO.Pipes;
using System.Security.Principal;
using System.Text;
using System.Text.Json;
using Dms.Freeze.Client;
using Dms.Freeze.Core.Protocol;
using Dms.Freeze.Service.Pipe;
using Dms.Freeze.Tests.Protocol;
using Microsoft.Extensions.Logging.Abstractions;

namespace Dms.Freeze.Tests.Service;

/// <summary>Counts how often the caller is identified and optionally replaces the real answer (to simulate other kinds of caller).</summary>
internal sealed class SpyVerifier : ICallerVerifier
{
    private readonly ICallerVerifier _inner;
    private int _calls;

    public SpyVerifier(ICallerVerifier inner) => _inner = inner;

    public int Calls => _calls;

    public CallerInfo? Override { get; set; }

    public CallerInfo Identify(NamedPipeServerStream pipe)
    {
        Interlocked.Increment(ref _calls);
        return Override ?? _inner.Identify(pipe);
    }
}

/// <summary>
/// A real engine behind a real pipe server (unique pipe name, the current user allowed through the test hook) and a client for it.
/// Everything runs in this process; nothing outside it is touched.
/// </summary>
internal sealed class PipeFixture : IAsyncDisposable
{
    private PipeFixture(DispatcherFixture engine, PipeServer server, SpyVerifier verifier, string pipeName)
    {
        Engine = engine;
        Server = server;
        Verifier = verifier;
        PipeName = pipeName;
    }

    public DispatcherFixture Engine { get; }

    public PipeServer Server { get; }

    public SpyVerifier Verifier { get; }

    public string PipeName { get; }

    public static string CurrentUserSid()
    {
        using WindowsIdentity identity = WindowsIdentity.GetCurrent();
        return identity.User!.Value;
    }

    public static async Task<PipeFixture> CreateAsync(
        Func<string, PipeServerOptions>? options = null,
        OpDispatcherOptions? dispatcherOptions = null,
        Action<Dms.Freeze.Tests.Support.TestEngineHost>? configureHost = null,
        bool start = true,
        bool allowCurrentUser = true)
    {
        string name = "dms-freeze-test-" + Guid.NewGuid().ToString("N");
        string? sid = allowCurrentUser ? CurrentUserSid() : null;

        DispatcherFixture engine = await DispatcherFixture.CreateAsync(configureHost, dispatcherOptions);
        PipeServerOptions serverOptions = options?.Invoke(name) ?? new PipeServerOptions { PipeName = name, TestAllowedSid = sid };
        var verifier = new SpyVerifier(new WindowsCallerVerifier(sid));
        var server = new PipeServer(serverOptions, engine.Dispatcher, verifier, NullLogger.Instance);
        if (start)
        {
            server.Start();
        }

        return new PipeFixture(engine, server, verifier, serverOptions.PipeName);
    }

    public FreezeEngineClient Client(Func<FreezeClientOptions, FreezeClientOptions>? adjust = null)
    {
        var options = new FreezeClientOptions { PipeName = PipeName, ConnectTimeout = TimeSpan.FromSeconds(5) };
        return new FreezeEngineClient(adjust?.Invoke(options) ?? options);
    }

    public async ValueTask DisposeAsync()
    {
        await Server.DisposeAsync();
        Engine.Dispose();
    }
}

/// <summary>Speaks the framing by hand so tests can send things the real client never would.</summary>
internal sealed class RawPipeClient : IDisposable
{
    private readonly NamedPipeClientStream _pipe;

    private RawPipeClient(NamedPipeClientStream pipe) => _pipe = pipe;

    public static async Task<RawPipeClient> ConnectAsync(string pipeName)
    {
        var pipe = new NamedPipeClientStream(".", pipeName, PipeDirection.InOut, PipeOptions.Asynchronous, TokenImpersonationLevel.Identification);
        await pipe.ConnectAsync(5000);
        return new RawPipeClient(pipe);
    }

    public Task SendAsync(byte[] request) => FrameCodec.WriteAsync(_pipe, request, CancellationToken.None);

    public async Task SendRawAsync(params byte[] bytes)
    {
        await _pipe.WriteAsync(bytes);
        await _pipe.FlushAsync();
    }

    public Task SendHelloAsync(string id = "raw-1") => SendAsync(DispatcherFixture.Request("hello", id: id));

    public async Task<FrameReadResult> ReadFrameAsync(TimeSpan? timeout = null)
    {
        TimeSpan wait = timeout ?? TimeSpan.FromSeconds(10);
        try
        {
            return await FrameCodec.ReadAsync(_pipe, ProtocolLimits.MaxResponseBytes, wait, wait, CancellationToken.None);
        }
        catch (IOException)
        {
            // The server closed its end while we were reading.
            return new FrameReadResult { Status = FrameStatus.Closed };
        }
    }

    public async Task<JsonElement?> ReadJsonAsync(TimeSpan? timeout = null)
    {
        FrameReadResult frame = await ReadFrameAsync(timeout);
        if (frame.Status != FrameStatus.Ok)
        {
            return null;
        }

        using JsonDocument document = JsonDocument.Parse(frame.Payload!);
        return document.RootElement.Clone();
    }

    public static byte[] Utf8(string text) => Encoding.UTF8.GetBytes(text);

    public void Dispose() => _pipe.Dispose();
}
