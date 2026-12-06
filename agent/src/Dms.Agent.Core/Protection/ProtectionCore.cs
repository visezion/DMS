using System.Text.Json;
using System.Text.RegularExpressions;
using Dms.Agent.Core.Protocol;
using Dms.Freeze.Client;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using FreezeErrors = Dms.Freeze.Core.ErrorCodes;

namespace Dms.Agent.Core.Protection;

/// <summary>Where the protection integration writes its diagnostics. The Windows service adapts <c>ILogger</c> to it; tests capture it.</summary>
public interface IProtectionLogger
{
    void Info(string message);

    void Warning(string message, Exception? exception = null);

    void Error(string message, Exception? exception = null);
}

/// <summary>Discards everything (the default when no logger is wired in).</summary>
public sealed class NullProtectionLogger : IProtectionLogger
{
    public static readonly NullProtectionLogger Instance = new();

    public void Info(string message)
    {
    }

    public void Warning(string message, Exception? exception = null)
    {
    }

    public void Error(string message, Exception? exception = null)
    {
    }
}

/// <summary>
/// Safety net for text that is about to be logged or written to a diagnostics file: masks the values of known secret fields
/// (the engine recovery key <c>secret_b64</c>, the local console password hash, session tokens). The integration never logs reports or
/// payloads in the first place; this makes sure that an exception message or a pasted JSON fragment cannot leak a secret either.
/// </summary>
public static partial class ProtectionLogRedactor
{
    public const string Mask = "[redacted]";

    private static readonly string[] SecretFieldNames = ["secret_b64", "password_hash", "recovery_token", "session_token"];

    // key: the field name, optionally quoted (also as it looks inside a JSON string: \"name\"), then ':' or '='.
    // value: a quoted value (also \"...\"), or an unquoted run that stops before a quote, so that a closing quote of the text around it survives.
    [GeneratedRegex("(?<key>(?:\\\\?\")?(?:secret_b64|password_hash|recovery_token|session_token)(?:\\\\?\")?\\s*[:=]\\s*)(?<value>\\\\?\"[^\"]*\"|[^\\s,;}\\]\"]+)", RegexOptions.IgnoreCase | RegexOptions.CultureInvariant)]
    private static partial Regex SecretFieldPattern();

    /// <summary>True for the names of fields whose value is a secret.</summary>
    public static bool IsSecretField(string? name) =>
        name is not null && SecretFieldNames.Contains(name, StringComparer.OrdinalIgnoreCase);

    /// <summary>Returns <paramref name="text"/> with the value of every known secret field replaced by <see cref="Mask"/>.</summary>
    public static string Sanitize(string? text)
    {
        if (string.IsNullOrEmpty(text))
        {
            return string.Empty;
        }

        return SecretFieldPattern().Replace(text, match =>
        {
            string value = match.Groups["value"].Value;
            string replacement = value.StartsWith("\\\"", StringComparison.Ordinal)
                ? "\\\"" + Mask + "\\\""
                : value.StartsWith('"') ? "\"" + Mask + "\"" : Mask;
            return match.Groups["key"].Value + replacement;
        });
    }
}

/// <summary>Wraps another logger and sanitizes every message with <see cref="ProtectionLogRedactor"/>.</summary>
public sealed class RedactingProtectionLogger(IProtectionLogger inner) : IProtectionLogger
{
    public void Info(string message) => inner.Info(ProtectionLogRedactor.Sanitize(message));

    public void Warning(string message, Exception? exception = null) => inner.Warning(ProtectionLogRedactor.Sanitize(message), exception);

    public void Error(string message, Exception? exception = null) => inner.Error(ProtectionLogRedactor.Sanitize(message), exception);
}

/// <summary>The optional <c>protection_ack</c> object of the check-in and job-result responses (contract 2.1).</summary>
public sealed class ProtectionAckDto
{
    [System.Text.Json.Serialization.JsonPropertyName("recovery_key_id")]
    public string? RecoveryKeyId { get; init; }

    [System.Text.Json.Serialization.JsonPropertyName("event_ids")]
    public List<string>? EventIds { get; init; }
}

/// <summary>The part of the job-result response the agent reads (only the acknowledgement).</summary>
public sealed class JobResultResponseDto
{
    [System.Text.Json.Serialization.JsonPropertyName("protection_ack")]
    public ProtectionAckDto? ProtectionAck { get; init; }
}

/// <summary>What <c>ApiClient</c> needs from the protection integration: the report for a check-in and the forwarding of acknowledgements.</summary>
public interface IProtectionReporter
{
    /// <summary>
    /// The <c>protection</c> object of a check-in as JSON (never <c>null</c> unless nothing could be said at all). Never throws, except for
    /// cancellation: a failing probe or engine must not break the check-in.
    /// </summary>
    Task<JsonElement?> CollectForCheckinAsync(CancellationToken cancellationToken);

    /// <summary>Forwards a server acknowledgement to the engine (<c>AckRecoveryKeyAsync</c> / <c>AckEventsAsync</c>). Never throws, except for cancellation.</summary>
    Task AcknowledgeAsync(ProtectionAckDto? acknowledgement, CancellationToken cancellationToken);
}

/// <summary>
/// A decision-sized summary of a protection report. Contains no secrets and no events.
/// <para><c>MaintenanceActive</c> means the current session is thawed for a maintenance window (the engine's <c>maintenance</c> effective
/// state); a window that is only waiting for its thaw restart does not make a protected session safe for changes.</para>
/// </summary>
public sealed record ProtectionSnapshot(
    EffectiveState EffectiveState,
    ReportSource Source,
    bool EngineInstalled,
    bool EngineReachable,
    RequestedMode? RequestedMode,
    bool MaintenanceActive,
    bool? AnyVolumeProtectedCurrent,
    bool? AnyVolumeProtectedNext,
    bool RestartRequired,
    DateTimeOffset CapturedAt,
    string? EngineVersion = null,
    bool? SystemVolumeProtectedCurrent = null)
{
    /// <summary>True only on positive evidence that writes of the current session are discarded at the next restart.</summary>
    public bool ProtectedInCurrentSession =>
        EffectiveState is EffectiveState.Protected or EffectiveState.Partial || AnyVolumeProtectedCurrent == true;

    /// <summary>
    /// True when changes on the system volume (programs, the engine, the agent) are discarded at the next restart. With the native provider a
    /// frozen data volume (D:, E:) leaves the system volume writable, so installs there stay; only when the report does not say which volume is
    /// the system volume does this fall back to <see cref="ProtectedInCurrentSession"/>.
    /// </summary>
    public bool SystemVolumeChangesDiscarded =>
        SystemVolumeProtectedCurrent ?? ProtectedInCurrentSession;

    /// <summary>True when the provider says a volume will be protected from the next session on.</summary>
    public bool ProtectedInNextSession => AnyVolumeProtectedNext == true;

    /// <summary>True when the state could not be determined (the probe failed, the engine reports an error).</summary>
    public bool Undetermined => EffectiveState is EffectiveState.Unknown or EffectiveState.Error && AnyVolumeProtectedCurrent != true;

    public static ProtectionSnapshot From(ProtectionReport report, DateTimeOffset now) => new(
        report.EffectiveState,
        report.Source,
        report.Engine.Installed,
        report.Engine.Reachable,
        report.RequestedMode,
        report.EffectiveState == EffectiveState.Maintenance,
        report.Volumes.Count == 0 ? null : report.Volumes.Any(v => v.ProtectedCurrent == true) ? true : report.Volumes.All(v => v.ProtectedCurrent == false) ? false : null,
        report.Volumes.Count == 0 ? null : report.Volumes.Any(v => v.ProtectedNext == true) ? true : report.Volumes.All(v => v.ProtectedNext == false) ? false : null,
        report.RestartRequired,
        now,
        report.Engine.Version,
        SystemVolumeProtected(report));

    private static bool? SystemVolumeProtected(ProtectionReport report)
    {
        string systemDrive = (Path.GetPathRoot(Environment.SystemDirectory) ?? "C:\\").TrimEnd('\\');
        VolumeReport? system = report.Volumes.FirstOrDefault(v => v.IsSystem == true)
            ?? report.Volumes.FirstOrDefault(v => string.Equals(v.Volume.TrimEnd('\\'), systemDrive, StringComparison.OrdinalIgnoreCase));
        return system?.ProtectedCurrent;
    }
}

/// <summary>Source of a recent <see cref="ProtectionSnapshot"/> (cached and refreshed when stale).</summary>
public interface IProtectionStateSource
{
    /// <summary>The state no older than <paramref name="maxAge"/> (a probe-sourced state may be older: the probe is slow and cached for minutes).</summary>
    Task<ProtectionSnapshot> GetSnapshotAsync(TimeSpan maxAge, CancellationToken cancellationToken);
}

/// <summary>Job type names of the DMS Freeze integration (contract section 4) and the sets the agent needs.</summary>
public static class ProtectionJobTypes
{
    public const string SetMode = "protection_set_mode";
    public const string Configure = "protection_configure";
    public const string Status = "protection_status";
    public const string Diagnostics = "protection_diagnostics";
    public const string Maintenance = "protection_maintenance";
    public const string MaintenanceCancel = "protection_maintenance_cancel";
    public const string DiscardMaintenance = "protection_discard_maintenance";
    public const string EngineInstall = "protection_engine_install";
    public const string EngineUninstall = "protection_engine_uninstall";
    public const string NativePreflight = "protection_native_preflight";
    public const string NativeInstall = "protection_native_install";
    public const string NativeUninstall = "protection_native_uninstall";
    public const string NativeBootOnce = "protection_native_boot_once";
    public const string SetLocalPassword = "protection_set_local_password";
    public const string PowerAction = "power_action";
    public const string NotifyUsers = "notify_users";
    public const string WakeOnLan = "wake_on_lan";

    /// <summary>Every job type of the integration.</summary>
    public static readonly IReadOnlySet<string> All = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
    {
        SetMode, Configure, Status, Diagnostics, Maintenance, MaintenanceCancel, DiscardMaintenance, EngineInstall, EngineUninstall,
        NativePreflight, NativeInstall, NativeUninstall, NativeBootOnce, SetLocalPassword, PowerAction, NotifyUsers, WakeOnLan,
    };

    /// <summary>Contract 4.1: the job types a maintenance task may use (the existing software handlers and <c>run_command</c>).</summary>
    public static readonly IReadOnlySet<string> MaintenanceTaskTypes = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
    {
        "install_package", "uninstall_package", "install_msi", "uninstall_msi", "install_exe", "uninstall_exe",
        "install_archive", "uninstall_archive", "install_custom", "reconcile_software_inventory", "run_command",
    };

    /// <summary>
    /// Contract section 4 ("Changes on a protected device"): jobs that change the device and keep their behaviour, but get a
    /// <c>protection_notice</c> while the current session is protected. <c>reconcile_software_inventory</c> only reads, so it is not listed.
    /// </summary>
    public static readonly IReadOnlySet<string> NoticeJobTypes = new HashSet<string>(StringComparer.OrdinalIgnoreCase)
    {
        "install_package", "uninstall_package", "install_msi", "uninstall_msi", "install_exe", "uninstall_exe",
        "install_archive", "uninstall_archive", "install_custom", "run_command", "update_agent", "gpo_refresh",
    };

    public static bool IsProtectionJob(string? jobType) => jobType is not null && All.Contains(jobType);
}

/// <summary>A payload field is missing or has the wrong type; the job fails with <c>invalid_request</c>.</summary>
public sealed class PayloadException(string message) : Exception(message);

/// <summary>Typed, defensive reading of a job payload (values may be <see cref="JsonElement"/>s or plain CLR values).</summary>
public sealed class PayloadReader
{
    private readonly JsonElement _root;

    public PayloadReader(JsonElement root)
    {
        _root = root;
    }

    public static PayloadReader From(CommandEnvelopeDto envelope) =>
        new(JsonSerializer.SerializeToElement(envelope.Payload ?? new Dictionary<string, object?>()));

    public static PayloadReader From(Dictionary<string, object?> payload) =>
        new(JsonSerializer.SerializeToElement(payload));

    public JsonElement Raw => _root;

    public bool Has(string name) => TryGet(name, out JsonElement value) && value.ValueKind != JsonValueKind.Null;

    public string? GetString(string name)
    {
        if (!TryGet(name, out JsonElement value) || value.ValueKind == JsonValueKind.Null)
        {
            return null;
        }

        if (value.ValueKind != JsonValueKind.String)
        {
            throw new PayloadException($"'{name}' must be a string.");
        }

        return value.GetString();
    }

    public string RequireString(string name)
    {
        string? value = GetString(name);
        if (string.IsNullOrWhiteSpace(value))
        {
            throw new PayloadException($"'{name}' is required.");
        }

        return value;
    }

    public int? GetInt(string name)
    {
        if (!TryGet(name, out JsonElement value) || value.ValueKind == JsonValueKind.Null)
        {
            return null;
        }

        if (value.ValueKind == JsonValueKind.Number && value.TryGetInt32(out int number))
        {
            return number;
        }

        throw new PayloadException($"'{name}' must be an integer.");
    }

    public long? GetLong(string name)
    {
        if (!TryGet(name, out JsonElement value) || value.ValueKind == JsonValueKind.Null)
        {
            return null;
        }

        if (value.ValueKind == JsonValueKind.Number && value.TryGetInt64(out long number))
        {
            return number;
        }

        throw new PayloadException($"'{name}' must be an integer.");
    }

    public bool? GetBool(string name)
    {
        if (!TryGet(name, out JsonElement value) || value.ValueKind == JsonValueKind.Null)
        {
            return null;
        }

        return value.ValueKind switch
        {
            JsonValueKind.True => true,
            JsonValueKind.False => false,
            _ => throw new PayloadException($"'{name}' must be true or false."),
        };
    }

    public PayloadReader? GetObject(string name)
    {
        if (!TryGet(name, out JsonElement value) || value.ValueKind == JsonValueKind.Null)
        {
            return null;
        }

        if (value.ValueKind != JsonValueKind.Object)
        {
            throw new PayloadException($"'{name}' must be an object.");
        }

        return new PayloadReader(value);
    }

    /// <summary>The elements of an array of objects; absent or null gives an empty list.</summary>
    public IReadOnlyList<PayloadReader> GetObjectArray(string name)
    {
        if (!TryGet(name, out JsonElement value) || value.ValueKind == JsonValueKind.Null)
        {
            return [];
        }

        if (value.ValueKind != JsonValueKind.Array)
        {
            throw new PayloadException($"'{name}' must be an array.");
        }

        var items = new List<PayloadReader>();
        foreach (JsonElement item in value.EnumerateArray())
        {
            if (item.ValueKind != JsonValueKind.Object)
            {
                throw new PayloadException($"'{name}' must contain objects.");
            }

            items.Add(new PayloadReader(item));
        }

        return items;
    }

    /// <summary>Parses the optional <c>restart</c> object ({when, delay_seconds, message}) of a payload.</summary>
    public RestartRequest? GetRestart(string name = "restart")
    {
        PayloadReader? restart = GetObject(name);
        if (restart is null)
        {
            return null;
        }

        string? when = restart.GetString("when");
        RestartWhen parsed = when switch
        {
            null or "" or "none" => RestartWhen.None,
            "now" => RestartWhen.Now,
            "if_no_users" => RestartWhen.IfNoUsers,
            _ => throw new PayloadException($"'{name}.when' must be none, now or if_no_users."),
        };

        int delay = restart.GetInt("delay_seconds") ?? 0;
        if (delay is < 0 or > 3600)
        {
            throw new PayloadException($"'{name}.delay_seconds' must be between 0 and 3600.");
        }

        if (parsed != RestartWhen.None)
        {
            delay = Math.Max(delay, RestartPolicy.MinDelaySeconds);
        }

        return new RestartRequest { When = parsed, DelaySeconds = delay, Message = restart.GetString("message") };
    }

    private bool TryGet(string name, out JsonElement value)
    {
        value = default;
        return _root.ValueKind == JsonValueKind.Object && _root.TryGetProperty(name, out value);
    }
}

/// <summary>
/// Restarts that the agent asks for are never immediate: the result of the job that asked has to be posted (and the journal written) before
/// the machine goes down, or the job stays "acknowledged" on the server for ever. The server's own default for <c>delay_seconds</c> is 0.
/// </summary>
public static class RestartPolicy
{
    /// <summary>The shortest delay of a restart or shutdown that the agent schedules, in seconds.</summary>
    public const int MinDelaySeconds = 10;
}

/// <summary>JSON helpers for putting engine objects into job results (engine wire format: snake_case, UTC timestamps).</summary>
public static class ProtectionJson
{
    public static JsonElement ToElement<T>(T value) => JsonSerializer.SerializeToElement(value, FreezeJson.Options);
}

/// <summary>Maps exceptions to the shared error codes of contract section 6.</summary>
public static class FreezeErrorMapper
{
    public static (string Code, string Message, IReadOnlyDictionary<string, object?>? Details, bool RestartRequired) Map(Exception exception)
    {
        switch (exception)
        {
            case FreezeApiException api:
                return (api.Code, api.Message, api.Details.Count == 0 ? null : api.Details, api.IsRestartRequired);
            case FreezeClientException client:
                // engine_unavailable, not_elevated, timeout, unsupported_api_version, internal_error (protocol) and invalid_request (too large).
                return (client.Code, client.Message, null, false);
            case FreezeException core:
                return (core.Code, core.Message, core.Details, core.Code == FreezeErrors.RestartRequired);
            case PayloadException payload:
                return (FreezeErrors.InvalidRequest, payload.Message, null, false);
            default:
                return (FreezeErrors.InternalError, exception.Message, null, false);
        }
    }
}
