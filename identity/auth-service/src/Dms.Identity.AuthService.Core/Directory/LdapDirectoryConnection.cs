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

/// <summary>
/// One LDAP connection over LDAPS. The server certificate is verified against the configured CA PEM (or the system store) and
/// the host name is checked; there is no switch to turn verification off. Errors are translated into <see cref="DirectoryException"/>
/// with generic messages, so a password can never appear in an exception.
/// </summary>
/// <remarks>
/// Known limits of the library: <c>Bind</c> does not expose response controls, so the ppolicy control cannot be read on a bind
/// (the caller refines the outcome from policy attributes instead). The connect timeout is enforced with a cancellation
/// deadline around the call; the library itself only offers a per-operation timeout.
/// </remarks>
public sealed class LdapDirectoryConnection : IDirectoryConnection
{
    private readonly DirectoryEndpoint _endpoint;
    private readonly LdapConnection _connection;

    public LdapDirectoryConnection(DirectoryEndpoint endpoint)
    {
        _endpoint = endpoint;
        var identifier = new LdapDirectoryIdentifier(endpoint.Hosts.ToArray(), endpoint.Port, fullyQualifiedDnsHostName: false, connectionless: false);
        _connection = new LdapConnection(identifier)
        {
            AuthType = AuthType.Basic,
            AutoBind = false,
            Timeout = endpoint.OperationTimeout,
        };
        _connection.SessionOptions.ProtocolVersion = 3;
        _connection.SessionOptions.ReferralChasing = ReferralChasingOptions.None;
        _connection.SessionOptions.SecureSocketLayer = endpoint.UseTls;
        if (endpoint.UseTls)
        {
            // Always verify. The callback applies the custom CA (when configured) and the host-name rule.
            _connection.SessionOptions.VerifyServerCertificate = (_, certificate) =>
                certificate is not null && CertificateTrust.VerifyServer(new X509Certificate2(certificate), endpoint.Hosts, endpoint.CaPem);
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
                _connection.Bind(new NetworkCredential(dn, password));
                return new BindResult(BindOutcome.Success);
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

    public void Dispose() => _connection.Dispose();

    private DirectoryResponse Send(DirectoryRequest request)
    {
        try
        {
            return _connection.SendRequest(request, _endpoint.OperationTimeout);
        }
        catch (DirectoryOperationException ex)
        {
            throw Translate(ex.Response?.ResultCode ?? ResultCode.OperationsError, ex.Response?.ErrorMessage, ex);
        }
    }

    /// <summary>Runs a blocking library call on the thread pool, bounded by the connect+operation deadline and the caller's token, and normalises exceptions.</summary>
    private async Task<T> RunAsync<T>(Func<T> work, CancellationToken ct)
    {
        using var deadline = CancellationTokenSource.CreateLinkedTokenSource(ct);
        deadline.CancelAfter(_endpoint.ConnectTimeout + _endpoint.OperationTimeout);
        var task = Task.Run(() =>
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
        }, CancellationToken.None);

        var finished = await Task.WhenAny(task, Task.Delay(Timeout.Infinite, deadline.Token)).ConfigureAwait(false);
        if (finished != task)
        {
            // The blocking call keeps running until the library times it out; its result is ignored.
            _ = task.ContinueWith(t => _ = t.Exception, TaskContinuationOptions.OnlyOnFaulted);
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
