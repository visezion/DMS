using System.Text.Json;
using System.Text.Json.Nodes;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;

namespace Dms.Agent.Core.Runtime;

public sealed record SignedStateReadResult(
    bool Ok,
    string? ErrorCode,
    string? Error,
    SignedCommandDto? Command,
    JsonElement? RuleConfig);

/// <summary>
/// On-disk container for privileged content that the agent may act on after a restart (startup restore
/// manifests, autonomous remediation rules). The container holds the server-signed command envelope
/// byte-for-byte as it arrived; every read re-verifies signature, payload hash, device binding and age.
/// Plain unsigned files are never accepted.
/// </summary>
public static class SignedStateFile
{
    public const string Schema = "dms.signed-state.v1";

    /// <summary>
    /// The command keys that persisted content is verified against: the last keyset that the pinned offline root signed
    /// (<c>keyset-last-good.json</c>, re-validated on load), so the check also works at boot before the network is up.
    /// </summary>
    public static IReadOnlyList<KeysetKeyDto> TrustedCommandKeys() => AgentSecurityContext.Current.Validator.LastGoodKeys;

    public static void Write(string path, SignedCommandDto command, JsonElement? ruleConfig)
    {
        var container = new JsonObject
        {
            ["schema"] = Schema,
            ["stored_at"] = DateTimeOffset.UtcNow.ToString("O"),
            ["signed_command"] = JsonSerializer.SerializeToNode(command),
        };
        if (ruleConfig is { } config)
        {
            container["rule_config"] = JsonNode.Parse(config.GetRawText());
        }

        string? directory = Path.GetDirectoryName(path);
        if (!string.IsNullOrEmpty(directory))
        {
            Directory.CreateDirectory(directory);
        }

        string tempPath = path + $".{Guid.NewGuid():N}.tmp";
        File.WriteAllText(tempPath, container.ToJsonString());
        File.Move(tempPath, path, true);
    }

    public static SignedStateReadResult Read(
        string path,
        CommandEnvelopeVerifier verifier,
        string expectedDeviceId,
        TimeSpan maxAge,
        DateTimeOffset? nowUtc = null)
    {
        SignedCommandDto? command;
        JsonElement? ruleConfig = null;
        try
        {
            using JsonDocument document = JsonDocument.Parse(File.ReadAllText(path));
            JsonElement root = document.RootElement;
            if (root.ValueKind != JsonValueKind.Object
                || !root.TryGetProperty("schema", out JsonElement schema)
                || schema.GetString() != Schema
                || !root.TryGetProperty("signed_command", out JsonElement signed))
            {
                return Refuse(ErrorCodes.Unsigned, "file is not a server-signed container (unsigned content is never executed)");
            }

            command = JsonSerializer.Deserialize<SignedCommandDto>(signed.GetRawText());
            if (root.TryGetProperty("rule_config", out JsonElement config))
            {
                ruleConfig = config.Clone();
            }
        }
        catch (Exception ex)
        {
            return Refuse(ErrorCodes.Unsigned, $"unreadable signed container: {ex.Message}");
        }

        if (command is null)
        {
            return Refuse(ErrorCodes.Unsigned, "signed_command is empty");
        }

        try
        {
            verifier.VerifyStored(command, expectedDeviceId, maxAge, nowUtc);
        }
        catch (InvalidOperationException ex)
        {
            return Refuse(ex.Message, $"signed container failed verification: {ex.Message}");
        }

        return new SignedStateReadResult(true, null, null, command, ruleConfig);
    }

    /// <summary>Structural JSON equality (object key order is irrelevant).</summary>
    public static bool JsonEquals(JsonElement left, JsonElement right)
    {
        if (left.ValueKind != right.ValueKind)
        {
            return false;
        }

        switch (left.ValueKind)
        {
            case JsonValueKind.Object:
                var leftProps = left.EnumerateObject().ToDictionary(p => p.Name, p => p.Value, StringComparer.Ordinal);
                var rightProps = right.EnumerateObject().ToDictionary(p => p.Name, p => p.Value, StringComparer.Ordinal);
                return leftProps.Count == rightProps.Count
                    && leftProps.All(p => rightProps.TryGetValue(p.Key, out JsonElement other) && JsonEquals(p.Value, other));
            case JsonValueKind.Array:
                var leftItems = left.EnumerateArray().ToList();
                var rightItems = right.EnumerateArray().ToList();
                return leftItems.Count == rightItems.Count && leftItems.Zip(rightItems).All(pair => JsonEquals(pair.First, pair.Second));
            case JsonValueKind.String:
                return string.Equals(left.GetString(), right.GetString(), StringComparison.Ordinal);
            case JsonValueKind.Number:
                return left.GetRawText() == right.GetRawText();
            default:
                return true;
        }
    }

    public static string? ResolveEnrolledDeviceId()
    {
        // Same order as the API client: the device-id file first, the variable (fixed at service start) only as a fallback.
        try
        {
            string path = AgentBootstrapConfiguration.Load().DeviceIdPath;
            if (File.Exists(path) && Guid.TryParse(File.ReadAllText(path).Trim(), out Guid fileId) && fileId != Guid.Empty)
            {
                return fileId.ToString();
            }
        }
        catch
        {
            // Fall back to the variable; with neither, every manifest is refused (fail closed).
        }

        string? fromEnvironment = Environment.GetEnvironmentVariable("DMS_DEVICE_ID");
        if (Guid.TryParse(fromEnvironment, out Guid envId) && envId != Guid.Empty)
        {
            return envId.ToString();
        }

        return null;
    }

    private static SignedStateReadResult Refuse(string code, string message)
    {
        return new SignedStateReadResult(false, code, message, null, null);
    }
}
