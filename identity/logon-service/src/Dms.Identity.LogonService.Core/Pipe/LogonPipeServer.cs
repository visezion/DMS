using System.IO.Pipes;
using System.Security.Cryptography;
using Dms.Identity.LogonService.Protocol;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.LogonService.Pipe;

/// <summary>
/// The local named pipe server: byte mode, one request per connection, 16 KiB limit, many connections served concurrently.
/// The first instance is created with FirstPipeInstance so that another process cannot squat the name before the service starts.
/// Request buffers are zeroed in <c>finally</c> blocks on every path.
/// </summary>
public sealed class LogonPipeServer
{
    private const int MaxConcurrentConnections = 16;
    private static readonly TimeSpan ReadTimeout = TimeSpan.FromSeconds(3);
    private static readonly TimeSpan WriteTimeout = TimeSpan.FromSeconds(3);

    private readonly string _pipeName;
    private readonly Func<System.IO.Pipes.PipeSecurity> _security;
    private readonly LogonCoordinator _coordinator;
    private readonly ILogger<LogonPipeServer> _logger;
    private readonly SemaphoreSlim _slots = new(MaxConcurrentConnections, MaxConcurrentConnections);

    public LogonPipeServer(string pipeName, Func<System.IO.Pipes.PipeSecurity> security, LogonCoordinator coordinator, ILogger<LogonPipeServer> logger)
    {
        _pipeName = pipeName;
        _security = security;
        _coordinator = coordinator;
        _logger = logger;
    }

    /// <summary>Accepts connections until cancelled. Throws on start if the pipe name is already owned by another process.</summary>
    public async Task RunAsync(CancellationToken cancellationToken)
    {
        bool first = true;
        var inflight = new List<Task>();
        try
        {
            while (!cancellationToken.IsCancellationRequested)
            {
                await _slots.WaitAsync(cancellationToken).ConfigureAwait(false);
                NamedPipeServerStream? stream = null;
                try
                {
                    stream = CreateInstance(first);
                    first = false;
                    await stream.WaitForConnectionAsync(cancellationToken).ConfigureAwait(false);
                }
                catch (OperationCanceledException)
                {
                    stream?.Dispose();
                    _slots.Release();
                    break;
                }
                catch (IOException ex) when (!first)
                {
                    stream?.Dispose();
                    _slots.Release();
                    _logger.LogWarning("pipe accept failed ({Error})", ex.GetType().Name);
                    await Task.Delay(100, cancellationToken).ConfigureAwait(false);
                    continue;
                }
                catch
                {
                    stream?.Dispose();
                    _slots.Release();
                    throw;
                }

                NamedPipeServerStream connected = stream;
                Task work = Task.Run(() => ServeAsync(connected, cancellationToken), CancellationToken.None);
                lock (inflight)
                {
                    inflight.RemoveAll(t => t.IsCompleted);
                    inflight.Add(work);
                }
            }
        }
        finally
        {
            Task[] pending;
            lock (inflight)
            {
                pending = [.. inflight];
            }

            await Task.WhenAll(pending).WaitAsync(TimeSpan.FromSeconds(10)).ConfigureAwait(false) ;
        }
    }

    /// <summary>Serves exactly one request on an already connected stream (public so tests can drive it without the accept loop).</summary>
    public async Task ServeAsync(NamedPipeServerStream stream, CancellationToken cancellationToken)
    {
        byte[]? body = null;
        LogonRequest? request = null;
        try
        {
            using (stream)
            {
                LogonResponse response;
                try
                {
                    using var readCts = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
                    readCts.CancelAfter(ReadTimeout);
                    body = await PipeFraming.ReadFrameAsync(stream, PipeFraming.MaxMessageBytes, readCts.Token).ConfigureAwait(false);
                    request = LogonRequest.Parse(body);
                    CryptographicOperations.ZeroMemory(body); // the parsed request holds the only remaining copy
                    response = await _coordinator.HandleAsync(request, cancellationToken).ConfigureAwait(false);
                }
                catch (ProtocolException ex)
                {
                    _logger.LogWarning("rejected pipe message: {Reason}", ex.Message);
                    response = LogonCoordinator.BadRequest(ex.Message);
                }
                catch (OperationCanceledException) when (!cancellationToken.IsCancellationRequested)
                {
                    _logger.LogWarning("rejected pipe message: client too slow");
                    response = LogonCoordinator.BadRequest("timeout");
                }

                using var writeCts = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
                writeCts.CancelAfter(WriteTimeout);
                await PipeFraming.WriteFrameAsync(stream, response.ToJsonBytes(), writeCts.Token).ConfigureAwait(false);
                stream.WaitForPipeDrain();
            }
        }
        catch (Exception ex) when (ex is IOException or OperationCanceledException or ObjectDisposedException or InvalidOperationException)
        {
            _logger.LogWarning("pipe connection ended abnormally ({Error})", ex.GetType().Name);
        }
        catch (Exception ex)
        {
            // No exception may kill the accept loop. Only the type is logged: messages could contain request fragments.
            _logger.LogError("unexpected failure while serving a request ({Error})", ex.GetType().Name);
        }
        finally
        {
            if (body is not null)
            {
                CryptographicOperations.ZeroMemory(body);
            }

            request?.Dispose();
            _slots.Release();
        }
    }

    private NamedPipeServerStream CreateInstance(bool first)
    {
        PipeOptions options = PipeOptions.Asynchronous;
        if (first)
        {
            options |= PipeOptions.FirstPipeInstance;
        }

        return NamedPipeServerStreamAcl.Create(
            _pipeName,
            PipeDirection.InOut,
            MaxConcurrentConnections + 1,
            PipeTransmissionMode.Byte,
            options,
            PipeFraming.MaxMessageBytes,
            PipeFraming.MaxMessageBytes,
            _security());
    }
}
