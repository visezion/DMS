using System.IO.Pipes;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Protocol;
using Microsoft.Extensions.Logging;

namespace Dms.Freeze.Service.Pipe;

/// <summary>Tunables of <see cref="PipeServer"/>. The defaults are the production values.</summary>
internal sealed class PipeServerOptions
{
    /// <summary>Pipe name without the <c>\\.\pipe\</c> prefix.</summary>
    public string PipeName { get; init; } = ProtocolLimits.PipeName;

    /// <summary>Clients served at the same time. More clients wait in the pipe's queue (they see "pipe busy" and retry).</summary>
    public int Listeners { get; init; } = 6;

    /// <summary>A connection that sends nothing for this long is closed.</summary>
    public TimeSpan IdleTimeout { get; init; } = TimeSpan.FromSeconds(30);

    /// <summary>Once a frame has started it must complete within this time (slow client defence).</summary>
    public TimeSpan ReadTimeout { get; init; } = TimeSpan.FromSeconds(10);

    /// <summary>A client that does not read its response within this time is dropped.</summary>
    public TimeSpan WriteTimeout { get; init; } = TimeSpan.FromSeconds(15);

    /// <summary>Largest request frame accepted. Checked against the declared length BEFORE the body is read.</summary>
    public int MaxRequestBytes { get; init; } = ProtocolLimits.MaxRequestBytes;

    public int MaxRequestsPerConnection { get; init; } = 10_000;

    /// <summary>
    /// TEST ONLY, and only settable from code in this assembly or its test project (never read from configuration): an additional
    /// principal allowed to connect and treated like an elevated administrator, so a round trip can run in an unelevated process.
    /// </summary>
    internal string? TestAllowedSid { get; init; }
}

/// <summary>
/// The engine's named pipe server. The pipe is created by <see cref="SecurePipe"/> (DACL: SYSTEM and Administrators only, network
/// refused, name claimed exclusively). Each request is framed (4 byte length + UTF-8 JSON), the caller's token is verified for
/// EVERY request, and the payload goes to the <see cref="OpDispatcher"/>. Limits: request size, idle time, time to finish a frame,
/// time to deliver a response, number of simultaneous clients.
/// </summary>
internal sealed class PipeServer : IAsyncDisposable
{
    private readonly PipeServerOptions _options;
    private readonly OpDispatcher _dispatcher;
    private readonly ICallerVerifier _verifier;
    private readonly ILogger _logger;
    private readonly string _sddl;
    private readonly List<Task> _listeners = new();
    private readonly object _gate = new();
    private CancellationTokenSource? _cancellation;

    public PipeServer(PipeServerOptions options, OpDispatcher dispatcher, ICallerVerifier verifier, ILogger logger)
    {
        _options = options;
        _dispatcher = dispatcher;
        _verifier = verifier;
        _logger = logger;
        _sddl = SecurePipe.BuildSddl(options.TestAllowedSid);
        SecurePipe.ValidatePipeName(options.PipeName);
    }

    public string PipeName => _options.PipeName;

    /// <summary>
    /// Claims the pipe name and starts accepting clients. Throws <see cref="IOException"/> when another server already owns the
    /// name (the engine must not run two servers, and must never talk through a pipe somebody else created first).
    /// </summary>
    public void Start()
    {
        lock (_gate)
        {
            if (_cancellation is not null)
            {
                throw new InvalidOperationException("The pipe server is already running.");
            }

            NamedPipeServerStream first = SecurePipe.CreateInstance(_options.PipeName, _sddl, firstInstance: true);
            _cancellation = new CancellationTokenSource();
            CancellationToken token = _cancellation.Token;
            for (int i = 0; i < Math.Max(1, _options.Listeners); i++)
            {
                NamedPipeServerStream? initial = i == 0 ? first : null;
                _listeners.Add(Task.Run(() => ListenAsync(initial, token), CancellationToken.None));
            }
        }

        _logger.LogInformation("Engine pipe \\\\.\\pipe\\{Pipe} is listening ({Listeners} listeners).", _options.PipeName, _options.Listeners);
    }

    public async Task StopAsync()
    {
        Task[] listeners;
        CancellationTokenSource? cancellation;
        lock (_gate)
        {
            cancellation = _cancellation;
            listeners = _listeners.ToArray();
            _listeners.Clear();
            _cancellation = null;
        }

        if (cancellation is null)
        {
            return;
        }

        await cancellation.CancelAsync().ConfigureAwait(false);
        try
        {
            await Task.WhenAll(listeners).WaitAsync(TimeSpan.FromSeconds(10)).ConfigureAwait(false);
        }
        catch (Exception ex) when (ex is TimeoutException or OperationCanceledException)
        {
            _logger.LogWarning("The pipe listeners did not stop within 10 seconds.");
        }

        cancellation.Dispose();
        _logger.LogInformation("Engine pipe stopped.");
    }

    public async ValueTask DisposeAsync() => await StopAsync().ConfigureAwait(false);

    private async Task ListenAsync(NamedPipeServerStream? initial, CancellationToken token)
    {
        NamedPipeServerStream? pipe = initial;
        int failures = 0;
        try
        {
            while (!token.IsCancellationRequested)
            {
                try
                {
                    pipe ??= SecurePipe.CreateInstance(_options.PipeName, _sddl, firstInstance: false);
                    await pipe.WaitForConnectionAsync(token).ConfigureAwait(false);
                    failures = 0;
                    await ServeAsync(pipe, token).ConfigureAwait(false);
                }
                catch (OperationCanceledException) when (token.IsCancellationRequested)
                {
                    break;
                }
                catch (Exception ex)
                {
                    failures++;
                    _logger.LogWarning(ex, "Pipe listener error ({Failures} in a row).", failures);
                    try
                    {
                        await Task.Delay(TimeSpan.FromMilliseconds(Math.Min(5000, 100 * failures * failures)), token).ConfigureAwait(false);
                    }
                    catch (OperationCanceledException)
                    {
                        break;
                    }
                }
                finally
                {
                    pipe?.Dispose();
                    pipe = null;
                }
            }
        }
        finally
        {
            // A listener that is cancelled before it ever ran still owns the instance Start() created for it.
            pipe?.Dispose();
        }
    }

    private async Task ServeAsync(NamedPipeServerStream pipe, CancellationToken token)
    {
        try
        {
            for (int served = 0; served < _options.MaxRequestsPerConnection && !token.IsCancellationRequested; served++)
            {
                FrameReadResult frame = await FrameCodec.ReadAsync(
                    pipe, _options.MaxRequestBytes, _options.IdleTimeout, _options.ReadTimeout, token).ConfigureAwait(false);

                switch (frame.Status)
                {
                    case FrameStatus.Ok:
                        break;

                    case FrameStatus.TooLarge:
                        _logger.LogWarning("Rejected a request frame of {Declared} bytes (the limit is {Limit}).", frame.DeclaredLength, _options.MaxRequestBytes);
                        await SendFinalErrorAsync(pipe, $"The request is larger than the limit of {_options.MaxRequestBytes} bytes.", token).ConfigureAwait(false);
                        return;

                    case FrameStatus.Empty:
                        await SendFinalErrorAsync(pipe, "An empty frame is not a request.", token).ConfigureAwait(false);
                        return;

                    case FrameStatus.ReadTimeout:
                        _logger.LogWarning("Dropped a client that did not finish sending a request within {Seconds} seconds.", _options.ReadTimeout.TotalSeconds);
                        return;

                    default:
                        // Closed, Truncated, IdleTimeout: the connection simply ends.
                        return;
                }

                CallerInfo caller = _verifier.Identify(pipe);
                byte[] response = await _dispatcher.HandleRawAsync(frame.Payload!, caller, token).ConfigureAwait(false);
                await WriteAsync(pipe, response, token).ConfigureAwait(false);
            }
        }
        catch (OperationCanceledException) when (!token.IsCancellationRequested)
        {
            _logger.LogWarning("Dropped a client that did not read its response within {Seconds} seconds.", _options.WriteTimeout.TotalSeconds);
        }
        catch (Exception ex) when (ex is IOException or ObjectDisposedException or UnauthorizedAccessException)
        {
            _logger.LogDebug(ex, "The pipe client went away.");
        }
    }

    private async Task WriteAsync(Stream pipe, byte[] payload, CancellationToken token)
    {
        using var timeout = CancellationTokenSource.CreateLinkedTokenSource(token);
        timeout.CancelAfter(_options.WriteTimeout);
        await FrameCodec.WriteAsync(pipe, payload, timeout.Token).ConfigureAwait(false);
    }

    /// <summary>Explains why the connection is about to be closed. Best effort: the peer may already be gone.</summary>
    private async Task SendFinalErrorAsync(NamedPipeServerStream pipe, string message, CancellationToken token)
    {
        try
        {
            byte[] payload = FreezeJson.SerializeToUtf8(EngineResponse.Failure(null, ErrorCodes.InvalidRequest, message));
            await WriteAsync(pipe, payload, token).ConfigureAwait(false);

            // Closing right away could discard the response before the client has read it.
            await Task.Run(pipe.WaitForPipeDrain, CancellationToken.None).WaitAsync(TimeSpan.FromSeconds(2), token).ConfigureAwait(false);
        }
        catch (Exception ex) when (ex is IOException or TimeoutException or ObjectDisposedException or OperationCanceledException)
        {
            _logger.LogDebug(ex, "The error response could not be delivered.");
        }
    }
}
