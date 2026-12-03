namespace Dms.Identity.AuthService.Directory;

/// <summary>What went wrong talking to a directory, in terms the logon logic cares about. Deliberately free of any secret.</summary>
public enum DirectoryErrorKind
{
    /// <summary>Server unreachable, TLS failed, timeout. Worth trying another connection or host.</summary>
    Unavailable,
    InvalidCredentials,
    InsufficientRights,
    NoSuchObject,
    AlreadyExists,

    /// <summary>The server refused the value (password policy, naming rule, schema).</summary>
    ConstraintViolation,
    Other,
}

public sealed class DirectoryException(DirectoryErrorKind kind, string message, Exception? inner = null) : Exception(message, inner)
{
    public DirectoryErrorKind Kind { get; } = kind;
}

/// <summary>An entry returned by a search. Attribute names are case-insensitive. Only text values are exposed; the bridge never reads binary attributes.</summary>
public sealed class DirectoryEntry(string dn, IDictionary<string, IReadOnlyList<string>>? attributes = null)
{
    private readonly Dictionary<string, IReadOnlyList<string>> _attributes =
        new(attributes ?? new Dictionary<string, IReadOnlyList<string>>(), StringComparer.OrdinalIgnoreCase);

    public string Dn { get; } = dn;

    /// <summary>First value of the attribute, or <c>null</c>.</summary>
    public string? Get(string name) => _attributes.TryGetValue(name, out var v) && v.Count > 0 ? v[0] : null;

    public IReadOnlyList<string> GetAll(string name) => _attributes.TryGetValue(name, out var v) ? v : Array.Empty<string>();
}

/// <summary>Outcome of a simple bind. <see cref="PolicyError"/> carries the ppolicy error when the server exposed one (see <see cref="PpolicyResponse"/>).</summary>
public enum BindOutcome
{
    Success,
    InvalidCredentials,
    AccountLocked,
    PasswordExpired,
    MustChangePassword,
    Unavailable,
}

public sealed record BindResult(BindOutcome Outcome, PpolicyError? PolicyError = null)
{
    public bool Succeeded => Outcome == BindOutcome.Success;
}

public enum SearchScope
{
    Base,
    OneLevel,
    Subtree,
}

public enum ModificationKind
{
    Add,
    Replace,
    Delete,
}

/// <summary>One attribute change. Values are raw bytes so <c>unicodePwd</c> can be sent as UTF-16LE. The caller owns (and zeroes) any byte array holding a password.</summary>
public sealed record AttributeModification(string Name, ModificationKind Kind, IReadOnlyList<byte[]> Values)
{
    public static AttributeModification Text(string name, ModificationKind kind, params string[] values) =>
        new(name, kind, values.Select(System.Text.Encoding.UTF8.GetBytes).ToArray());

    /// <summary>Deliberately omits the values: some of them are passwords.</summary>
    public override string ToString() => $"{Kind} {Name}";
}

/// <summary>
/// One LDAP connection. Thin on purpose so tests can substitute an in-memory fake; the real implementation wraps
/// <c>System.DirectoryServices.Protocols</c>. Implementations must never put a password into an exception message.
/// </summary>
public interface IDirectoryConnection : IDisposable
{
    /// <summary>Simple bind. A wrong password is a normal result (<see cref="BindOutcome.InvalidCredentials"/>), not an exception.</summary>
    Task<BindResult> BindAsync(string dn, string password, CancellationToken ct);

    Task<IReadOnlyList<DirectoryEntry>> SearchAsync(string baseDn, SearchScope scope, string filter, IReadOnlyList<string> attributes, int sizeLimit, CancellationToken ct);

    Task ModifyAsync(string dn, IReadOnlyList<AttributeModification> changes, CancellationToken ct);

    Task AddAsync(string dn, IReadOnlyList<AttributeModification> attributes, CancellationToken ct);

    /// <summary>Extended operation (used for the OpenLDAP Password Modify operation). Returns the response value, if any.</summary>
    Task<byte[]?> ExtendedAsync(string oid, byte[] requestValue, CancellationToken ct);
}

/// <summary>Where to connect and how long to wait. No credentials: binding is a separate call so the same factory serves service accounts and users.</summary>
/// <param name="Encryption">LDAPS, STARTTLS or none. <c>None</c> is only honoured when <paramref name="AllowInsecure"/> is set.</param>
public sealed record DirectoryEndpoint(IReadOnlyList<string> Hosts, int Port, DirectoryEncryption Encryption, string? CaPem, TimeSpan ConnectTimeout, TimeSpan OperationTimeout, bool AllowInsecure = false);

public interface IDirectoryConnectionFactory
{
    /// <summary>Creates an unbound connection. It connects lazily on first use. The caller disposes it.</summary>
    IDirectoryConnection Create(DirectoryEndpoint endpoint);
}
