using System.Text.Json;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;

namespace Dms.Agent.Core.Policies;

/// <summary>
/// The DMS policies this device enforces, kept so they can be checked again later (<see cref="PolicyDriftMonitor"/>). Each entry is
/// the server-signed <c>apply_policy</c> command exactly as it arrived (<see cref="SignedStateFile"/>), one file per policy version,
/// so every later read re-verifies signature, payload hash, device binding and age. A cleanup command for the version removes it,
/// and so does the server no longer listing the version for this device.
/// </summary>
public sealed class PolicyEnforcementStore(string directory)
{
    public string Directory { get; } = directory;

    /// <summary>The store's folder under the agent's security directory (the same ACL as the other signed state).</summary>
    public static string DirectoryUnder(string securityDirectory) => Path.Combine(securityDirectory, "policies");

    /// <summary>Remembers the signed command of an applied policy version (replaces an earlier copy of the same version).</summary>
    public void Remember(string policyVersionId, SignedCommandDto command)
    {
        if (!TryNormalizeId(policyVersionId, out string id))
        {
            return;
        }

        SignedStateFile.Write(PathFor(id), command, null);
    }

    public void Forget(string policyVersionId)
    {
        if (TryNormalizeId(policyVersionId, out string id))
        {
            TryDelete(PathFor(id));
        }
    }

    /// <summary>The policy version ids stored now.</summary>
    public IReadOnlyList<string> List()
    {
        if (!System.IO.Directory.Exists(Directory))
        {
            return [];
        }

        return System.IO.Directory.EnumerateFiles(Directory, "*.json")
            .Select(Path.GetFileNameWithoutExtension)
            .Where(name => name is not null && Guid.TryParse(name, out _))
            .Select(name => name!)
            .OrderBy(name => name, StringComparer.Ordinal)
            .ToList();
    }

    public string PathFor(string policyVersionId) => Path.Combine(Directory, policyVersionId + ".json");

    /// <summary>
    /// The stored policies whose signed copy still verifies (signature, payload hash, device, age), with their priority and rules, for
    /// <see cref="PolicyPrecedence"/>. Copies that do not verify are left out.
    /// </summary>
    public IReadOnlyList<PolicyPrecedence.Entry> VerifiedEntries(Transport.CommandEnvelopeVerifier verifier, string deviceId, TimeSpan maxAge)
    {
        var entries = new List<PolicyPrecedence.Entry>();
        foreach (string id in List())
        {
            SignedStateReadResult read = SignedStateFile.Read(PathFor(id), verifier, deviceId, maxAge);
            if (read.Ok && read.Command is { } command && string.Equals(command.Envelope.Type, "apply_policy", StringComparison.Ordinal)
                && PolicyPrecedence.TryRules(command.Envelope.Payload, out JsonElement rules))
            {
                entries.Add(new PolicyPrecedence.Entry(id, PolicyPrecedence.PriorityOf(command.Envelope.Payload), rules));
            }
        }

        return entries;
    }

    /// <summary><see cref="VerifiedEntries(Transport.CommandEnvelopeVerifier, string, TimeSpan)"/> with the agent's current trusted keys and device id.</summary>
    public IReadOnlyList<PolicyPrecedence.Entry> VerifiedEntries()
    {
        var verifier = new Transport.CommandEnvelopeVerifier(new Security.ReplayProtector());
        verifier.UpdateKeys(SignedStateFile.TrustedCommandKeys());
        return VerifiedEntries(verifier, SignedStateFile.ResolveEnrolledDeviceId() ?? string.Empty, PolicyDriftOptions.FromEnvironment().MaxAge);
    }

    /// <summary>The policy version id and whether this is a removal, from an apply_policy payload.</summary>
    public static (string? VersionId, bool Cleanup) Describe(IReadOnlyDictionary<string, object?> payload)
    {
        string? versionId = payload.TryGetValue("policy_version_id", out object? raw) ? AsString(raw) : null;
        bool cleanup = payload.TryGetValue("cleanup", out object? flag) && AsBool(flag);

        return (versionId is not null && TryNormalizeId(versionId, out string id) ? id : null, cleanup);
    }

    private static bool TryNormalizeId(string value, out string id)
    {
        if (Guid.TryParse(value, out Guid guid) && guid != Guid.Empty)
        {
            id = guid.ToString("D");
            return true;
        }

        id = string.Empty;
        return false;
    }

    private static string? AsString(object? value) => value switch
    {
        null => null,
        string s => s,
        JsonElement { ValueKind: JsonValueKind.String } e => e.GetString(),
        _ => value.ToString(),
    };

    private static bool AsBool(object? value) => value switch
    {
        bool b => b,
        JsonElement { ValueKind: JsonValueKind.True } => true,
        string s => bool.TryParse(s, out bool parsed) && parsed,
        _ => false,
    };

    private static void TryDelete(string path)
    {
        try
        {
            if (File.Exists(path))
            {
                File.Delete(path);
            }
        }
        catch (IOException)
        {
            // Retried at the next cleanup or listing sync.
        }
        catch (UnauthorizedAccessException)
        {
        }
    }
}
