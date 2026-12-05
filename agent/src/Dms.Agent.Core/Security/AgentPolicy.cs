using System.Text.Json;
using System.Text.Json.Serialization;

namespace Dms.Agent.Core.Security;

public sealed class RunCommandPolicy
{
    /// <summary>Off unless a signed server policy turns it on.</summary>
    [JsonPropertyName("enabled")]
    public bool Enabled { get; set; }

    /// <summary>When not empty, only scripts with one of these SHA-256 hashes (lower-case hex of the UTF-8 script) run.</summary>
    [JsonPropertyName("allowlist_sha256")]
    public List<string> AllowlistSha256 { get; set; } = [];
}

public sealed class PackageSigningKeyPolicy
{
    [JsonPropertyName("kid")]
    public string Kid { get; set; } = string.Empty;

    [JsonPropertyName("public_key_base64")]
    public string PublicKeyBase64 { get; set; } = string.Empty;
}

public sealed class InventoryPolicy
{
    /// <summary>Full inventory every N minutes in delta mode (15..1440).</summary>
    [JsonPropertyName("full_interval_minutes")]
    public int? FullIntervalMinutes { get; set; }

    /// <summary>Collect and compare every N seconds in delta mode (60..3600).</summary>
    [JsonPropertyName("collect_interval_seconds")]
    public int? CollectIntervalSeconds { get; set; }
}

/// <summary>
/// The agent policy that only a signed server command (<c>set_agent_policy</c>) can change. Everything is off or closed until then.
/// </summary>
public sealed class AgentPolicy
{
    public const string SchemaName = "dms.agent-policy.v1";

    [JsonPropertyName("schema")]
    public string Schema { get; set; } = SchemaName;

    /// <summary>Strictly increasing: an older or equal policy is refused (no rollback to a looser policy).</summary>
    [JsonPropertyName("version")]
    public long Version { get; set; }

    [JsonPropertyName("run_command")]
    public RunCommandPolicy RunCommand { get; set; } = new();

    /// <summary>Origins (<c>https://host[:port]</c>) that artifacts may be downloaded from besides the configured DMS server.</summary>
    [JsonPropertyName("download_origins")]
    public List<string> DownloadOrigins { get; set; } = [];

    /// <summary>Every downloaded package must carry a valid Ed25519 signature (otherwise the signature is verified when present).</summary>
    [JsonPropertyName("require_package_signature")]
    public bool RequirePackageSignature { get; set; }

    /// <summary>Extra package-signing keys besides the pinned root (installers; agent updates only ever accept the pinned root).</summary>
    [JsonPropertyName("package_signing_keys")]
    public List<PackageSigningKeyPolicy> PackageSigningKeys { get; set; } = [];

    [JsonPropertyName("inventory")]
    public InventoryPolicy Inventory { get; set; } = new();

    public static AgentPolicy Default => new();
}

public interface IAgentPolicyProvider
{
    AgentPolicy Current { get; }
}

/// <summary>Persists the agent policy in the SYSTEM-only <c>Security</c> folder.</summary>
public sealed class AgentPolicyStore : IAgentPolicyProvider
{
    private static readonly JsonSerializerOptions Options = new() { WriteIndented = true };
    private static readonly Lazy<AgentPolicyStore> DefaultInstance = new(() => new AgentPolicyStore(
        Path.Combine(Environment.GetEnvironmentVariable("ProgramData") ?? @"C:\ProgramData", "DMS", "Security", "agent-policy.json")));

    private readonly object _gate = new();
    private readonly string _path;
    private AgentPolicy? _cached;

    public AgentPolicyStore(string path)
    {
        _path = path;
    }

    /// <summary>The production store (the default folder).</summary>
    public static AgentPolicyStore Default => DefaultInstance.Value;

    public AgentPolicy Current
    {
        get
        {
            lock (_gate)
            {
                return _cached ??= Load();
            }
        }
    }

    /// <summary>Checks and stores a policy that arrived in a verified, signed command.</summary>
    public bool TryApply(AgentPolicy candidate, out string error)
    {
        lock (_gate)
        {
            error = string.Empty;
            if (!string.Equals(candidate.Schema, AgentPolicy.SchemaName, StringComparison.Ordinal))
            {
                error = "unsupported policy schema";
                return false;
            }

            AgentPolicy current = _cached ??= Load();
            if (candidate.Version <= current.Version)
            {
                error = $"policy version {candidate.Version} is not newer than {current.Version}";
                return false;
            }

            candidate.RunCommand.AllowlistSha256 = candidate.RunCommand.AllowlistSha256
                .Select(h => h.Trim().ToLowerInvariant())
                .Where(h => h.Length == 64 && h.All(Uri.IsHexDigit))
                .Distinct(StringComparer.Ordinal)
                .ToList();
            candidate.DownloadOrigins = candidate.DownloadOrigins
                .Select(DownloadGuard.NormalizeOrigin)
                .Where(o => o is not null)
                .Select(o => o!)
                .Distinct(StringComparer.Ordinal)
                .ToList();
            candidate.Inventory.FullIntervalMinutes = candidate.Inventory.FullIntervalMinutes is { } full ? Math.Clamp(full, 15, 1440) : null;
            candidate.Inventory.CollectIntervalSeconds = candidate.Inventory.CollectIntervalSeconds is { } collect ? Math.Clamp(collect, 60, 3600) : null;

            string? directory = Path.GetDirectoryName(_path);
            if (!string.IsNullOrEmpty(directory))
            {
                Directory.CreateDirectory(directory);
            }

            string temp = _path + "." + Guid.NewGuid().ToString("N") + ".tmp";
            File.WriteAllText(temp, JsonSerializer.Serialize(candidate, Options));
            File.Move(temp, _path, true);
            _cached = candidate;
            return true;
        }
    }

    private AgentPolicy Load()
    {
        try
        {
            if (File.Exists(_path))
            {
                return JsonSerializer.Deserialize<AgentPolicy>(File.ReadAllText(_path)) ?? AgentPolicy.Default;
            }
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            // An unreadable policy is the closed default.
        }

        return AgentPolicy.Default;
    }
}
