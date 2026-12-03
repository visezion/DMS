namespace Dms.Identity.AuthService.Directory;

/// <summary>How a directory connection is protected on the wire.</summary>
public enum DirectoryEncryption
{
    /// <summary>Implicit TLS (LDAPS, port 636 by default).</summary>
    Ldaps,

    /// <summary>Plain connection (port 389 by default) upgraded with the STARTTLS extended operation before any bind.</summary>
    StartTls,

    /// <summary>No encryption. Only for the OpenLDAP lab with <c>AllowInsecure</c>; never accepted for Samba AD.</summary>
    None,
}

/// <summary>Parsing and defaults for <see cref="DirectoryEncryption"/> (config values are <c>ldaps</c>, <c>starttls</c>, <c>none</c>).</summary>
public static class DirectoryEncryptionMode
{
    public const string Default = "ldaps";

    /// <summary>Parses a config value (case-insensitive). Empty means the default (<c>ldaps</c>); anything unknown returns <c>false</c>.</summary>
    public static bool TryParse(string? value, out DirectoryEncryption mode)
    {
        switch (value?.Trim().ToLowerInvariant())
        {
            case null or "" or "ldaps":
                mode = DirectoryEncryption.Ldaps;
                return true;
            case "starttls":
                mode = DirectoryEncryption.StartTls;
                return true;
            case "none":
                mode = DirectoryEncryption.None;
                return true;
            default:
                mode = DirectoryEncryption.Ldaps;
                return false;
        }
    }

    /// <summary>Unknown values fail closed to LDAPS (validation reports them separately).</summary>
    public static DirectoryEncryption Parse(string? value) => TryParse(value, out var mode) ? mode : DirectoryEncryption.Ldaps;

    public static string ToText(DirectoryEncryption mode) => mode switch
    {
        DirectoryEncryption.StartTls => "starttls",
        DirectoryEncryption.None => "none",
        _ => "ldaps",
    };

    /// <summary>636 for LDAPS, 389 for STARTTLS and plain LDAP. An explicit port always wins.</summary>
    public static int PortFor(DirectoryEncryption mode, int? explicitPort) =>
        explicitPort ?? (mode == DirectoryEncryption.Ldaps ? 636 : 389);

    /// <summary>True when the channel is encrypted before any bind (LDAPS or STARTTLS).</summary>
    public static bool IsEncrypted(DirectoryEncryption mode) => mode != DirectoryEncryption.None;
}
