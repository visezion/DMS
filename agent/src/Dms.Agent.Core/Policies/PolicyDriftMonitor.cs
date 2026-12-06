using System.Text.Json;
using Dms.Agent.Core.Jobs.Handlers;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;

namespace Dms.Agent.Core.Policies;

/// <summary>What the drift monitor tells the server about one policy version (POST /device/compliance-report).</summary>
public sealed record PolicyComplianceResult(string PolicyVersionId, string Status, Dictionary<string, object?> Details, DateTimeOffset CheckedAt);

/// <summary>The server side of drift checks; the agent's API client implements it, tests use a fake.</summary>
public interface IPolicyComplianceApi
{
    /// <summary>The policy versions the server assigns to this device now, or null when that is unknown (offline, error).</summary>
    Task<IReadOnlyCollection<string>?> GetAssignedPolicyVersionIdsAsync(CancellationToken cancellationToken);

    Task<bool> PostComplianceAsync(IReadOnlyList<PolicyComplianceResult> results, CancellationToken cancellationToken);
}

public sealed record PolicyDriftOptions(TimeSpan Interval, TimeSpan MaxAge, bool Remediate)
{
    /// <summary>
    /// DMS_POLICY_DRIFT_INTERVAL_MINUTES (default 30, at least 5, 0 turns drift checks off), DMS_POLICY_ENFORCEMENT_MAX_AGE_DAYS
    /// (default 180: a signed policy older than this is no longer enforced locally), DMS_POLICY_DRIFT_REMEDIATE (default true).
    /// </summary>
    public static PolicyDriftOptions FromEnvironment()
    {
        int minutes = int.TryParse(Environment.GetEnvironmentVariable("DMS_POLICY_DRIFT_INTERVAL_MINUTES"), out int m) ? m : 30;
        int days = int.TryParse(Environment.GetEnvironmentVariable("DMS_POLICY_ENFORCEMENT_MAX_AGE_DAYS"), out int d) && d > 0 ? Math.Min(d, 3650) : 180;
        bool remediate = !string.Equals(Environment.GetEnvironmentVariable("DMS_POLICY_DRIFT_REMEDIATE"), "false", StringComparison.OrdinalIgnoreCase);

        return new PolicyDriftOptions(minutes <= 0 ? TimeSpan.Zero : TimeSpan.FromMinutes(Math.Max(5, minutes)), TimeSpan.FromDays(days), remediate);
    }
}

/// <summary>
/// Continuous enforcement of DMS policies. A policy is applied once by its job; afterwards someone (or something) can change the
/// setting back. On an interval this monitor checks every policy this device keeps (<see cref="PolicyEnforcementStore"/>) without
/// changing anything, applies again the rules that drifted when their type is safe to repeat, and reports to the server when the
/// state changed or something was repaired.
///
/// Safety:
///  - It only uses the server-signed command each policy arrived with, re-verified at every run (signature, payload hash, device,
///    age); nothing written locally is ever enforced.
///  - Policies the server no longer assigns to the device are dropped (it can remove enforcement, never add any).
///  - Only rule types whose check has no side effects are checked; only settings that are safe to set again are repaired.
///    Commands, scheduled tasks, UWF, reboot restore, Workstation Protection, application control and BitLocker changes are never
///    run by the monitor; their drift (where checkable) is reported only.
///  - Audit-mode rules (enforce off) are checked and reported, never changed.
/// </summary>
public sealed class PolicyDriftMonitor
{
    /// <summary>Rule types whose check-only run has no side effects.</summary>
    public static readonly IReadOnlySet<string> CheckedTypes = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
    {
        "registry", "windows_update", "firewall", "dns", "time", "device_control", "local_group", "bitlocker", "network_adapter",
    };

    /// <summary>Rule types the monitor sets again when they drifted.</summary>
    public static readonly IReadOnlySet<string> RepairedTypes = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
    {
        "registry", "windows_update", "firewall", "dns", "time", "device_control",
    };

    private readonly PolicyEnforcementStore _store;
    private readonly PolicyApplyHandler _handler;
    private readonly IPolicyComplianceApi _api;
    private readonly CommandEnvelopeVerifier _verifier;
    private readonly bool _verifierInjected;
    private readonly Func<string?> _deviceId;
    private readonly PolicyDriftOptions _options;
    private readonly Dictionary<string, string> _lastStatus = new(StringComparer.Ordinal);
    private DateTimeOffset _lastRun = DateTimeOffset.MinValue;

    public PolicyDriftMonitor(
        PolicyEnforcementStore store,
        PolicyApplyHandler handler,
        IPolicyComplianceApi api,
        CommandEnvelopeVerifier? verifier = null,
        Func<string?>? deviceId = null,
        PolicyDriftOptions? options = null)
    {
        _store = store;
        _handler = handler;
        _api = api;
        _verifierInjected = verifier is not null;
        _verifier = verifier ?? new CommandEnvelopeVerifier(new ReplayProtector());
        _deviceId = deviceId ?? SignedStateFile.ResolveEnrolledDeviceId;
        _options = options ?? PolicyDriftOptions.FromEnvironment();
    }

    /// <summary>The monitor of the running agent: the store under its security directory, the server through its API client.</summary>
    public static PolicyDriftMonitor ForAgent(ApiClient api)
    {
        var store = new PolicyEnforcementStore(PolicyEnforcementStore.DirectoryUnder(api.SecurityContext.SecurityDirectory));
        return new PolicyDriftMonitor(store, new PolicyApplyHandler(), api);
    }

    /// <summary>One drift check when the interval has passed (or <paramref name="force"/>). Returns a summary for the log.</summary>
    public async Task<Dictionary<string, object?>> RunOnceAsync(CancellationToken cancellationToken, bool force = false)
    {
        if (_options.Interval == TimeSpan.Zero)
        {
            return new Dictionary<string, object?> { ["enabled"] = false };
        }

        if (!force && DateTimeOffset.UtcNow - _lastRun < _options.Interval)
        {
            return new Dictionary<string, object?> { ["enabled"] = true, ["skipped"] = "interval" };
        }

        _lastRun = DateTimeOffset.UtcNow;
        int dropped = 0, checkedPolicies = 0, drifted = 0, repaired = 0, refused = 0;
        var reports = new List<PolicyComplianceResult>();

        IReadOnlyCollection<string>? assigned = null;
        try
        {
            assigned = await _api.GetAssignedPolicyVersionIdsAsync(cancellationToken);
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            // Offline: keep enforcing what is stored; the list is synced at the next run.
        }

        if (assigned is not null)
        {
            var keep = new HashSet<string>(assigned, StringComparer.OrdinalIgnoreCase);
            foreach (string id in _store.List())
            {
                if (!keep.Contains(id))
                {
                    _store.Forget(id);
                    _lastStatus.Remove(id);
                    dropped++;
                }
            }
        }

        if (!_verifierInjected)
        {
            _verifier.UpdateKeys(SignedStateFile.TrustedCommandKeys());
        }

        string deviceId = _deviceId() ?? string.Empty;
        var verified = new List<(string Id, SignedStateReadResult Read)>();
        foreach (string id in _store.List())
        {
            verified.Add((id, SignedStateFile.Read(_store.PathFor(id), _verifier, deviceId, _options.MaxAge)));
        }

        // Two policies that set the same registry value differently would undo each other at every run: such values are reported as
        // conflicts and never repaired, until one of the policies is changed or removed on the server.
        ISet<string> conflicting = ConflictingRegistryTargets(verified.Where(v => v.Read.Ok && v.Read.Command is not null).Select(v => v.Read.Command!));

        foreach (var (id, read) in verified)
        {
            cancellationToken.ThrowIfCancellationRequested();
            if (!read.Ok || read.Command is null || !string.Equals(read.Command.Envelope.Type, "apply_policy", StringComparison.Ordinal))
            {
                refused++;
                if (read.ErrorCode == ErrorCodes.Expired)
                {
                    _store.Forget(id); // too old to enforce; the server sends the policy again when it is assigned again
                }

                AddIfChanged(reports, id, "error", new Dictionary<string, object?>
                {
                    ["source"] = "drift_monitor", ["error_code"] = read.ErrorCode ?? ErrorCodes.Schema,
                    ["error"] = read.Error ?? "the stored policy is not a signed apply_policy command",
                });
                continue;
            }

            if (!TryRules(read.Command, out JsonElement rules))
            {
                refused++;
                continue;
            }

            checkedPolicies++;
            var (status, details, driftCount, repairCount) = await CheckPolicyAsync(read.Command, rules, conflicting, cancellationToken);
            drifted += driftCount;
            repaired += repairCount;
            if (repairCount > 0 || driftCount > 0)
            {
                reports.Add(new PolicyComplianceResult(id, status, details, DateTimeOffset.UtcNow));
                _lastStatus[id] = status;
            }
            else
            {
                AddIfChanged(reports, id, status, details);
            }
        }

        bool reported = true;
        if (reports.Count > 0)
        {
            try
            {
                reported = await _api.PostComplianceAsync(reports, cancellationToken);
            }
            catch (Exception ex) when (ex is not OperationCanceledException)
            {
                reported = false;
            }

            if (!reported)
            {
                foreach (PolicyComplianceResult report in reports)
                {
                    _lastStatus.Remove(report.PolicyVersionId); // reported again next time
                }
            }
        }

        return new Dictionary<string, object?>
        {
            ["enabled"] = true, ["policies"] = checkedPolicies, ["dropped"] = dropped, ["refused"] = refused,
            ["drifted_rules"] = drifted, ["repaired_rules"] = repaired, ["reports"] = reports.Count, ["reported"] = reported,
        };
    }

    private async Task<(string Status, Dictionary<string, object?> Details, int Drifted, int Repaired)> CheckPolicyAsync(SignedCommandDto command, JsonElement rules, ISet<string> conflicting, CancellationToken cancellationToken)
    {
        SignedCommandDto? previous = SignedCommandContext.Current;
        SignedCommandContext.Current = command;
        try
        {
            var enforced = new Dictionary<int, bool>();
            var conflicted = new HashSet<int>();
            int position = -1;
            foreach (JsonElement rule in rules.EnumerateArray())
            {
                position++;
                if (RegistryTarget(rule) is { } target && conflicting.Contains(target.Key))
                {
                    conflicted.Add(position);
                }
            }

            PolicyApplyHandler.PolicyRunOutcome check = await _handler.RunRulesAsync(rules, (index, type, ruleEnforce) =>
            {
                enforced[index] = ruleEnforce;
                return CheckedTypes.Contains(type) ? false : null;
            }, cancellationToken);

            var driftedRows = check.Results.Where(r => r["compliant"] is false).ToList();
            var toRepair = new HashSet<int>(driftedRows
                .Where(r => _options.Remediate && r["index"] is int i && enforced.GetValueOrDefault(i) && !conflicted.Contains(i) && RepairedTypes.Contains((string?)r["type"] ?? string.Empty))
                .Select(r => (int)r["index"]!));

            var repairedRows = new List<Dictionary<string, object?>>();
            var stillDrifted = driftedRows.Where(r => r["index"] is int i && !toRepair.Contains(i)).ToList();
            if (toRepair.Count > 0)
            {
                await _handler.RunRulesAsync(rules, (index, _, _) => toRepair.Contains(index) ? true : null, cancellationToken);
                PolicyApplyHandler.PolicyRunOutcome verify = await _handler.RunRulesAsync(rules, (index, _, _) => toRepair.Contains(index) ? false : null, cancellationToken);
                foreach (var row in verify.Results)
                {
                    (row["compliant"] is true ? repairedRows : stillDrifted).Add(row);
                }
            }

            bool compliant = stillDrifted.Count == 0;
            var details = new Dictionary<string, object?>
            {
                ["source"] = "drift_monitor",
                ["checked_rules"] = check.Results.Count,
                ["drifted"] = driftedRows.Select(Summary).ToList(),
                ["repaired"] = repairedRows.Select(Summary).ToList(),
                ["still_drifted"] = stillDrifted.Select(Summary).ToList(),
                ["conflicts"] = driftedRows.Where(r => r["index"] is int i && conflicted.Contains(i)).Select(Summary).ToList(),
            };

            return (compliant ? "compliant" : "non_compliant", details, driftedRows.Count, repairedRows.Count);
        }
        finally
        {
            SignedCommandContext.Current = previous;
        }
    }

    /// <summary>Registry targets (hive, key, value name) that two or more stored policies set to different values or presence.</summary>
    private static ISet<string> ConflictingRegistryTargets(IEnumerable<SignedCommandDto> commands)
    {
        var wanted = new Dictionary<string, HashSet<string>>(StringComparer.Ordinal);
        foreach (SignedCommandDto command in commands)
        {
            if (!TryRules(command, out JsonElement rules))
            {
                continue;
            }

            foreach (JsonElement rule in rules.EnumerateArray())
            {
                if (RegistryTarget(rule) is { } target)
                {
                    if (!wanted.TryGetValue(target.Key, out HashSet<string>? values))
                    {
                        wanted[target.Key] = values = new HashSet<string>(StringComparer.OrdinalIgnoreCase);
                    }

                    values.Add(target.Value);
                }
            }
        }

        return new HashSet<string>(wanted.Where(w => w.Value.Count > 1).Select(w => w.Key), StringComparer.Ordinal);
    }

    /// <summary>An enforced registry rule's target ("HKLM\key|name", lower case) and wanted state ("present:value" or "absent").</summary>
    private static (string Key, string Value)? RegistryTarget(JsonElement rule)
    {
        if (rule.ValueKind != JsonValueKind.Object
            || !rule.TryGetProperty("type", out JsonElement type) || !string.Equals(type.GetString(), "registry", StringComparison.OrdinalIgnoreCase)
            || (rule.TryGetProperty("enforce", out JsonElement enforce) && enforce.ValueKind == JsonValueKind.False)
            || !rule.TryGetProperty("config", out JsonElement config) || config.ValueKind != JsonValueKind.Object)
        {
            return null;
        }

        string path = config.TryGetProperty("path", out JsonElement p) ? (p.GetString() ?? string.Empty) : string.Empty;
        string name = config.TryGetProperty("name", out JsonElement n) ? (n.GetString() ?? string.Empty) : string.Empty;
        if (path.Length == 0 || name.Length == 0)
        {
            return null;
        }

        path = path.Replace('/', '\\').Trim().TrimEnd('\\')
            .Replace("HKEY_LOCAL_MACHINE\\", "HKLM\\", StringComparison.OrdinalIgnoreCase)
            .Replace("HKEY_CURRENT_USER\\", "HKCU\\", StringComparison.OrdinalIgnoreCase);
        bool absent = config.TryGetProperty("ensure", out JsonElement e) && string.Equals(e.GetString(), "absent", StringComparison.OrdinalIgnoreCase);
        string value = absent ? "absent" : "present:" + (config.TryGetProperty("value", out JsonElement v) ? v.ToString() : string.Empty);

        return ((path + "|" + name).ToLowerInvariant(), value);
    }

    private static Dictionary<string, object?> Summary(Dictionary<string, object?> row) => new()
    {
        ["index"] = row.GetValueOrDefault("index"),
        ["type"] = row.GetValueOrDefault("type"),
        ["message"] = row.GetValueOrDefault("message") is string m && m.Length > 300 ? m[..300] : row.GetValueOrDefault("message"),
    };

    private void AddIfChanged(List<PolicyComplianceResult> reports, string id, string status, Dictionary<string, object?> details)
    {
        if (_lastStatus.TryGetValue(id, out string? last) && last == status)
        {
            return;
        }

        _lastStatus[id] = status;
        reports.Add(new PolicyComplianceResult(id, status, details, DateTimeOffset.UtcNow));
    }

    private static bool TryRules(SignedCommandDto command, out JsonElement rules)
    {
        rules = default;
        if (!command.Envelope.Payload.TryGetValue("rules", out object? raw) || raw is null)
        {
            return false;
        }

        rules = raw is JsonElement element ? element.Clone() : JsonSerializer.SerializeToElement(raw);
        return rules.ValueKind == JsonValueKind.Array;
    }
}
