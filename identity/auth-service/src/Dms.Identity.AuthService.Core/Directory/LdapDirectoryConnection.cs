using System.DirectoryServices.Protocols;
using System.Net;
using System.Security.Cryptography.X509Certificates;
using Dms.Identity.AuthService.Security;

namespace Dms.Identity.AuthService.Directory;

/// <summary>Creates real LDAP connections with <c>System.DirectoryServices.Protocols</c> (wldap32 on Windows, libldap on Linux).</summary>
public sealed class LdapDirectoryConnectionFactory : IDirectoryConnectionFactory
{
    public IDirectoryConnection Create(DirectoryEndpoint endpoint) => new LdapDirectoryConnection(endpoint);
}

/// <summary>The few library calls the connection needs, so tests can check the order (STARTTLS before any bind) without a real server.</summary>
public interface ILdapTransport : IDisposable
{
    /// <summary>Upgrades the plain connection with the STARTTLS extended operation. Throws if the server refuses or the certificate is rejected.</summary>
    void StartTls();

    void Bind(NetworkCredential credential);

    DirectoryResponse Send(DirectoryRequest request, TimeSpan timeout);
}

/// <summary>The real transport over <c>System.DirectoryServices.Protocols</c>.</summary>
internal sealed class SystemLdapTransport : ILdapTransport
{
    private readonly LdapConnection _connection;

    public SystemLdapTransport(DirectoryEndpoint endpoint)
    {
        var identifier = new LdapDirectoryIdentifier(endpoint.Hosts.ToArray(), endpoint.Port, fullyQualifiedDnsHostName: false, connectionless: false);
        _connection = new LdapConnection(identifier)
        {
            AuthType = AuthType.Basic,
            AutoBind = false,
            Timeout = endpoint.OperationTimeout,
        };
        _connection.SessionOptions.ProtocolVersion = 3;
        _connection.SessionOptions.ReferralChasing = ReferralChasingOptions.None;

        // Implicit TLS only for LDAPS. STARTTLS starts on a plain socket and is upgraded in StartTls().
        _connection.SessionOptions.SecureSocketLayer = endpoint.Encryption == DirectoryEncryption.Ldaps;
        if (endpoint.Encryption != DirectoryEncryption.None)
        {
            // Always verify, for LDAPS and STARTTLS alike. The callback applies the custom CA (when configured) and the host-name rule.
            // It is set here, before any TLS handshake can happen.
            _connection.SessionOptions.VerifyServerCertificate = (_, certificate) =>
                certificate is not null && CertificateTrust.VerifyServer(new X509Certificate2(certificate), endpoint.Hosts, endpoint.CaPem);
        }
    }

    public void StartTls() => _connection.SessionOptions.StartTransportLayerSecurity(null);

    public void Bind(NetworkCredential credential) => _connection.Bind(credential);

    public DirectoryResponse Send(DirectoryRequest request, TimeSpan timeout) => _connection.SendRequest(request, timeout);

    public void Dispose() => _connection.Dispose();
}

/// <summary>
/// One LDAP connection, encrypted with LDAPS or STARTTLS (plain LDAP only for the OpenLDAP lab with <c>AllowInsecure</c>). The server
/// certificate is verified against the configured CA PEM (or the system store) and the host name is checked; there is no switch to turn
/// verification off. With STARTTLS the upgrade happens before the first bind or request, and a failed upgrade fails closed: nothing is
/// sent, and every later call on the connection fails the same way. Errors are translated into <see cref="DirectoryException"/>
/// with generic messages, so a password can never appear in an exception.
/// </summary>
/// <remarks>
/// Known limits of the library: <c>Bind</c> does not expose response controls, so the ppolicy control cannot be read on a bind
/// (the caller refines the outcome from policy attributes instead). The connect timeout is enforced with a cancellation
/// deadline around the call; the library itself only offers a per-operation timeout.
/// STARTTLS caveat: on Windows the library uses wldap32 (the certificate callback decides trust); on Linux it uses libldap, which
/// performs its own TLS setup and also honours the host's ldap.conf / OpenSSL trust settings, so verify StartTLS with the real CA on
/// each platform before relying on it.
/// </remarks>
public sealed class LdapDirectoryConnection : IDirectoryConnection
{
    private readonly DirectoryEndpoint _endpoint;
    private readonly ILdapTransport _transport;
    private readonly StuckCallTracker _stuck;
    private readonly object _tlsGate = new();
    private bool _tlsReady;
    private DirectoryException? _tlsFailure;

    // Lifetime: the transport is never disposed while a library call is still running on it (closing a wldap32 session under a
    // blocked call can hang the process), and a connection whose call missed its deadline is never used again.
    private readonly object _lifeGate = new();
    private int _inFlight;
    private bool _disposed;
    private bool _abandoned;

    public LdapDirectoryConnection(DirectoryEndpoint endpoint) : this(endpoint, new SystemLdapTransport(endpoint))
    {
    }

    public LdapDirectoryConnection(DirectoryEndpoint endpoint, ILdapTransport transport, StuckCallTracker? stuck = null)
    {
        _endpoint = endpoint;
        _transport = transport;
        _stuck = stuck ?? StuckCallTracker.Shared;
    }

    /// <summary>Makes sure the channel is protected before anything is sent. Runs on the worker thread, once; a failure is remembered (fail closed).</summary>
    private void EnsureSecure()
    {
        lock (_tlsGate)
        {
            if (_tlsFailure is not null) throw _tlsFailure;
            if (_tlsReady) return;

            try
            {
                switch (_endpoint.Encryption)
                {
                    case DirectoryEncryption.StartTls:
                        _transport.StartTls();
                        break;
                    case DirectoryEncryption.None when !_endpoint.AllowInsecure:
                        throw new DirectoryException(DirectoryErrorKind.Other, "Plain LDAP is refused unless AllowInsecure is set (lab only).");
                    default:
                        // LDAPS: implicit TLS, set up by the transport. None with AllowInsecure: nothing to do.
                        break;
                }
            }
            catch (DirectoryException ex)
            {
                _tlsFailure = ex;
                throw;
            }
            catch (Exception ex) when (ex is LdapException or DirectoryOperationException or TimeoutException or InvalidOperationException or PlatformNotSupportedException)
            {
                // Includes TlsOperationException (server refused STARTTLS, or the certificate failed verification).
                _tlsFailure = new DirectoryException(DirectoryErrorKind.Unavailable, "StartTLS could not be established; the connection was not used.", ex);
                throw _tlsFailure;
            }

            _tlsReady = true;
        }
    }

    /// <summary>A password write (<c>unicodePwd</c>) is never allowed on an unencrypted connection, whatever the caller does.</summary>
    private void GuardPasswordWrite(IEnumerable<AttributeModification> changes)
    {
        if (_endpoint.Encryption == DirectoryEncryption.None && changes.Any(c => c.Name.Equals("unicodePwd", StringComparison.OrdinalIgnoreCase)))
        {
            throw new DirectoryException(DirectoryErrorKind.Other, "Refusing to send unicodePwd over an unencrypted connection.");
        }
    }

    public Task<BindResult> BindAsync(string dn, string password, CancellationToken ct)
    {
        if (string.IsNullOrEmpty(dn) || string.IsNullOrEmpty(password))
        {
            // An empty password would be an anonymous bind, which "succeeds" without proving anything.
            return Task.FromResult(new BindResult(BindOutcome.InvalidCredentials));
        }

        return RunAsync(() =>
        {
            try
            {
                EnsureSecure(); // TLS first: the password must never be sent on a plain channel.
                _transport.Bind(new NetworkCredential(dn, password));
                return new BindResult(BindOutcome.Success);
            }
            catch (DirectoryException)
            {
                // STARTTLS failed or plain LDAP is not allowed: nothing was sent.
                return new BindResult(BindOutcome.Unavailable);
            }
            catch (LdapException ex) when (ex.ErrorCode == 49)
            {
                return new BindResult(BindOutcome.InvalidCredentials);
            }
            catch (LdapException ex) when (IsUnavailable(ex.ErrorCode))
            {
                return new BindResult(BindOutcome.Unavailable);
            }
            catch (LdapException ex)
            {
                // 53 (unwilling to perform), 50 and similar: treat as a refusal, never as success.
                return new BindResult(ex.ErrorCode == 53 ? BindOutcome.InvalidCredentials : BindOutcome.Unavailable);
            }
        }, ct);
    }

    public Task<IReadOnlyList<DirectoryEntry>> SearchAsync(string baseDn, SearchScope scope, string filter, IReadOnlyList<string> attributes, int sizeLimit, CancellationToken ct) =>
        RunAsync<IReadOnlyList<DirectoryEntry>>(() =>
        {
            var request = new SearchRequest(baseDn, filter, scope switch
            {
                SearchScope.Base => System.DirectoryServices.Protocols.SearchScope.Base,
                SearchScope.OneLevel => System.DirectoryServices.Protocols.SearchScope.OneLevel,
                _ => System.DirectoryServices.Protocols.SearchScope.Subtree,
            }, attributes.ToArray())
            { SizeLimit = sizeLimit, TimeLimit = _endpoint.OperationTimeout };

            var response = (SearchResponse)Send(request);
            var result = new List<DirectoryEntry>();
            foreach (SearchResultEntry entry in response.Entries)
            {
                var values = new Dictionary<string, IReadOnlyList<string>>(StringComparer.OrdinalIgnoreCase);
                foreach (string name in entry.Attributes.AttributeNames)
                {
                    values[name] = entry.Attributes[name].GetValues(typeof(string)).Cast<string>().ToList();
                }

                result.Add(new DirectoryEntry(entry.DistinguishedName, values));
            }

            return result;
        }, ct);

    public Task ModifyAsync(string dn, IReadOnlyList<AttributeModification> changes, CancellationToken ct) =>
        RunAsync(() =>
        {
            GuardPasswordWrite(changes);
            var request = new ModifyRequest(dn);
            foreach (var change in changes)
            {
                var mod = new DirectoryAttributeModification
                {
                    Name = change.Name,
                    Operation = change.Kind switch
                    {
                        ModificationKind.Add => DirectoryAttributeOperation.Add,
                        ModificationKind.Delete => DirectoryAttributeOperation.Delete,
                        _ => DirectoryAttributeOperation.Replace,
                    },
                };
                foreach (byte[] value in change.Values)
                {
                    mod.Add(value);
                }

                request.Modifications.Add(mod);
            }

            Send(request);
            return true;
        }, ct);

    public Task AddAsync(string dn, IReadOnlyList<AttributeModification> attributes, CancellationToken ct) =>
        RunAsync(() =>
        {
            GuardPasswordWrite(attributes);
            var request = new AddRequest(dn);
            foreach (var attribute in attributes)
            {
                var a = new DirectoryAttribute { Name = attribute.Name };
                foreach (byte[] value in attribute.Values)
                {
                    a.Add(value);
                }

                request.Attributes.Add(a);
            }

            Send(request);
            return true;
        }, ct);

    public Task<byte[]?> ExtendedAsync(string oid, byte[] requestValue, CancellationToken ct) =>
        RunAsync<byte[]?>(() =>
        {
            var response = (ExtendedResponse)Send(new ExtendedRequest(oid, requestValue));
            return response.ResponseValue;
        }, ct);

    /// <summary>Closes the connection now, or as soon as a call still running on it returns.</summary>
    public void Dispose()
    {
        lock (_lifeGate)
        {
            if (_disposed) return;
            _disposed = true;
            if (_inFlight > 0) return;
        }

        _transport.Dispose();
    }

    private void Enter()
    {
        lock (_lifeGate)
        {
            ObjectDisposedException.ThrowIf(_disposed, this);
            if (_abandoned)
            {
                throw new DirectoryException(DirectoryErrorKind.Unavailable, "An earlier call on this connection did not finish; it is not used again.");
            }

            _inFlight++;
        }
    }

    private void Leave()
    {
        lock (_lifeGate)
        {
            if (--_inFlight > 0 || !_disposed) return;
        }

        _transport.Dispose();
    }

    private DirectoryResponse Send(DirectoryRequest request)
    {
        EnsureSecure();
        try
        {
            return _transport.Send(request, _endpoint.OperationTimeout);
        }
        catch (DirectoryOperationException ex)
        {
            throw Translate(ex.Response?.ResultCode ?? ResultCode.OperationsError, ex.Response?.ErrorMessage, ex);
        }
    }

    /// <summary>
    /// Runs a blocking library call on its own thread, bounded by the connect+operation deadline and the caller's token, and
    /// normalises exceptions. A dedicated thread (not the thread pool) means a call the library never returns from cannot starve
    /// the rest of the service; such calls are counted in <see cref="StuckCallTracker"/>.
    /// </summary>
    private async Task<T> RunAsync<T>(Func<T> work, CancellationToken ct)
    {
        if (_stuck.Saturated)
        {
            throw new DirectoryException(DirectoryErrorKind.Unavailable, "Too many directory calls are stuck; new calls are refused until they return.");
        }

        Enter();
        using var deadline = CancellationTokenSource.CreateLinkedTokenSource(ct);
        deadline.CancelAfter(_endpoint.ConnectTimeout + _endpoint.OperationTimeout);
        var task = Task.Factory.StartNew(() =>
        {
            try
            {
                return work();
            }
            catch (DirectoryException)
            {
                throw;
            }
            catch (LdapException ex)
            {
                throw new DirectoryException(IsUnavailable(ex.ErrorCode) ? DirectoryErrorKind.Unavailable : DirectoryErrorKind.Other,
                    "LDAP error " + ex.ErrorCode, ex);
            }
            catch (TimeoutException ex)
            {
                throw new DirectoryException(DirectoryErrorKind.Unavailable, "The directory did not answer in time.", ex);
            }
            finally
            {
                Leave();
            }
        }, CancellationToken.None, TaskCreationOptions.LongRunning, TaskScheduler.Default);

        var finished = await Task.WhenAny(task, Task.Delay(Timeout.Infinite, deadline.Token)).ConfigureAwait(false);
        if (finished != task)
        {
            // The blocking call keeps running until the library returns; its result is ignored and the connection is retired.
            lock (_lifeGate) _abandoned = true;
            long ticket = _stuck.Add();
            _ = task.ContinueWith(t =>
            {
                _ = t.Exception;
                _stuck.Release(ticket);
            }, CancellationToken.None, TaskContinuationOptions.ExecuteSynchronously, TaskScheduler.Default);
            ct.ThrowIfCancellationRequested();
            throw new DirectoryException(DirectoryErrorKind.Unavailable, "The directory did not answer in time.");
        }

        return await task.ConfigureAwait(false);
    }

    private static DirectoryException Translate(ResultCode code, string? serverMessage, Exception inner)
    {
        var kind = code switch
        {
            ResultCode.NoSuchObject => DirectoryErrorKind.NoSuchObject,
            ResultCode.EntryAlreadyExists => DirectoryErrorKind.AlreadyExists,
            ResultCode.InsufficientAccessRights => DirectoryErrorKind.InsufficientRights,
            ResultCode.ConstraintViolation or ResultCode.UnwillingToPerform or ResultCode.ObjectClassViolation
                or ResultCode.NamingViolation or ResultCode.AttributeOrValueExists or ResultCode.InvalidAttributeSyntax => DirectoryErrorKind.ConstraintViolation,
            ResultCode.Unavailable or ResultCode.Busy or ResultCode.TimeLimitExceeded => DirectoryErrorKind.Unavailable,
            _ => DirectoryErrorKind.Other,
        };

        string detail = string.IsNullOrWhiteSpace(serverMessage) ? "" : ": " + (serverMessage.Length > 200 ? serverMessage[..200] : serverMessage);
        return new DirectoryException(kind, "LDAP result " + code + detail, inner);
    }

    // 81 server down, 85 timeout, 91 connect error, -1 generic client/transport failure.
    private static bool IsUnavailable(int code) => code is 81 or 85 or 91 or -1 or 82 or 90;
}
