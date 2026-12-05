using System.Text.Json;
using System.Text.Json.Serialization;

namespace Dms.Agent.Core.Identity;

/// <summary>An administrator right the agent added on request and must take away again.</summary>
public sealed class TemporaryGrant
{
    [JsonPropertyName("grant_id")] public string GrantId { get; set; } = string.Empty;
    [JsonPropertyName("account")] public string Account { get; set; } = string.Empty;
    [JsonPropertyName("group")] public string Group { get; set; } = string.Empty;
    [JsonPropertyName("granted_at")] public DateTimeOffset GrantedAt { get; set; }
    [JsonPropertyName("expires_at")] public DateTimeOffset ExpiresAt { get; set; }
    /// <summary><c>active</c> until the right was removed; then <c>expired</c> (by time) or <c>revoked</c> (by an operator).</summary>
    [JsonPropertyName("status")] public string Status { get; set; } = "active";
    [JsonPropertyName("removal_attempts")] public int RemovalAttempts { get; set; }
    [JsonPropertyName("ended_at")] public DateTimeOffset? EndedAt { get; set; }
}

/// <summary>The outcome of a rotation, kept by command id so a repeated delivery of the same command gets the same answer instead of changing the password again.</summary>
public sealed class RotationRecord
{
    [JsonPropertyName("command_id")] public string CommandId { get; set; } = string.Empty;
    [JsonPropertyName("account")] public string Account { get; set; } = string.Empty;
    [JsonPropertyName("generation")] public int Generation { get; set; }
    [JsonPropertyName("key_id")] public string KeyId { get; set; } = string.Empty;
    /// <summary>The sealed blob (ciphertext for the server key); never the password.</summary>
    [JsonPropertyName("sealed")] public string Sealed { get; set; } = string.Empty;
    [JsonPropertyName("rotated_at")] public DateTimeOffset RotatedAt { get; set; }
}

/// <summary>
/// On-disk state of the identity jobs, in the agent's state directory (restricted to SYSTEM and Administrators). It is what lets the agent
/// enforce a grant's expiry after a restart or while the server is unreachable. Files are replaced atomically.
/// </summary>
public sealed class IdentityStore
{
    private static readonly JsonSerializerOptions Json = new() { WriteIndented = true };
    private readonly string _directory;
    private readonly Action<string>? _harden;
    private readonly object _gate = new();

    public IdentityStore(string directory, Action<string>? harden = null)
    {
        _directory = directory;
        _harden = harden;
    }

    private string GrantsPath => Path.Combine(_directory, "grants.json");

    private string RotationsPath => Path.Combine(_directory, "rotations.json");

    public object Gate => _gate;

    public List<TemporaryGrant> LoadGrants() => Load<TemporaryGrant>(GrantsPath);

    public void SaveGrants(List<TemporaryGrant> grants) => Save(GrantsPath, grants);

    public List<RotationRecord> LoadRotations() => Load<RotationRecord>(RotationsPath);

    public void SaveRotations(List<RotationRecord> rotations) => Save(RotationsPath, rotations);

    private List<T> Load<T>(string path)
    {
        lock (_gate)
        {
            try
            {
                return File.Exists(path) ? JsonSerializer.Deserialize<List<T>>(File.ReadAllText(path)) ?? [] : [];
            }
            catch (Exception ex) when (ex is IOException or JsonException or UnauthorizedAccessException)
            {
                // An unreadable file must not stop the sweep of the other one; the corrupt file is kept for inspection.
                try
                {
                    File.Move(path, path + ".corrupt-" + DateTimeOffset.UtcNow.ToUnixTimeSeconds(), overwrite: true);
                }
                catch (IOException)
                {
                }

                return [];
            }
        }
    }

    private void Save<T>(string path, List<T> items)
    {
        lock (_gate)
        {
            Directory.CreateDirectory(_directory);
            _harden?.Invoke(_directory);
            string temp = path + ".tmp";
            File.WriteAllText(temp, JsonSerializer.Serialize(items, Json));
            File.Move(temp, path, overwrite: true);
        }
    }
}
