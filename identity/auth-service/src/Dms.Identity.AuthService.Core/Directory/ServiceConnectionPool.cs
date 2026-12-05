using System.Collections.Concurrent;
using Microsoft.Extensions.Logging;

namespace Dms.Identity.AuthService.Directory;

/// <summary>
/// A small thread-safe pool of connections already bound as one service account. Callers borrow a connection for a single
/// operation through <see cref="ExecuteAsync{T}"/>; a connection that fails with "unavailable" is thrown away and the operation
/// is retried once on a fresh one, so a server restart does not cost a logon. At most <c>size</c> operations run at once;
/// the rest wait (bounded by their cancellation token, which callers derive from the request timeout).
/// </summary>
public sealed class ServiceConnectionPool : IDisposable
{
    private readonly IDirectoryConnectionFactory _factory;
    private readonly DirectoryEndpoint _endpoint;
    private readonly string _bindDn;
    private readonly string _bindPassword;
    private readonly ILogger _log;
    private readonly SemaphoreSlim _slots;
    private readonly ConcurrentQueue<IDirectoryConnection> _idle = new();
    private volatile bool _disposed;

    public ServiceConnectionPool(IDirectoryConnectionFactory factory, DirectoryEndpoint endpoint, string bindDn, string bindPassword, int size, ILogger log)
    {
        _factory = factory;
        _endpoint = endpoint;
        _bindDn = bindDn;
        _bindPassword = bindPassword;
        _log = log;
        _slots = new SemaphoreSlim(size, size);
    }

    /// <summary>Runs one operation on a pooled, service-account-bound connection.</summary>
    public async Task<T> ExecuteAsync<T>(Func<IDirectoryConnection, Task<T>> operation, CancellationToken ct)
    {
        ObjectDisposedException.ThrowIf(_disposed, this);
        await _slots.WaitAsync(ct).ConfigureAwait(false);
        try
        {
            for (int attempt = 0; ; attempt++)
            {
                IDirectoryConnection? connection = null;
                bool reused = attempt == 0 && _idle.TryDequeue(out connection);
                connection ??= await OpenAsync(ct).ConfigureAwait(false);
                try
                {
                    T result = await operation(connection).ConfigureAwait(false);
                    Return(connection);
                    return result;
                }
                catch (DirectoryException ex) when (ex.Kind == DirectoryErrorKind.Unavailable && attempt == 0 && reused)
                {
                    // Probably a stale idle connection: drop it and try once more on a new one.
                    connection.Dispose();
                    _log.LogDebug("Retrying directory operation on a fresh connection after: {Reason}", ex.Message);
                }
                catch (DirectoryException ex) when (ex.Kind == DirectoryErrorKind.Unavailable)
                {
                    connection.Dispose();
                    throw;
                }
                catch
                {
                    // The server answered (for example "no such object"), so the connection itself is still good.
                    Return(connection);
                    throw;
                }
            }
        }
        finally
        {
            _slots.Release();
        }
    }

    private async Task<IDirectoryConnection> OpenAsync(CancellationToken ct)
    {
        var connection = _factory.Create(_endpoint);
        try
        {
            var bind = await connection.BindAsync(_bindDn, _bindPassword, ct).ConfigureAwait(false);
            if (!bind.Succeeded)
            {
                // Say what happened without ever repeating the account password.
                throw new DirectoryException(
                    bind.Outcome == BindOutcome.Unavailable ? DirectoryErrorKind.Unavailable : DirectoryErrorKind.InvalidCredentials,
                    "The service account could not bind to the directory (" + bind.Outcome + ").");
            }

            return connection;
        }
        catch
        {
            connection.Dispose();
            throw;
        }
    }

    private void Return(IDirectoryConnection connection)
    {
        if (_disposed)
        {
            connection.Dispose();
        }
        else
        {
            _idle.Enqueue(connection);
        }
    }

    public void Dispose()
    {
        _disposed = true;
        while (_idle.TryDequeue(out var c))
        {
            c.Dispose();
        }
    }
}
