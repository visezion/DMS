using System.Text.Json;

namespace Dms.Identity.LogonService.Config;

/// <summary>What the service answers when no DMS bridge could give a verdict (the "sign-in availability" policy).</summary>
public enum BridgeUnavailablePolicy
{
    /// <summary>Strict online, the default: answer unavailable. Also what every unknown or missing value means.</summary>
    Deny,

    /// <summary>Controlled offline: native fallback only for a user DMS verified successfully on this device within <see cref="LogonServiceConfig.OfflineGraceHours"/>.</summary>
    OfflineGrace,

    /// <summary>Legacy and insecure: answer ok without any check; already-aligned users still sign in natively (Windows/Samba decide).</summary>
    Native,
}

/// <summary>
/// The non-secret settings the DMS agent writes to <c>%ProgramData%\DMS\Identity\config.json</c> (contract section 5, identity_logon_configure).
/// Invalid values are replaced by safe defaults or dropped; nothing here is a secret.
/// </summary>
public sealed record LogonServiceConfig
{
    public const int DefaultBridgeTimeoutMs = 4000;
    public const int DefaultTotalBudgetMs = 7000; // the tile gives up after 8 s
    public const int DefaultOfflineGraceHours = 24;
    public const int MinOfflineGraceHours = 1;
    public const int MaxOfflineGraceHours = 720;

    public IReadOnlyList<Uri> Bridges { get; init; } = [];

    public string BridgeCaPem { get; init; } = "";

    public int BridgeTimeoutMs { get; init; } = DefaultBridgeTimeoutMs;

    public int TotalBudgetMs { get; init; } = DefaultTotalBudgetMs;

    public BridgeUnavailablePolicy OnBridgeUnavailable { get; init; } = BridgeUnavailablePolicy.Deny;

    /// <summary>Length of the offline grace window for <see cref="BridgeUnavailablePolicy.OfflineGrace"/>.</summary>
    public int OfflineGraceHours { get; init; } = DefaultOfflineGraceHours;

    public string NetbiosDomain { get; init; } = "";

    public string Realm { get; init; } = "";

    /// <summary>Read by the credential provider tile (it hides the other Windows sign-in options); the service itself behaves the same either way.</summary>
    public bool UniversityOnly { get; init; }

    /// <summary>Optional override of the device id; normally read from the CN of the device certificate.</summary>
    public string DeviceId { get; init; } = "";

    public static string DefaultPath => Path.Combine(Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData), "DMS", "Identity", "config.json");

    /// <summary>Parses the file content. Throws <see cref="JsonException"/> when the document is not a JSON object.</summary>
    public static LogonServiceConfig Parse(ReadOnlyMemory<byte> utf8)
    {
        using JsonDocument document = JsonDocument.Parse(utf8, new JsonDocumentOptions { AllowTrailingCommas = true, CommentHandling = JsonCommentHandling.Skip });
        JsonElement root = document.RootElement;
        if (root.ValueKind != JsonValueKind.Object)
        {
            throw new JsonException("config root must be an object");
        }

        var bridges = new List<Uri>();
        if (root.TryGetProperty("bridges", out JsonElement list) && list.ValueKind == JsonValueKind.Array)
        {
            foreach (JsonElement item in list.EnumerateArray())
            {
                // Only absolute https URLs are accepted: the password must never travel in clear text.
                if (item.ValueKind == JsonValueKind.String
                    && Uri.TryCreate(item.GetString(), UriKind.Absolute, out Uri? uri)
                    && uri.Scheme == Uri.UriSchemeHttps
                    && string.IsNullOrEmpty(uri.UserInfo))
                {
                    bridges.Add(uri);
                }
            }
        }

        // "sign_in_availability" (deny | offline_grace | native) is the current key. Older backends and agents only write "on_bridge_unavailable"
        // (native | deny), and a newer backend writes "deny" there for offline_grace so that an OLDER service stays strict. When the new key is
        // present it wins; every unknown, empty or missing value is deny: the safe side.
        string policy = root.TryGetProperty("sign_in_availability", out JsonElement availability)
            ? (availability.ValueKind == JsonValueKind.String ? availability.GetString() ?? "" : "")
            : Str(root, "on_bridge_unavailable");
        return new LogonServiceConfig
        {
            Bridges = bridges,
            BridgeCaPem = Str(root, "bridge_ca_pem"),
            BridgeTimeoutMs = Clamp(Int(root, "bridge_timeout_ms", DefaultBridgeTimeoutMs), 500, 6000),
            TotalBudgetMs = Clamp(Int(root, "total_timeout_ms", DefaultTotalBudgetMs), 1000, 7500),
            OnBridgeUnavailable = ParsePolicy(policy),
            OfflineGraceHours = Clamp(Int(root, "offline_grace_hours", DefaultOfflineGraceHours), MinOfflineGraceHours, MaxOfflineGraceHours),
            NetbiosDomain = Str(root, "netbios_domain").Trim(),
            Realm = Str(root, "realm").Trim(),
            UniversityOnly = root.TryGetProperty("university_only", out JsonElement universityOnly) && universityOnly.ValueKind == JsonValueKind.True,
            DeviceId = Str(root, "device_id").Trim(),
        };
    }

    internal static BridgeUnavailablePolicy ParsePolicy(string value) => value.Trim().ToLowerInvariant() switch
    {
        "native" => BridgeUnavailablePolicy.Native,
        "offline_grace" => BridgeUnavailablePolicy.OfflineGrace,
        _ => BridgeUnavailablePolicy.Deny,
    };

    private static string Str(JsonElement root, string name) =>
        root.TryGetProperty(name, out JsonElement value) && value.ValueKind == JsonValueKind.String ? value.GetString() ?? "" : "";

    private static int Int(JsonElement root, string name, int fallback) =>
        root.TryGetProperty(name, out JsonElement value) && value.ValueKind == JsonValueKind.Number && value.TryGetInt32(out int number) ? number : fallback;

    private static int Clamp(int value, int min, int max) => Math.Min(max, Math.Max(min, value));
}
