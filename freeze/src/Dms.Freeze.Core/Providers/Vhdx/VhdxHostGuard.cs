using System.Text;
using System.Text.Json;
using System.Text.Json.Serialization;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>What the guard changed in the registry to pause Windows Update, so that exactly that can be put back (<c>\DMSNative\persist\wu-pause.json</c>).</summary>
public sealed class WuPauseRecord
{
    [JsonPropertyName("paused_at")] public DateTimeOffset PausedAt { get; set; }

    [JsonPropertyName("expires_at")] public DateTimeOffset ExpiresAt { get; set; }

    /// <summary>The previous value of every setting the guard wrote (<c>null</c> = the value did not exist). Key: <c>registry key|value name</c>.</summary>
    [JsonPropertyName("previous")] public Dictionary<string, string?> Previous { get; set; } = new();
}

/// <summary>
/// The host-exhaustion guard of the vhdx provider (engine 0.5.1). A lab VM ran Windows Update in a thaw session, the differencing child grew by 8 GB in an hour
/// and the host volume filled up to 119 MB, after which Windows hung. Nothing protected a session that persists its writes, because a restart does not free space there.
/// <list type="number">
/// <item>A <b>reserve file</b> <c>\DMSNative\reserve.bin</c> (policy <c>host_space.reserve_mb</c>, default 4096, 0 = off) is allocated while the volume has room for it
/// (free stays at least the warning level); when the free space falls below the critical level in ANY session it is deleted at once (it buys time for a discard or a
/// refreeze) and the critical event <c>host_volume_reserve_released</c> is raised; it is recreated only when free is at least warning + reserve again.</item>
/// <item>In a thaw, maintenance or transition session below the warning level Windows Update is paused for 24 hours (the documented <c>UX\Settings</c> Pause values plus the
/// automatic-update policy), the update services are stopped best effort, and the warning <c>maintenance_updates_paused</c> is raised. Below the critical level the critical
/// <c>host_volume_low_space</c> is raised with the advice to refreeze or discard. What the guard wrote is recorded and put back at the refreeze and when the space recovers.</item>
/// </list>
/// The free space the guard and the reports use never counts the reserve (it occupies the space, so it is not free).
/// </summary>
public sealed class VhdxHostGuard
{
    public const string ReserveFileName = "reserve.bin";
    public const string PauseRecordName = "wu-pause.json";
    public const string UxKey = @"HKLM\SOFTWARE\Microsoft\WindowsUpdate\UX\Settings";
    public const string PolicyKey = @"HKLM\SOFTWARE\Policies\Microsoft\Windows\WindowsUpdate\AU";
    public static readonly string[] UpdateServices = ["wuauserv", "BITS", "UsoSvc"];

    private static readonly JsonSerializerOptions Json = new() { WriteIndented = true };
    private static readonly string[] PauseValues =
        ["PauseUpdatesStartTime", "PauseUpdatesExpiryTime", "PauseFeatureUpdatesStartTime", "PauseFeatureUpdatesEndTime", "PauseQualityUpdatesStartTime", "PauseQualityUpdatesEndTime"];

    private readonly IVhdxHost _host;
    private readonly ISystemInfo _systemInfo;
    private readonly IRegistryAccess _registry;
    private readonly IHostSecurity? _security;
    private readonly IClock _clock;
    private readonly VhdxOptions _options;
    private readonly List<ProviderEventNote> _notes = new();
    private bool _lowReported;
    private bool _pausedReported;
    private bool _releasedReported;

    public VhdxHostGuard(IVhdxHost host, ISystemInfo systemInfo, IRegistryAccess registry, IHostSecurity? security, IClock clock, VhdxOptions options)
    {
        _host = host;
        _systemInfo = systemInfo;
        _registry = registry;
        _security = security;
        _clock = clock;
        _options = options;
    }

    private static string ReservePath(VhdxPaths paths) => Path.Combine(paths.Root, ReserveFileName);

    private static string PausePath(VhdxPaths paths) => Path.Combine(paths.PersistDirectory, PauseRecordName);

    /// <summary>Whether the reserve file exists (<c>null</c> when the layout is not known).</summary>
    public bool? ReservePresent(VhdxPaths? paths) => paths is null ? null : _host.FileExists(ReservePath(paths));

    /// <summary>Events the guard raised since the last call (the engine records them).</summary>
    public IReadOnlyList<ProviderEventNote> Drain()
    {
        lock (_notes)
        {
            ProviderEventNote[] taken = _notes.ToArray();
            _notes.Clear();
            return taken;
        }
    }

    /// <summary>Queues an event for the engine (the other protective checks of the manager use the same channel).</summary>
    public void Raise(string type, EventSeverity severity, Dictionary<string, object?> details) => Note(type, severity, details);

    private void Note(string type, EventSeverity severity, Dictionary<string, object?> details)
    {
        lock (_notes)
        {
            _notes.Add(new ProviderEventNote(type, severity, details));
        }
    }

    private long? FreeMb(string? letter) => letter is null ? null : _systemInfo.GetVolumeFacts(letter).FreeBytes is { } bytes ? bytes / (1024 * 1024) : null;

    /// <summary>One look at the host volume: reserve upkeep and the protection of a session that persists its writes. Never throws.</summary>
    public async Task RunAsync(VhdxObservation obs, CancellationToken cancellationToken)
    {
        try
        {
            if (obs.Paths is null || obs.Slot is VhdxSlot.Other or VhdxSlot.Base || FreeMb(obs.Facts.HostLetter) is not { } free)
            {
                return;
            }

            VhdxPaths paths = obs.Paths;
            bool writable = obs.Slot is VhdxSlot.Thaw or VhdxSlot.Transition;
            long warning = _options.WarningFreeMb;
            long critical = _options.CriticalFreeMb;

            // ---- the reserve ----
            string reserve = ReservePath(paths);
            bool present = _host.FileExists(reserve);
            long wanted = _options.ReserveMb;
            if (present && free < critical)
            {
                long size = _host.GetFileFact(reserve)?.Length ?? 0;
                if (_host.DeleteFile(reserve) is null)
                {
                    present = false;
                    free = FreeMb(obs.Facts.HostLetter) ?? free;
                    if (!_releasedReported)
                    {
                        _releasedReported = true;
                        Note("host_volume_reserve_released", EventSeverity.Critical, new Dictionary<string, object?>
                        {
                            ["free_mb"] = free,
                            ["released_mb"] = size / (1024 * 1024),
                            ["critical_free_mb"] = critical,
                            ["session"] = VhdxPaths.Wire(obs.Slot),
                            ["message"] = $"The host volume fell below {critical} MB free; the {size / (1024 * 1024)} MB reserve was released to keep Windows running. Refreeze, discard the thaw or free space now.",
                        });
                    }
                }
            }
            else if (present && (wanted == 0 || _host.GetFileFact(reserve)?.Length != wanted * 1024 * 1024))
            {
                // the policy changed (off, or another size): the file is replaced when there is room
                if (_host.DeleteFile(reserve) is null)
                {
                    present = false;
                    free = FreeMb(obs.Facts.HostLetter) ?? free;
                }
            }

            if (!present && wanted > 0 && free >= warning + wanted)
            {
                _host.EnsureDirectory(paths.Root);
                if (_host.CreateReserve(reserve, wanted * 1024 * 1024) is null)
                {
                    free = FreeMb(obs.Facts.HostLetter) ?? free - wanted;
                    _releasedReported = false;
                }
            }

            // ---- a session that persists its writes ----
            if (!writable)
            {
                ClearPauseRecordIfStale(paths);
                if (free >= warning)
                {
                    _lowReported = false;
                    _pausedReported = false;
                }

                return;
            }

            if (free < warning)
            {
                await PauseUpdatesAsync(paths, free, obs.Slot, cancellationToken).ConfigureAwait(false);
                if (free < critical && !_lowReported)
                {
                    _lowReported = true;
                    Note(ErrorCodes.HostVolumeLowSpace, EventSeverity.Critical, new Dictionary<string, object?>
                    {
                        ["free_mb"] = free,
                        ["critical_free_mb"] = critical,
                        ["session"] = VhdxPaths.Wire(obs.Slot),
                        ["message"] = $"The host volume has {free} MB free (critical below {critical} MB): refreeze or discard maintenance now; an update in maintenance can fill the disk.",
                    });
                }
            }
            else
            {
                _lowReported = false;
                if (HasPause(paths))
                {
                    await ResumeUpdatesAsync(paths, cancellationToken).ConfigureAwait(false);
                    Note("maintenance_updates_resumed", EventSeverity.Info, new Dictionary<string, object?>
                    {
                        ["free_mb"] = free,
                        ["message"] = "The host volume has recovered; Windows Update was allowed to run again.",
                    });
                }

                _pausedReported = false;
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or JsonException)
        {
            // The guard is best effort and must never stop the upkeep.
        }
    }

    public bool HasPause(VhdxPaths paths) => _host.FileExists(PausePath(paths));

    /// <summary>True while the guard's pause is in force (for the report).</summary>
    public bool UpdatesPaused(VhdxPaths? paths) => paths is not null && HasPause(paths);

    private async Task PauseUpdatesAsync(VhdxPaths paths, long free, VhdxSlot slot, CancellationToken cancellationToken)
    {
        if (!HasPause(paths))
        {
            DateTimeOffset now = _clock.UtcNow;
            var record = new WuPauseRecord { PausedAt = now, ExpiresAt = now.AddHours(24) };
            string stamp(DateTimeOffset t) => t.UtcDateTime.ToString("yyyy-MM-ddTHH:mm:ss'Z'", System.Globalization.CultureInfo.InvariantCulture);
            var writes = new List<(string Key, string Name, object Value, RegistryValueType Type)>();
            foreach (string name in PauseValues)
            {
                bool start = name.EndsWith("StartTime", StringComparison.Ordinal);
                writes.Add((UxKey, name, stamp(start ? now : record.ExpiresAt), RegistryValueType.String));
            }

            writes.Add((PolicyKey, "NoAutoUpdate", 1, RegistryValueType.DWord));
            foreach ((string key, string name, _, _) in writes)
            {
                record.Previous[key + "|" + name] = _registry.GetValue(key, name)?.ToString();
            }

            // The record first: whatever happens next, the undo knows what to put back.
            _host.EnsureDirectory(paths.PersistDirectory);
            if (_host.WriteAllBytes(PausePath(paths), Encoding.UTF8.GetBytes(JsonSerializer.Serialize(record, Json))) is not null)
            {
                return;
            }

            foreach ((string key, string name, object value, RegistryValueType type) in writes)
            {
                _registry.SetValue(key, name, value, type);
            }
        }

        if (_security is not null)
        {
            await _security.StopServicesAsync(UpdateServices, cancellationToken).ConfigureAwait(false);
        }

        if (!_pausedReported)
        {
            _pausedReported = true;
            Note("maintenance_updates_paused", EventSeverity.Warning, new Dictionary<string, object?>
            {
                ["free_mb"] = free,
                ["warning_free_mb"] = _options.WarningFreeMb,
                ["session"] = VhdxPaths.Wire(slot),
                ["message"] = $"The host volume has {free} MB free, below the {_options.WarningFreeMb} MB warning level, so Windows Update was paused for 24 hours and its services were stopped. It is resumed when the space recovers or at the refreeze.",
            });
        }
    }

    /// <summary>Puts back what <see cref="PauseUpdatesAsync"/> wrote (idempotent). Called when the space recovers and before every refreeze.</summary>
    public Task ResumeUpdatesAsync(VhdxPaths paths, CancellationToken cancellationToken)
    {
        try
        {
            if (_host.ReadAllBytes(PausePath(paths)) is { } bytes)
            {
                WuPauseRecord? record = null;
                try
                {
                    record = JsonSerializer.Deserialize<WuPauseRecord>(Encoding.UTF8.GetString(bytes));
                }
                catch (JsonException)
                {
                    // an unreadable record: nothing can be restored exactly, the pause values below are removed
                }

                foreach (string name in PauseValues)
                {
                    Restore(record, UxKey, name, RegistryValueType.String);
                }

                Restore(record, PolicyKey, "NoAutoUpdate", RegistryValueType.DWord);
                _host.DeleteFile(PausePath(paths));
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // best effort; the record stays and the next call tries again
        }

        return Task.CompletedTask;
    }

    private void Restore(WuPauseRecord? record, string key, string name, RegistryValueType type)
    {
        string? previous = record is not null && record.Previous.TryGetValue(key + "|" + name, out string? value) ? value : null;
        if (previous is null)
        {
            _registry.DeleteValue(key, name);
        }
        else if (type == RegistryValueType.DWord && int.TryParse(previous, out int number))
        {
            _registry.SetValue(key, name, number, type);
        }
        else
        {
            _registry.SetValue(key, name, previous, type);
        }
    }

    private void ClearPauseRecordIfStale(VhdxPaths paths)
    {
        // A frozen session discards its registry writes at the restart, so there is nothing to undo; only the record is stale.
        if (HasPause(paths))
        {
            _host.DeleteFile(PausePath(paths));
        }
    }

    /// <summary>Deletes the reserve (recovery paths: a discard that has no room for its child). Returns whether a file was removed.</summary>
    public bool ReleaseReserveNow(VhdxPaths paths) => _host.FileExists(ReservePath(paths)) && _host.DeleteFile(ReservePath(paths)) is null;
}
