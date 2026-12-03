using System.Text.Json;

namespace Dms.Agent.Core.Identity.Logon;

/// <summary>
/// What the logon service may write to <c>%ProgramData%\DMS\Identity\status.json</c> (schema 1):
/// <c>{ "schema": 1, "updated_at": "ISO-8601", "last_result": "ok|denied|locked|disabled|expired|must_change|unavailable|error", "last_latency_ms": 140, "last_request_at": "ISO-8601" }</c>.
/// No user names and no secrets. The file is optional: when it is missing or unreadable the fields are reported as null.
/// </summary>
public sealed record LogonServiceStatus(string? LastResult, int? LastLatencyMs, DateTimeOffset? UpdatedAt)
{
    public static readonly LogonServiceStatus Empty = new(null, null, null);

    public static LogonServiceStatus Read(string path)
    {
        try
        {
            if (!File.Exists(path))
            {
                return Empty;
            }

            using JsonDocument document = JsonDocument.Parse(File.ReadAllText(path));
            JsonElement root = document.RootElement;
            if (root.ValueKind != JsonValueKind.Object)
            {
                return Empty;
            }

            string? result = root.TryGetProperty("last_result", out JsonElement r) && r.ValueKind == JsonValueKind.String ? Clip(r.GetString()) : null;
            int? latency = root.TryGetProperty("last_latency_ms", out JsonElement l) && l.ValueKind == JsonValueKind.Number && l.TryGetInt32(out int ms) && ms >= 0 ? ms : null;
            DateTimeOffset? updated = root.TryGetProperty("updated_at", out JsonElement u) && u.ValueKind == JsonValueKind.String && DateTimeOffset.TryParse(u.GetString(), out DateTimeOffset at) ? at : null;
            return new LogonServiceStatus(result, latency, updated);
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            return Empty;
        }
    }

    private static string? Clip(string? value) => value is null ? null : value.Length <= 32 ? value : value[..32];
}

/// <summary>
/// Builds the <c>identity_logon</c> object of the inventory/heartbeat:
/// <c>{ installed, version, provider_registered, service_running, bridge_reachable, last_result, last_latency_ms, crash_unregistered }</c> plus <c>configured</c>
/// and <c>status_updated_at</c>. The bridge probe is a network call, so it only runs when asked for; the cached snapshot is what the inventory carries.
/// </summary>
public sealed class LogonStatusCollector(LogonPaths paths, LogonPlatform platform, LogonStateStore state)
{
    public static readonly TimeSpan ProbeTimeout = TimeSpan.FromSeconds(3);

    private readonly object _gate = new();
    private Dictionary<string, object?>? _last;
    private bool? _lastReachable;

    /// <summary>The newest snapshot, or a light one (no network) when none was taken yet.</summary>
    public Dictionary<string, object?> Cached()
    {
        lock (_gate)
        {
            if (_last is not null)
            {
                return new Dictionary<string, object?>(_last);
            }
        }

        return Build(null);
    }

    /// <summary>Takes a fresh snapshot, optionally probing the first bridge, and remembers it.</summary>
    public async Task<Dictionary<string, object?>> CollectAsync(bool probeBridge, CancellationToken cancellationToken)
    {
        bool? reachable = null;
        if (probeBridge && FirstBridge() is { } bridge)
        {
            reachable = await platform.Bridge.IsReachableAsync(bridge, ProbeTimeout, cancellationToken).ConfigureAwait(false);
        }

        lock (_gate)
        {
            _lastReachable = reachable ?? _lastReachable;
            _last = Build(_lastReachable);
            return new Dictionary<string, object?>(_last);
        }
    }

    private Dictionary<string, object?> Build(bool? reachable)
    {
        LogonInstallState installState = state.Load();
        bool installed = installState.Version is not null && Directory.Exists(paths.VersionDirectory(installState.Version)) && SafeServiceExists();
        LogonServiceStatus service = LogonServiceStatus.Read(paths.StatusFile);
        return new Dictionary<string, object?>
        {
            ["installed"] = installed,
            ["version"] = installed ? installState.Version : null,
            ["provider_registered"] = installState.Clsid is not null && SafeProviderRegistered(installState.Clsid),
            ["service_running"] = installed && SafeServiceRunning(),
            ["bridge_reachable"] = reachable,
            ["last_result"] = service.LastResult,
            ["last_latency_ms"] = service.LastLatencyMs,
            ["crash_unregistered"] = installState.CrashUnregistered,
            ["configured"] = File.Exists(paths.ConfigFile),
            ["university_only"] = ReadUniversityOnly(),
            ["status_updated_at"] = service.UpdatedAt?.ToString("O"),
        };
    }

    /// <summary><c>university_only</c> of <c>config.json</c>; false when the file or the key is missing or unreadable.</summary>
    private bool ReadUniversityOnly()
    {
        try
        {
            if (!File.Exists(paths.ConfigFile))
            {
                return false;
            }

            using JsonDocument document = JsonDocument.Parse(File.ReadAllText(paths.ConfigFile));
            return document.RootElement.TryGetProperty("university_only", out JsonElement value) && value.ValueKind == JsonValueKind.True;
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException or InvalidOperationException)
        {
            return false;
        }
    }

    /// <summary>The first bridge of <c>config.json</c> (the one the logon service tries first), or null.</summary>
    private Uri? FirstBridge()
    {
        try
        {
            if (!File.Exists(paths.ConfigFile))
            {
                return null;
            }

            using JsonDocument document = JsonDocument.Parse(File.ReadAllText(paths.ConfigFile));
            if (document.RootElement.TryGetProperty("bridges", out JsonElement bridges) && bridges.ValueKind == JsonValueKind.Array && bridges.GetArrayLength() > 0
                && Uri.TryCreate(bridges[0].GetString(), UriKind.Absolute, out Uri? uri) && uri.Scheme == Uri.UriSchemeHttps)
            {
                return uri;
            }
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException or InvalidOperationException)
        {
        }

        return null;
    }

    private bool SafeServiceExists() => Safe(() => platform.Services.Exists());

    private bool SafeServiceRunning() => Safe(() => platform.Services.IsRunning());

    private bool SafeProviderRegistered(string clsid) => Safe(() => platform.Providers.IsRegistered(clsid));

    /// <summary>A failing system query is reported as "no", never as an error (status must always answer).</summary>
    private static bool Safe(Func<bool> query)
    {
        try
        {
            return query();
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            return false;
        }
    }
}
