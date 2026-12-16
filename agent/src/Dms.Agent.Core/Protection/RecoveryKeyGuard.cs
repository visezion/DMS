using System.Text.Json;
using System.Text.Json.Nodes;

namespace Dms.Agent.Core.Protection;

/// <summary>
/// The engine's recovery key is the secret that makes the offline recovery codes of this device (thaw, unlock, emergency recovery). It
/// travels to the server inside a check-in or a job result, so it must not travel in clear text: over plain http to another computer anybody on
/// the network could take it. Over https, and over http to this same computer (loopback), it is sent as the contract says.
/// <para>
/// When the transport is not safe the key is withheld and the report says so (a warning in <c>errors[]</c>), so the operator sees why the
/// server has no key for the device. The engine keeps the key until a server acknowledges it, so nothing is lost. An operator who accepts the
/// risk on a closed network sets <c>DMS_ALLOW_INSECURE_RECOVERY_KEY=true</c> on the agent.
/// </para>
/// </summary>
public static class RecoveryKeyGuard
{
    public const string AllowInsecureVariable = "DMS_ALLOW_INSECURE_RECOVERY_KEY";

    /// <summary>The report-only warning code (agent 1.15.5 and later; older agents sent <c>internal_error</c> with the same message, which read as an engine failure).</summary>
    public const string WithheldCode = "recovery_key_withheld";

    public const string WithheldMessage =
        "The recovery key was withheld because the DMS server address is not https. Use https, or set DMS_ALLOW_INSECURE_RECOVERY_KEY=true on the agent to send it anyway.";

    /// <summary>True for https and for the loopback interface of this computer.</summary>
    public static bool TransportIsSecure(Uri? baseAddress) =>
        baseAddress is not null && (string.Equals(baseAddress.Scheme, Uri.UriSchemeHttps, StringComparison.OrdinalIgnoreCase) || baseAddress.IsLoopback);

    /// <summary>True when the operator has explicitly allowed the key to travel over an unsafe transport.</summary>
    public static bool InsecureAllowed(Func<string, string?>? readVariable = null) =>
        string.Equals((readVariable ?? Environment.GetEnvironmentVariable).Invoke(AllowInsecureVariable), "true", StringComparison.OrdinalIgnoreCase);

    /// <summary>The report as it may be sent to <paramref name="baseAddress"/>: unchanged, or without its recovery key and with a warning.</summary>
    public static JsonElement Apply(JsonElement report, Uri? baseAddress, Func<string, string?>? readVariable = null)
    {
        if (!HasKey(report) || TransportIsSecure(baseAddress) || InsecureAllowed(readVariable))
        {
            return report;
        }

        var copy = (JsonObject)JsonNode.Parse(report.GetRawText())!;
        copy["recovery_key"] = null;
        if (copy["errors"] is not JsonArray errors)
        {
            errors = [];
            copy["errors"] = errors;
        }

        errors.Add(new JsonObject { ["code"] = WithheldCode, ["message"] = WithheldMessage, ["severity"] = "warning" });
        return JsonSerializer.SerializeToElement(copy);
    }

    /// <summary>The job result as it may be sent: a result with a <c>protection</c> report goes through <see cref="Apply"/>.</summary>
    public static object? ApplyToResult(object? payload, Uri? baseAddress, Func<string, string?>? readVariable = null)
    {
        if (payload is IDictionary<string, object?> map
            && map.TryGetValue("protection", out object? value)
            && value is JsonElement report
            && HasKey(report)
            && !TransportIsSecure(baseAddress)
            && !InsecureAllowed(readVariable))
        {
            var copy = new Dictionary<string, object?>(map) { ["protection"] = Apply(report, baseAddress, readVariable) };
            return copy;
        }

        return payload;
    }

    private static bool HasKey(JsonElement report) =>
        report.ValueKind == JsonValueKind.Object
        && report.TryGetProperty("recovery_key", out JsonElement key)
        && key.ValueKind == JsonValueKind.Object;
}
