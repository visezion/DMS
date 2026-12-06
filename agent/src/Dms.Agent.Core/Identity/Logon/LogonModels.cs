using System.Text.Json;
using System.Text.Json.Serialization;
using System.Text.RegularExpressions;

namespace Dms.Agent.Core.Identity.Logon;

/// <summary>One file of the package: a relative path and its SHA-256.</summary>
public sealed record ManifestFile(string Path, string Sha256);

/// <summary>
/// <c>identity-manifest.json</c> at the root of the package: <c>{ "version", "clsid", "files": [ { "path", "sha256" } ] }</c>. The package must carry the
/// credential provider DLL and the service executable; every file listed is hash-checked before anything is installed.
/// </summary>
public sealed class IdentityManifest
{
    public string Version { get; private init; } = string.Empty;

    /// <summary>The COM class id of the provider, braces and lower case, e.g. <c>{0a1b...}</c>.</summary>
    public string Clsid { get; private init; } = string.Empty;

    /// <summary>The COM class id of the optional "University sign-in only" filter (0.2.0 and later), or <c>null</c>.</summary>
    public string? FilterClsid { get; private init; }

    public IReadOnlyList<ManifestFile> Files { get; private init; } = [];

    public static IdentityManifest Parse(string json)
    {
        JsonElement root;
        try
        {
            root = JsonDocument.Parse(json).RootElement;
        }
        catch (JsonException)
        {
            throw new LogonStepException("E_MANIFEST", "The package manifest is not valid JSON.");
        }

        if (root.ValueKind != JsonValueKind.Object)
        {
            throw new LogonStepException("E_MANIFEST", "The package manifest must be a JSON object.");
        }

        string version = Text(root, "version");
        if (!LogonText.VersionPattern().IsMatch(version))
        {
            throw new LogonStepException("E_MANIFEST", "The manifest 'version' is not valid.");
        }

        if (!Guid.TryParse(Text(root, "clsid"), out Guid clsid))
        {
            throw new LogonStepException("E_MANIFEST", "The manifest 'clsid' is not a GUID.");
        }

        if (!root.TryGetProperty("files", out JsonElement filesElement) || filesElement.ValueKind != JsonValueKind.Array || filesElement.GetArrayLength() is 0 or > 200)
        {
            throw new LogonStepException("E_MANIFEST", "The manifest 'files' must list between 1 and 200 files.");
        }

        var files = new List<ManifestFile>();
        foreach (JsonElement item in filesElement.EnumerateArray())
        {
            string path = item.ValueKind == JsonValueKind.Object ? Text(item, "path") : string.Empty;
            string sha = item.ValueKind == JsonValueKind.Object ? Text(item, "sha256") : string.Empty;
            if (!IsSafeRelativePath(path))
            {
                throw new LogonStepException("E_MANIFEST", $"The manifest lists an unsafe file path '{path}'.");
            }

            if (!LogonText.Sha256Pattern().IsMatch(sha))
            {
                throw new LogonStepException("E_MANIFEST", $"The manifest has no valid sha256 for '{path}'.");
            }

            files.Add(new ManifestFile(path.Replace('/', '\\'), sha.ToLowerInvariant()));
        }

        foreach (string required in new[] { LogonPaths.ProviderDllName, LogonPaths.ServiceExeName })
        {
            if (!files.Any(f => string.Equals(f.Path, required, StringComparison.OrdinalIgnoreCase)))
            {
                throw new LogonStepException("E_MANIFEST", $"The manifest does not list the required file '{required}'.");
            }
        }

        string? filterClsid = null;
        if (root.TryGetProperty("filter_clsid", out JsonElement filterElement) && filterElement.ValueKind != JsonValueKind.Null)
        {
            if (filterElement.ValueKind != JsonValueKind.String || !Guid.TryParse(filterElement.GetString(), out Guid filter) || filter == clsid)
            {
                throw new LogonStepException("E_MANIFEST", "The manifest 'filter_clsid' is not a GUID different from 'clsid'.");
            }

            filterClsid = filter.ToString("B").ToLowerInvariant();
        }

        return new IdentityManifest { Version = version, Clsid = clsid.ToString("B").ToLowerInvariant(), FilterClsid = filterClsid, Files = files };
    }

    /// <summary>Relative, no drive, no <c>..</c>, no empty or reserved segments.</summary>
    public static bool IsSafeRelativePath(string path)
    {
        if (string.IsNullOrWhiteSpace(path) || path.Length > 200 || System.IO.Path.IsPathRooted(path) || path.Contains(':'))
        {
            return false;
        }

        return path.Split('/', '\\').All(s => s.Length > 0 && s != "." && s != ".." && s.IndexOfAny(System.IO.Path.GetInvalidFileNameChars()) < 0);
    }

    private static string Text(JsonElement element, string name) =>
        element.TryGetProperty(name, out JsonElement value) && value.ValueKind == JsonValueKind.String ? value.GetString() ?? string.Empty : string.Empty;
}

/// <summary>What the agent remembers about its own install. Stored in <c>agent-state.json</c> in the data folder.</summary>
public sealed class LogonInstallState
{
    [JsonPropertyName("version")]
    public string? Version { get; set; }

    [JsonPropertyName("clsid")]
    public string? Clsid { get; set; }

    [JsonPropertyName("previous_version")]
    public string? PreviousVersion { get; set; }

    [JsonPropertyName("previous_clsid")]
    public string? PreviousClsid { get; set; }

    [JsonPropertyName("filter_clsid")]
    public string? FilterClsid { get; set; }

    [JsonPropertyName("installed_at")]
    public DateTimeOffset? InstalledAt { get; set; }

    /// <summary>Set when the crash guard took the provider out; cleared by the next successful install.</summary>
    [JsonPropertyName("crash_unregistered")]
    public bool CrashUnregistered { get; set; }

    [JsonPropertyName("crash_unregistered_at")]
    public DateTimeOffset? CrashUnregisteredAt { get; set; }

    /// <summary>True while the agent has set the Windows policy <c>DontDisplayLastUserName=1</c> for university_only; <see cref="PriorDontDisplayLastUserName"/> is what to put back.</summary>
    [JsonPropertyName("last_user_policy_managed")]
    public bool LastUserPolicyManaged { get; set; }

    /// <summary>The value the policy had before the agent changed it; <c>null</c> means the value did not exist.</summary>
    [JsonPropertyName("prior_dont_display_last_user_name")]
    public int? PriorDontDisplayLastUserName { get; set; }
}

/// <summary>Loads and saves <see cref="LogonInstallState"/> atomically.</summary>
public sealed class LogonStateStore(LogonPaths paths)
{
    private static readonly JsonSerializerOptions Options = new() { WriteIndented = true };

    public LogonInstallState Load()
    {
        try
        {
            return File.Exists(paths.StateFile) ? JsonSerializer.Deserialize<LogonInstallState>(File.ReadAllText(paths.StateFile)) ?? new() : new();
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            return new();
        }
    }

    public void Save(LogonInstallState state) => AtomicFile.Write(paths.StateFile, JsonSerializer.Serialize(state, Options));
}

/// <summary>Write to a temporary file in the same folder, then move it over the target, so a reader never sees half a file.</summary>
internal static class AtomicFile
{
    public static void Write(string path, string content, Action<string>? restrict = null)
    {
        string? dir = System.IO.Path.GetDirectoryName(path);
        if (!string.IsNullOrEmpty(dir))
        {
            Directory.CreateDirectory(dir);
        }

        string temp = path + "." + Guid.NewGuid().ToString("N") + ".tmp";
        try
        {
            File.WriteAllText(temp, content, new System.Text.UTF8Encoding(false));
            restrict?.Invoke(temp);
            Protection.SafeFile.ReplaceWithRetry(temp, path);
        }
        finally
        {
            if (File.Exists(temp))
            {
                File.Delete(temp);
            }
        }
    }
}

/// <summary>
/// The payload of <c>identity_logon_configure</c>, validated, and the <c>config.json</c> the logon service reads. URLs must be https, the CA bundle must
/// parse as PEM certificates, timeouts are bounded.
/// </summary>
public sealed class LogonConfig
{
    public const int MinTimeoutMs = 500;
    public const int MaxTimeoutMs = 30000;
    public const int DefaultTimeoutMs = 4000;
    public const int MaxBridges = 8;

    [JsonPropertyName("schema")]
    public int Schema { get; set; } = 1;

    [JsonPropertyName("bridges")]
    public List<string> Bridges { get; set; } = [];

    [JsonPropertyName("bridge_ca_pem")]
    public string BridgeCaPem { get; set; } = string.Empty;

    [JsonPropertyName("bridge_timeout_ms")]
    public int BridgeTimeoutMs { get; set; } = DefaultTimeoutMs;

    /// <summary>
    /// Legacy key, kept for logon services that predate <see cref="SignInAvailability"/>: <c>native</c> or <c>deny</c>. For <c>offline_grace</c> it holds <c>deny</c>,
    /// so an OLD service (which maps every value but "deny" to native) stays strict.
    /// </summary>
    [JsonPropertyName("on_bridge_unavailable")]
    public string OnBridgeUnavailable { get; set; } = "deny";

    /// <summary>What happens when DMS cannot be reached: <c>deny</c> (default, strict online), <c>offline_grace</c> or <c>native</c> (legacy, insecure). Read by logon services 0.3 and later.</summary>
    [JsonPropertyName("sign_in_availability")]
    public string SignInAvailability { get; set; } = "deny";

    /// <summary>Length of the offline grace window in hours (1 to 720).</summary>
    [JsonPropertyName("offline_grace_hours")]
    public int OfflineGraceHours { get; set; } = 24;

    [JsonPropertyName("tile_label")]
    public string TileLabel { get; set; } = string.Empty;

    [JsonPropertyName("tile_help")]
    public string TileHelp { get; set; } = string.Empty;

    [JsonPropertyName("netbios_domain")]
    public string NetbiosDomain { get; set; } = string.Empty;

    [JsonPropertyName("realm")]
    public string Realm { get; set; } = string.Empty;

    /// <summary>When true the sign-in tile hides every other Windows sign-in option (Safe Mode, remote sessions and UAC are never filtered).</summary>
    [JsonPropertyName("university_only")]
    public bool UniversityOnly { get; set; }

    [JsonPropertyName("updated_at")]
    public DateTimeOffset UpdatedAt { get; set; }

    public static LogonConfig FromPayload(Dms.Agent.Core.Protection.PayloadReader payload)
    {
        var config = new LogonConfig();
        var bridges = new List<string>();
        if (payload.Raw.ValueKind == JsonValueKind.Object && payload.Raw.TryGetProperty("bridges", out JsonElement bridgeArray) && bridgeArray.ValueKind == JsonValueKind.Array)
        {
            foreach (JsonElement item in bridgeArray.EnumerateArray())
            {
                if (item.ValueKind != JsonValueKind.String)
                {
                    throw new LogonStepException("E_PAYLOAD", "'bridges' must contain URL strings.");
                }

                bridges.Add(item.GetString() ?? string.Empty);
            }
        }

        if (bridges.Count is 0 || bridges.Count > MaxBridges)
        {
            throw new LogonStepException("E_PAYLOAD", $"'bridges' must list between 1 and {MaxBridges} URLs.");
        }

        foreach (string raw in bridges)
        {
            if (!Uri.TryCreate(raw.Trim(), UriKind.Absolute, out Uri? uri) || uri.Scheme != Uri.UriSchemeHttps || string.IsNullOrEmpty(uri.Host)
                || !string.IsNullOrEmpty(uri.UserInfo) || !string.IsNullOrEmpty(uri.Query) || !string.IsNullOrEmpty(uri.Fragment))
            {
                throw new LogonStepException("E_PAYLOAD", "Every bridge must be an https URL without credentials, query or fragment.");
            }

            config.Bridges.Add(uri.GetLeftPart(UriPartial.Path).TrimEnd('/'));
        }

        string pem = payload.RequireString("bridge_ca_pem").Trim();
        if (pem.Contains("PRIVATE KEY", StringComparison.OrdinalIgnoreCase))
        {
            throw new LogonStepException("E_PAYLOAD", "'bridge_ca_pem' must contain certificates only.");
        }

        var certificates = new System.Security.Cryptography.X509Certificates.X509Certificate2Collection();
        try
        {
            certificates.ImportFromPem(pem);
        }
        catch (System.Security.Cryptography.CryptographicException)
        {
            throw new LogonStepException("E_PAYLOAD", "'bridge_ca_pem' is not a valid PEM certificate bundle.");
        }

        try
        {
            if (certificates.Count is 0 or > 10)
            {
                throw new LogonStepException("E_PAYLOAD", "'bridge_ca_pem' must hold between 1 and 10 certificates.");
            }
        }
        finally
        {
            foreach (var certificate in certificates)
            {
                certificate.Dispose();
            }
        }

        config.BridgeCaPem = pem;

        int timeout = payload.GetInt("bridge_timeout_ms") ?? DefaultTimeoutMs;
        if (timeout is < MinTimeoutMs or > MaxTimeoutMs)
        {
            throw new LogonStepException("E_PAYLOAD", $"'bridge_timeout_ms' must be between {MinTimeoutMs} and {MaxTimeoutMs}.");
        }

        config.BridgeTimeoutMs = timeout;

        // "sign_in_availability" is the current key; a payload from an older backend only has "on_bridge_unavailable". A missing value means deny.
        string legacy = (payload.GetString("on_bridge_unavailable") ?? "deny").Trim().ToLowerInvariant();
        if (legacy is not ("native" or "deny"))
        {
            throw new LogonStepException("E_PAYLOAD", "'on_bridge_unavailable' must be 'native' or 'deny'.");
        }

        string mode = (payload.GetString("sign_in_availability") ?? legacy).Trim().ToLowerInvariant();
        if (mode is not ("deny" or "offline_grace" or "native"))
        {
            throw new LogonStepException("E_PAYLOAD", "'sign_in_availability' must be 'deny', 'offline_grace' or 'native'.");
        }

        int graceHours = payload.GetInt("offline_grace_hours") ?? 24;
        if (graceHours is < 1 or > 720)
        {
            throw new LogonStepException("E_PAYLOAD", "'offline_grace_hours' must be between 1 and 720.");
        }

        config.SignInAvailability = mode;
        config.OfflineGraceHours = graceHours;
        config.OnBridgeUnavailable = mode == "offline_grace" ? "deny" : mode;
        config.TileLabel = Bounded(payload.GetString("tile_label"), "tile_label", 64);
        config.TileHelp = Bounded(payload.GetString("tile_help"), "tile_help", 256);

        string netbios = (payload.GetString("netbios_domain") ?? string.Empty).Trim();
        if (netbios.Length > 0 && !Regex.IsMatch(netbios, "^[A-Za-z0-9][A-Za-z0-9-]{0,14}$"))
        {
            throw new LogonStepException("E_PAYLOAD", "'netbios_domain' is not a valid NetBIOS name.");
        }

        string realm = (payload.GetString("realm") ?? string.Empty).Trim();
        if (realm.Length > 0 && !Regex.IsMatch(realm, @"^[A-Za-z0-9][A-Za-z0-9.-]{0,252}$"))
        {
            throw new LogonStepException("E_PAYLOAD", "'realm' is not a valid DNS name.");
        }

        if (payload.Raw.ValueKind == JsonValueKind.Object && payload.Raw.TryGetProperty("university_only", out JsonElement universityOnly) && universityOnly.ValueKind != JsonValueKind.Null)
        {
            if (universityOnly.ValueKind is not (JsonValueKind.True or JsonValueKind.False))
            {
                throw new LogonStepException("E_PAYLOAD", "'university_only' must be true or false.");
            }

            config.UniversityOnly = universityOnly.GetBoolean();
        }

        config.NetbiosDomain = netbios;
        config.Realm = realm;
        return config;
    }

    private static string Bounded(string? value, string name, int max)
    {
        string text = (value ?? string.Empty).Trim();
        if (text.Length > max || text.Any(char.IsControl))
        {
            throw new LogonStepException("E_PAYLOAD", $"'{name}' must be plain text of at most {max} characters.");
        }

        return text;
    }
}
