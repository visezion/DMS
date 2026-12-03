using System.Text.Json;

namespace Dms.Identity.LogonService.Config;

public enum BridgeUnavailablePolicy
{
    /// <summary>Answer ok without alignment: already-aligned users still sign in natively (Windows/Samba decide).</summary>
    Native,

    /// <summary>Answer unavailable.</summary>
    Deny,
}

/// <summary>
/// The non-secret settings the DMS agent writes to <c>%ProgramData%\DMS\Identity\config.json</c> (contract section 5, identity_logon_configure).
/// Invalid values are replaced by safe defaults or dropped; nothing here is a secret.
/// </summary>
public sealed record LogonServiceConfig
{
    public const int DefaultBridgeTimeoutMs = 4000;
    public const int DefaultTotalBudgetMs = 7000; // the tile gives up after 8 s

    public IReadOnlyList<Uri> Bridges { get; init; } = [];

    public string BridgeCaPem { get; init; } = "";

    public int BridgeTimeoutMs { get; init; } = DefaultBridgeTimeoutMs;

    public int TotalBudgetMs { get; init; } = DefaultTotalBudgetMs;

    public BridgeUnavailablePolicy OnBridgeUnavailable { get; init; } = BridgeUnavailablePolicy.Native;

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

        string policy = Str(root, "on_bridge_unavailable");
        return new LogonServiceConfig
        {
            Bridges = bridges,
            BridgeCaPem = Str(root, "bridge_ca_pem"),
            BridgeTimeoutMs = Clamp(Int(root, "bridge_timeout_ms", DefaultBridgeTimeoutMs), 500, 6000),
            TotalBudgetMs = Clamp(Int(root, "total_timeout_ms", DefaultTotalBudgetMs), 1000, 7500),
            OnBridgeUnavailable = string.Equals(policy, "deny", StringComparison.OrdinalIgnoreCase) ? BridgeUnavailablePolicy.Deny : BridgeUnavailablePolicy.Native,
            NetbiosDomain = Str(root, "netbios_domain").Trim(),
            Realm = Str(root, "realm").Trim(),
            UniversityOnly = root.TryGetProperty("university_only", out JsonElement universityOnly) && universityOnly.ValueKind == JsonValueKind.True,
            DeviceId = Str(root, "device_id").Trim(),
        };
    }

    private static string Str(JsonElement root, string name) =>
        root.TryGetProperty(name, out JsonElement value) && value.ValueKind == JsonValueKind.String ? value.GetString() ?? "" : "";

    private static int Int(JsonElement root, string name, int fallback) =>
        root.TryGetProperty(name, out JsonElement value) && value.ValueKind == JsonValueKind.Number && value.TryGetInt32(out int number) ? number : fallback;

    private static int Clamp(int value, int min, int max) => Math.Min(max, Math.Max(min, value));
}
