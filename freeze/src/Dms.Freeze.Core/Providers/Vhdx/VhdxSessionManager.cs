using System.Diagnostics;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>What one look at the machine found. Built by <see cref="VhdxSessionManager"/>; never mutated.</summary>
public sealed class VhdxObservation
{
    public required VhdxBootFacts Facts { get; init; }

    public required VhdxSlot Slot { get; init; }

    public VhdxPaths? Paths { get; init; }

    public VhdxControlLoad? Control { get; init; }

    /// <summary><c>null</c> when the store could not be read (<see cref="BcdError"/> says why).</summary>
    public BootStoreSnapshot? Bcd { get; init; }

    public string? BcdError { get; init; }

    public VhdxControl? Value => Control?.Status == VhdxControlStatus.Ok ? Control.Value : null;
}

/// <summary>What the BCD and the files say compared with control.</summary>
public sealed class VhdxFindings
{
    public List<string> BcdMismatches { get; } = new();

    public List<string> IntegrityFailures { get; } = new();

    public bool? BcdConsistent { get; set; }

    public bool? BaselineUnchanged { get; set; }

    public bool? NextChildReady { get; set; }

    public string NextBoot { get; set; } = "unknown";

    public string DefaultEntry { get; set; } = "unknown";
}

/// <summary>
/// The state machine of the vhdx provider (design: <c>VHDX_PROVIDER_DESIGN.md</c>). Principle: <b>control is the intent, the BCD is converged to it</b>
/// (never the other way round), every step is idempotent and re-run at engine start, and the running disk is never deleted or recreated.
/// All operations are serialised by one lock. Everything touching the machine goes through interfaces, so the whole machine runs over fakes.
/// </summary>
public sealed class VhdxSessionManager
{
    private readonly IBootConfigurationStore _bcd;
    private readonly IDifferencingDiskService _disks;
    private readonly IVhdxHost _host;
    private readonly ISystemInfo _systemInfo;
    private readonly IRegistryAccess _registry;
    private readonly IPlatform _platform;
    private readonly IClock _clock;
    private readonly VhdxStateLinks? _stateLinks;
    private readonly VhdxOptions _options;
    private readonly IHostSecurity? _hostSecurity;
    private readonly IBootEventLog? _bootEventLog;
    private int _stampRetries;
    private readonly SemaphoreSlim _gate = new(1, 1);
    private DirectoryAclState? _aclState;
    private DateTimeOffset? _aclAt;

    private DateTimeOffset? _lastMaintain;
    private IReadOnlyList<string> _durablePaths = Array.Empty<string>();
    private IReadOnlyDictionary<string, string>? _bitLocker;
    private DateTimeOffset? _bitLockerAt;
    private string? _bitLockerLetter;

    public VhdxSessionManager(
        IBootConfigurationStore bcd, IDifferencingDiskService disks, IVhdxHost host, ISystemInfo systemInfo, IRegistryAccess registry,
        IPlatform platform, IClock clock, VhdxStateLinks? stateLinks, VhdxOptions options, IHostSecurity? hostSecurity = null, IBootEventLog? bootEventLog = null)
    {
        _bootEventLog = bootEventLog;
        _hostSecurity = hostSecurity;
        _bcd = bcd;
        _disks = disks;
        _host = host;
        _systemInfo = systemInfo;
        _registry = registry;
        _platform = platform;
        _clock = clock;
        _stateLinks = stateLinks;
        _options = options;
        Guard = new VhdxHostGuard(host, systemInfo, registry, hostSecurity, clock, options);
    }

    /// <summary>Where the manager writes its information lines (the engine's log). <c>null</c> = nowhere.</summary>
    public Action<string>? Log { get; set; }

    public VhdxOptions Options => _options;

    /// <summary>The host-exhaustion guard (reserve file, Windows Update pause).</summary>
    public VhdxHostGuard Guard { get; }

    /// <summary>The engine directories that are durable right now (junctions into the persist folder), as last observed.</summary>
    public IReadOnlyList<string> DurablePaths => _durablePaths;

    // ------------------------------------------------------------------------------------------------------------------------
    // Observation
    // ------------------------------------------------------------------------------------------------------------------------

    public async Task<VhdxObservation> ObserveAsync(CancellationToken cancellationToken, bool readBcd = true)
    {
        VhdxBootFacts facts = await _host.ReadBootFactsAsync(cancellationToken).ConfigureAwait(false);
        VhdxSlot slot = VhdxPaths.Classify(facts.RunningDiskLocation);
        VhdxPaths? paths = facts.Readable && !string.IsNullOrEmpty(facts.HostRoot) ? new VhdxPaths(facts.HostRoot!) : null;
        VhdxControlLoad? control = paths is null ? null : new VhdxControlStore(_host, paths).Load();
        if (slot == VhdxSlot.Base && control is { Status: VhdxControlStatus.Ok, Value.ThawVersion: { } thawVersion }
            && string.Equals(Path.GetFileName(facts.RunningDiskLocation), VhdxPaths.VersionFileName(thawVersion), StringComparison.OrdinalIgnoreCase))
        {
            slot = VhdxSlot.Thaw; // the thaw child lives in base\ next to its parent, so the name decides
        }

        BootStoreSnapshot? snapshot = null;
        string? bcdError = null;
        if (readBcd && facts.Readable)
        {
            try
            {
                snapshot = await _bcd.ReadAsync(cancellationToken).ConfigureAwait(false);
            }
            catch (BootStoreException ex)
            {
                bcdError = ex.Message;
            }
        }

        if (paths is not null && _stateLinks is not null)
        {
            _durablePaths = _stateLinks.DurablePaths(paths.PersistDirectory);
        }

        return new VhdxObservation { Facts = facts, Slot = slot, Paths = paths, Control = control, Bcd = snapshot, BcdError = bcdError };
    }

    private VhdxControlStore StoreFor(VhdxPaths paths)
    {
        // A fresh store re-reads both slots, so a sequence number is never reused after a torn write.
        var store = new VhdxControlStore(_host, paths);
        store.Load();
        return store;
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // Readiness
    // ------------------------------------------------------------------------------------------------------------------------

    public async Task<IReadOnlyList<BootReadinessCheck>> EvaluateReadinessAsync(VhdxObservation obs, CancellationToken cancellationToken)
    {
        var checks = new List<BootReadinessCheck>();
        void Add(string id, bool? ok, string? detail) => checks.Add(new BootReadinessCheck { Id = id, Ok = ok, Detail = detail });

        if (!obs.Facts.Readable)
        {
            Add("native_boot", null, obs.Facts.Error ?? "the boot facts could not be read");
        }
        else
        {
            Add("native_boot", obs.Slot != VhdxSlot.Other,
                obs.Slot == VhdxSlot.Other ? "Windows is not running from a VHDX in the DMSNative folder" : $"running from {VhdxPaths.Wire(obs.Slot)}");
        }

        SystemFacts facts = await _systemInfo.GetFactsAsync(cancellationToken).ConfigureAwait(false);
        bool? editionOk = facts.EditionId is null ? null : !IsHomeEdition(facts.EditionId);
        Add("edition", editionOk, facts.EditionId is null ? "the edition could not be read" : editionOk == false ? $"{facts.EditionId} cannot boot from a VHDX" : facts.EditionId);

        Add("layout", obs.Control is null ? null : obs.Control.Status != VhdxControlStatus.Corrupt,
            obs.Control?.Status switch
            {
                VhdxControlStatus.Corrupt => "control is corrupt: " + string.Join("; ", obs.Control.Problems),
                VhdxControlStatus.Empty => "the layout has not been prepared yet",
                VhdxControlStatus.Ok => "control is valid",
                _ => "the host volume could not be read",
            });

        int? expand = _registry.GetDword(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue);
        Add("expand_on_mount", expand == VhdxOptions.ExpandOnMountRequired,
            expand is null ? $"{VhdxOptions.ExpandOnMountValue} is not set (it must be 4 in the baseline, set in a thawed session)" : $"{VhdxOptions.ExpandOnMountValue} = {expand}");

        VolumeFacts? volume = obs.Facts.HostLetter is null ? null : _systemInfo.GetVolumeFacts(obs.Facts.HostLetter);
        long? freeMb = volume?.FreeBytes is { } bytes ? bytes / (1024 * 1024) : null;
        bool? spaceOk = freeMb is null ? null : freeMb >= _options.CriticalFreeMb;
        Add("host_space", spaceOk,
            freeMb is null ? "the host volume's free space could not be read"
            : freeMb < _options.CriticalFreeMb ? $"{freeMb} MB free is below the critical level of {_options.CriticalFreeMb} MB"
            : freeMb < _options.WarningFreeMb ? $"{freeMb} MB free (below the warning level of {_options.WarningFreeMb} MB)"
            : $"{freeMb} MB free");

        Add("hibernation", facts.HibernationEnabled is null ? null : !facts.HibernationEnabled,
            facts.HibernationEnabled switch { true => "hibernation is on (unsupported for native boot)", false => "hibernation is off", _ => "hibernation state unknown" });

        string? bitlocker = null;
        if (obs.Facts.HostLetter is { } letter)
        {
            if (_bitLockerAt is null || _clock.UtcNow - _bitLockerAt > TimeSpan.FromMinutes(10) || _bitLockerLetter != letter)
            {
                _bitLocker = await _systemInfo.GetBitLockerAsync([letter], cancellationToken).ConfigureAwait(false);
                _bitLockerAt = _clock.UtcNow;
                _bitLockerLetter = letter;
            }

            IReadOnlyDictionary<string, string>? status = _bitLocker;
            if (status is not null && status.TryGetValue(letter, out string? value))
            {
                bitlocker = value;
            }
        }

        Add("bitlocker_host", bitlocker is null or "unknown" ? null : bitlocker != "on",
            bitlocker switch { "on" => "BitLocker is on for the host volume (it cannot be)", "off" => "BitLocker is off for the host volume", _ => "the BitLocker state of the host volume is unknown" });

        VhdxControl? control = obs.Value;
        bool? entriesOk = null;
        string entriesDetail = "the boot entries will be created from the current loader entry";
        if (control is not null && obs.Bcd is not null)
        {
            string?[] ids = [control.EntryFrozen, control.EntryThaw, control.EntryTransition];
            entriesOk = ids.All(id => id is not null && obs.Bcd.Find(id) is { Kind: BootEntryKind.OsLoader });
            entriesDetail = entriesOk == true ? "the frozen, thaw and transition entries exist" : "an engine boot entry is missing from the BCD";
        }
        else if (obs.BcdError is not null)
        {
            entriesDetail = "the BCD could not be read: " + obs.BcdError;
        }

        Add("boot_entries", entriesOk, entriesDetail);

        if (_stateLinks is not null && obs.Paths is not null)
        {
            IReadOnlyList<Native.StateLink> notDurable = _stateLinks.NotDurable(obs.Paths.PersistDirectory);
            Add("state_durable", notDurable.Count == 0,
                notDurable.Count == 0 ? "the engine and agent state directories are junctions into DMSNative\\persist"
                : "not durable: " + string.Join("; ", notDurable.Select(l => l.Link)));
        }
        else
        {
            Add("state_durable", null, "the state directories could not be checked");
        }

        // Student-facing hardening (advisory): the host volume is hidden from Explorer (NoDrives, set in a thaw session because it must persist into the baseline) and
        // \DMSNative is readable by SYSTEM and Administrators only (the host volume is not reverted, so this persists once applied).
        if (obs.Facts.HostLetter is { } hostLetter && hostLetter.Length >= 1 && char.IsLetter(hostLetter[0]))
        {
            int bit = 1 << (char.ToUpperInvariant(hostLetter[0]) - 'A');
            int? mask = _registry.GetDword(VhdxOptions.NoDrivesKey, VhdxOptions.NoDrivesValue);
            bool hidden = mask is { } m && (m & bit) != 0;
            Add("host_volume_hidden", hidden,
                hidden ? $"{hostLetter} is hidden from Explorer (NoDrives)"
                : obs.Slot is VhdxSlot.ChildA or VhdxSlot.ChildB or VhdxSlot.Transition ? $"{hostLetter} is not hidden yet; it is hidden in a thaw session (a frozen session cannot persist it)" : $"{hostLetter} is not hidden from Explorer yet");
        }
        else
        {
            Add("host_volume_hidden", null, "the host volume has no drive letter in this session");
        }

        if (_hostSecurity is not null && obs.Paths is not null)
        {
            DirectoryAclState acl = await ReadAclCachedAsync(obs, cancellationToken).ConfigureAwait(false);
            Add("dmsnative_acl_locked", acl.Locked, acl.Detail);
        }
        else
        {
            Add("dmsnative_acl_locked", null, "the folder security was not checked");
        }

        return checks;
    }

    private static bool IsHomeEdition(string edition) => edition.StartsWith("Core", StringComparison.OrdinalIgnoreCase);

    /// <summary>
    /// The engine's pre-check before a frozen configuration is applied (nothing has been changed yet). In a thawed session the settings that
    /// <see cref="PrepareBaselineAsync"/> writes into the baseline (ExpandOnMount, state junctions, boot entries) are not blocking here: preparing
    /// them is part of applying the configuration. In a frozen session they cannot be prepared, so they block.
    /// </summary>
    public async Task<ProviderOpResult> PreflightAsync(IReadOnlyCollection<string> protectVolumes, CancellationToken cancellationToken)
    {
        string system = _platform.SystemDrive.ToUpperInvariant();
        string[] others = protectVolumes.Where(v => !string.Equals(v, system, StringComparison.OrdinalIgnoreCase)).ToArray();
        if (others.Length > 0)
        {
            return ProviderOpResult.Fail(ErrorCodes.InvalidRequest,
                $"The vhdx provider protects the system volume only ({system}); these volumes cannot be protected: {string.Join(", ", others)}.")
                .WithDetails(new Dictionary<string, object?> { ["reason"] = "volume_not_supported", ["volumes"] = others });
        }

        VhdxObservation obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
        IReadOnlyList<BootReadinessCheck> checks = await EvaluateReadinessAsync(obs, cancellationToken).ConfigureAwait(false);
        // The brackets matter: the .NET 8 SDK compiler (used by the Linux server's agent builder) reads "Base ? [" as a type.
        string[] preparable = (obs.Slot is VhdxSlot.Thaw or VhdxSlot.Base) ? ["expand_on_mount", "state_durable", "boot_entries", "layout"] : [];
        return Refusal(checks, preparable) ?? ProviderOpResult.Ok();
    }

    /// <summary>The refusal for a frozen configuration: the first blocking check, with the full list as details.</summary>
    private static ProviderOpResult? Refusal(IReadOnlyList<BootReadinessCheck> checks, params string[] ignore)
    {
        // host_volume_hidden and dmsnative_acl_locked are reported, never blocking: they cannot be fixed in a frozen session and an older device must still be able to freeze.
        BootReadinessCheck[] blocking = checks.Where(c => c.Ok == false && !ignore.Contains(c.Id) && c.Id is not ("host_volume_hidden" or "dmsnative_acl_locked")).ToArray();
        if (blocking.Length == 0)
        {
            return null;
        }

        string code = blocking.Any(c => c.Id is "native_boot" or "edition") ? ErrorCodes.ProviderUnavailable : ErrorCodes.StateConflict;
        return ProviderOpResult.Fail(code, "The vhdx provider is not ready: " + string.Join("; ", blocking.Select(c => $"{c.Id} ({c.Detail})")))
            .WithDetails(new Dictionary<string, object?>
            {
                ["reason"] = blocking[0].Id,
                ["failed_checks"] = blocking.Select(c => c.Id).ToArray(),
            });
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // Engine start (FIRST thing): rotation / second refreeze step / thaw bookkeeping
    // ------------------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// Runs once at engine start. In a frozen session it recreates the OTHER child and points the frozen entry at it, before anything else; in R it
    /// runs the second refreeze step; in T it marks the thawed session started. Never throws; failures are recorded in control and reported.
    /// </summary>
    public async Task StartAsync(CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            VhdxObservation obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
            if (obs.Paths is null || obs.Control is null)
            {
                return;
            }

            if (obs.Control.Status == VhdxControlStatus.Empty || obs.Slot == VhdxSlot.Base)
            {
                return; // control belongs to the provisioning; a baseline booted directly is only reported, never written
            }

            if (obs.Value is not { } control)
            {
                return; // corrupt: reported by ReadState, nothing is touched
            }

            VhdxControlStore store = StoreFor(obs.Paths);
            switch (obs.Slot)
            {
                case VhdxSlot.ChildA or VhdxSlot.ChildB:
                    await StartFrozenAsync(obs, control, store, cancellationToken).ConfigureAwait(false);
                    break;
                case VhdxSlot.Thaw:
                    if (control.Phase == VhdxPhase.ThawPending)
                    {
                        control.Phase = VhdxPhase.Thawed;
                    }

                    control.SessionChild = null; // not a frozen session: the next frozen child is new
                    control.SessionChildReused = null;
                    Save(store, control);

                    break;
                case VhdxSlot.Transition when control.Phase == VhdxPhase.RefreezePending:
                    await RefreezeStepTwoAsync(obs, control, store, cancellationToken).ConfigureAwait(false);
                    break;
            }

            // After the rotation (which is first): the folder lock is re-applied at every start, the drive hiding in the thaw session.
            await HardenAsync(obs, cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            _gate.Release();
        }
    }


    /// <summary>
    /// Service start, before the engine opens any file: in a session whose writes persist (thawed or the baseline) and with a prepared layout, switches
    /// the engine and agent state directories to junctions into <c>DMSNative\persist</c>. Does nothing in a frozen session (the junction would be reverted).
    /// </summary>
    public async Task BootstrapStateLinksAsync(CancellationToken cancellationToken)
    {
        if (_stateLinks is null)
        {
            return;
        }

        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            VhdxObservation obs = await ObserveAsync(cancellationToken, readBcd: false).ConfigureAwait(false);
            if (obs.Paths is not null && obs.Slot == VhdxSlot.Thaw && obs.Control?.Status == VhdxControlStatus.Ok)
            {
                await _stateLinks.EnsureAsync(obs.Paths.PersistDirectory, cancellationToken).ConfigureAwait(false);
            }
        }
        finally
        {
            _gate.Release();
        }
    }

    private async Task StartFrozenAsync(VhdxObservation obs, VhdxControl control, VhdxControlStore store, CancellationToken cancellationToken)
    {
        VhdxPaths paths = obs.Paths!;
        if (control.Phase == VhdxPhase.Idle)
        {
            // Leftovers of a finished thaw or refreeze: the thaw child (discard) and the transition helper R. Neither is running.
            if (control.ThawVersion is { } abandoned)
            {
                // The thaw was cancelled or discarded: T is a leaf of the baseline chain, not running now.
                _host.DeleteFile(paths.ThawFile(abandoned));
                control.ThawVersion = null;
                Save(store, control);
            }

            if (_host.FileExists(paths.Transition))
            {
                _host.DeleteFile(paths.Transition);
            }
        }

        bool stamped = StampSession(obs, control, store);
        await RotateAsync(obs, control, store, cancellationToken).ConfigureAwait(false);
        if (stamped)
        {
            await RefineStampAsync(obs, control, store, cancellationToken).ConfigureAwait(false);
        }
    }

    private const double SameBootToleranceSeconds = 60;
    private const string BootIdKey = @"HKLM\SYSTEM\CurrentControlSet\Control\Session Manager\Memory Management\PrefetchParameters";

    /// <summary>
    /// The per-boot counter Windows keeps in the SYSTEM hive of the running Windows (here the child's own hive, so it follows the child: it is one higher at every boot
    /// of the same child). <c>null</c> when it cannot be read. Unlike the boot time (the wall clock minus the tick count) it does not move when the clock is corrected.
    /// </summary>
    private int? ReadBootId()
    {
        try
        {
            return _registry.GetValue(BootIdKey, "BootId") switch
            {
                int i when i > 0 => i,
                long l when l is > 0 and <= int.MaxValue => (int)l,
                _ => null,
            };
        }
        catch (Exception)
        {
            return null;
        }
    }

    /// <summary>Same boot: equal boot counters when both are known, otherwise the boot times within a minute.</summary>
    private static bool SameBootSession(int? recordedId, string? recordedTime, int? currentId, DateTimeOffset currentTime) =>
        recordedId is { } a && currentId is { } b ? a == b : SameBoot(recordedTime, currentTime);
    private const int MaxBootEventsCounted = 50;

    /// <summary>The query runs in its own process with this time limit; the budget around it is longer, so a timeout is reported as a timeout, never swallowed as a cancellation.</summary>
    private static readonly TimeSpan BootEventQueryTimeout = TimeSpan.FromSeconds(45);

    private static readonly TimeSpan BootEventQueryBudget = TimeSpan.FromSeconds(60);

    /// <summary>The unreadable-log finding is tried again at the next upkeeps (the event log service may not have been ready right after the boot), at most this often per run.</summary>
    private const int MaxStampRetries = 3;

    /// <summary>
    /// Counting starts this long BEFORE the preparation time. The child's log is a copy of its parent version's log, so the newest Kernel-General 12 in it is the
    /// boot of the session that produced that version (the thaw boot, or for the provisioned baseline the convert's Windows), always many minutes before the child is
    /// prepared; the boot of the transition session lives in the transition child, not in the version. The engine prepares a child and asks for the restart seconds
    /// later, so the child's own first start can be only seconds after the preparation time: counting must not start after it. The minute before covers a clock
    /// that was corrected between the parent's last boot and the preparation.
    /// </summary>
    private static readonly TimeSpan BootEventClockSkew = TimeSpan.FromSeconds(60);

    private static DateTimeOffset? PreparedAt(VhdxControl control, string child) => child == "a" ? control.ChildAPreparedAt : control.ChildBPreparedAt;

    private static void MarkPrepared(VhdxControl control, char child, DateTimeOffset at)
    {
        if (child == 'a')
        {
            control.ChildAPreparedAt = at;
        }
        else
        {
            control.ChildBPreparedAt = at;
        }
    }

    private void MarkPrepared(VhdxControl control, char child) => MarkPrepared(control, child, _clock.UtcNow);

    /// <summary>How many times the running child has been started (events 12 in its own System log after it was created); <see cref="BootEventCount.Count"/> is <c>null</c> when that is unknown.</summary>
    private async Task<BootEventCount> CountOsStartsOfRunningChildAsync(VhdxControl control, string running, CancellationToken cancellationToken)
    {
        if (_bootEventLog is null)
        {
            return new BootEventCount(null, "no event log reader");
        }

        if (PreparedAt(control, running) is not { } prepared)
        {
            return new BootEventCount(null, "the control has no preparation time for this child");
        }

        try
        {
            using var budget = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
            budget.CancelAfter(BootEventQueryBudget);
            return await _bootEventLog.CountOsStartsAsync(prepared - BootEventClockSkew, MaxBootEventsCounted, BootEventQueryTimeout, budget.Token).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            return new BootEventCount(null, "the event log query failed: " + ex.Message);
        }
    }

    private static bool SameBoot(string? recorded, DateTimeOffset current) =>
        recorded is not null && DateTimeOffset.TryParse(recorded, System.Globalization.CultureInfo.InvariantCulture, System.Globalization.DateTimeStyles.RoundtripKind, out DateTimeOffset at)
        && Math.Abs((at - current).TotalSeconds) < SameBootToleranceSeconds;

    /// <summary>
    /// First thing of an engine start in a frozen session: remember which child this boot runs from. If the previous stamp is of ANOTHER boot but the SAME child and
    /// baseline version, the earlier session never produced a fresh next child (its rotation failed or did not run to the end), so this session started in a child that
    /// may still hold that session's changes: it is recorded, reported (<c>boot.child_reused</c>) and raised as an event. A stamp from the same boot (the engine restarted
    /// inside the session) changes nothing. The slower second signal (the child's own event log, <see cref="RefineStampAsync"/>) runs after the rotation, so a slow query can
    /// never delay the freeze-critical step. Returns false when this boot was stamped already.
    /// </summary>
    private bool StampSession(VhdxObservation obs, VhdxControl control, VhdxControlStore store)
    {
        string running = obs.Slot == VhdxSlot.ChildA ? "a" : "b";
        DateTimeOffset bootTime = _systemInfo.GetBootInfo().BootTime;
        int? bootId = ReadBootId();
        bool sameChild = control.SessionChild == running && control.SessionVersion == control.CurrentVersion;
        if (sameChild && SameBootSession(control.SessionBootId, control.SessionBoot, bootId, bootTime))
        {
            Log?.Invoke($"Session stamp: child {running}, same boot as the stamp (boot id {bootId?.ToString() ?? "none"}), engine restarted inside the boot; reused={FormatReused(control.SessionChildReused)}");
            return false;
        }

        control.SessionChild = running;
        control.SessionVersion = control.CurrentVersion;
        control.SessionBoot = bootTime.ToString("O", System.Globalization.CultureInfo.InvariantCulture);
        control.SessionBootId = bootId;
        control.SessionChildReused = sameChild ? true : null; // the stamp finding is final; "not reused" waits for the event log
        _stampRetries = 0;
        Save(store, control);
        if (sameChild)
        {
            RaiseReused(running, "stamp", null);
        }

        return true;
    }

    private static string FormatReused(bool? reused) => reused is { } value ? (value ? "true" : "false") : "unknown";

    private void RaiseReused(string running, string signal, int? osStarts) =>
        Guard.Raise("frozen_child_reused", EventSeverity.Warning, new Dictionary<string, object?>
        {
            ["child"] = $"child-{running}.vhdx",
            ["signal"] = signal,
            ["os_starts_since_prepared"] = osStarts,
            ["message"] = "this frozen session runs from a child that an earlier session already used: its fresh next child was not prepared, so that session's changes may still be present",
        });

    /// <summary>
    /// The second signal: how often the running child has been started, from its own System event log. Two or more means it was booted before, whether or not the engine
    /// ran then. Writes one information line every time it runs, whatever it finds. An unreadable log leaves the finding unknown (and is tried again at the upkeep).
    /// </summary>
    private async Task RefineStampAsync(VhdxObservation obs, VhdxControl control, VhdxControlStore store, CancellationToken cancellationToken)
    {
        string running = obs.Slot == VhdxSlot.ChildA ? "a" : "b";
        if (control.SessionChild != running)
        {
            return;
        }

        bool stampReused = control.SessionChildReused == true;
        BootEventCount count = await CountOsStartsOfRunningChildAsync(control, running, cancellationToken).ConfigureAwait(false);
        bool reusedByLog = count.Count is >= 2;
        bool? known = stampReused || reusedByLog ? true : (_bootEventLog is null || count.Count is not null ? false : null);
        Log?.Invoke(
            $"Session stamp: child {running}, prepared at {PreparedAt(control, running)?.UtcDateTime.ToString("O", System.Globalization.CultureInfo.InvariantCulture) ?? "none"}, "
            + $"OS starts since then {(count.Count is { } n ? n.ToString(System.Globalization.CultureInfo.InvariantCulture) : "unreadable: " + count.Problem)}, "
            + $"boot id {control.SessionBootId?.ToString(System.Globalization.CultureInfo.InvariantCulture) ?? "none"}, stamp match {(stampReused ? "yes" : "no")} -> reused={FormatReused(known)}");
        if (known == control.SessionChildReused)
        {
            return;
        }

        control.SessionChildReused = known;
        Save(store, control);
        if (reusedByLog && !stampReused)
        {
            RaiseReused(running, "event_log", count.Count);
        }
    }

    /// <summary>
    /// Recreates the child that is NOT running as an empty differencing child of the current version and points the frozen entry at it. Skipped when
    /// the entry already points at a good other child. The running disk is never touched.
    /// </summary>
    private async Task RotateAsync(VhdxObservation obs, VhdxControl control, VhdxControlStore store, CancellationToken cancellationToken)
    {
        VhdxPaths paths = obs.Paths!;
        char running = obs.Slot == VhdxSlot.ChildA ? 'a' : 'b';
        char other = running == 'a' ? 'b' : 'a';
        string otherPath = paths.Child(other);
        VhdxVersion? version = control.Current;
        if (version is null || !_host.FileExists(paths.Version(version)))
        {
            RecordRotation(store, control, 0, "the current baseline version file is missing");
            return;
        }

        bool entryAtOther = obs.Bcd?.Find(control.EntryFrozen ?? string.Empty) is { } entry
            && string.Equals(FileNameOf(entry.OsDeviceVhd), $"child-{other}.vhdx", StringComparison.OrdinalIgnoreCase);
        if (control.FrozenChild == other.ToString() && entryAtOther && _host.FileExists(otherPath) && ParentIsCurrent(otherPath, version))
        {
            return; // already prepared (a service restart in the middle of a session)
        }

        var clock = Stopwatch.StartNew();
        string? error = await CreateChildAsync(otherPath, paths.Version(version), cancellationToken).ConfigureAwait(false);
        if (error is not null)
        {
            RecordRotation(store, control, clock.ElapsedMilliseconds, error);
            return;
        }

        MarkPrepared(control, other);
        control.FrozenChild = other.ToString();
        control.LastRotationAt = _clock.UtcNow;
        control.LastRotationMs = clock.ElapsedMilliseconds;
        control.LastRotationError = null;
        string? saved = Save(store, control);
        if (saved is not null)
        {
            RecordRotation(store, control, clock.ElapsedMilliseconds, saved);
            return;
        }

        VhdxObservation fresh = await ObserveAsync(cancellationToken).ConfigureAwait(false);
        await ConvergeAsync(fresh, control, cancellationToken).ConfigureAwait(false);
    }

    private void RecordRotation(VhdxControlStore store, VhdxControl control, long ms, string error)
    {
        control.LastRotationAt = _clock.UtcNow;
        control.LastRotationMs = ms;
        control.LastRotationError = error;
        Save(store, control);
    }

    /// <summary>Deletes whatever is at <paramref name="child"/> (never the running disk: callers pass only non-running paths) and creates a fresh child.</summary>
    private async Task<string?> CreateChildAsync(string child, string parent, CancellationToken cancellationToken)
    {
        await Task.CompletedTask.ConfigureAwait(false);
        if (_host.FileExists(child) && _host.DeleteFile(child) is { } deleteError)
        {
            return $"the old {Path.GetFileName(child)} could not be deleted: {deleteError}";
        }

        string? created = _disks.CreateDifferencing(child, parent);
        if (created is not null)
        {
            return created;
        }

        return _host.FileExists(child) ? null : $"{Path.GetFileName(child)} does not exist after it was created";
    }

    private bool ParentIsCurrent(string child, VhdxVersion version)
    {
        VirtualDiskParentInfo info = _disks.GetParentInfo(child);
        if (info.IsDifferencing is null)
        {
            return true; // unreadable (diskpart only): the file exists, which is all that can be said
        }

        return info.IsDifferencing == true && info.ParentPaths.Any(p => string.Equals(Path.GetFileName(p), version.File, StringComparison.OrdinalIgnoreCase));
    }

    /// <summary>The part of a BCD VHD path below <c>\DMSNative\</c> (<c>child-a.vhdx</c>, <c>base\v2.vhdx</c>), whatever the drive letter; <c>null</c> when it is not inside the layout.</summary>
    private static string? RelPathOf(VhdReference? vhd)
    {
        const string Root = @"\DMSNative\";
        return vhd is not null && vhd.Path.StartsWith(Root, StringComparison.OrdinalIgnoreCase) ? vhd.Path[Root.Length..] : null;
    }

    private static string? FileNameOf(VhdReference? vhd) => vhd is null ? null : vhd.Path[(vhd.Path.LastIndexOf('\\') + 1)..];

    private string? Save(VhdxControlStore store, VhdxControl control)
    {
        control.UpdatedAt = _clock.UtcNow;
        return store.Write(control);
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // Configure (the engine's set_mode / maintenance)
    // ------------------------------------------------------------------------------------------------------------------------

    public async Task<ProviderOpResult> ConfigureAsync(NextSessionRequest request, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            if (request.FilterEnabled is null)
            {
                return ProviderOpResult.Ok();
            }

            string system = _platform.SystemDrive.ToUpperInvariant();
            string[] others = request.VolumeProtection.Where(kv => kv.Value && !string.Equals(kv.Key, system, StringComparison.OrdinalIgnoreCase)).Select(kv => kv.Key).ToArray();
            if (others.Length > 0)
            {
                return ProviderOpResult.Fail(ErrorCodes.InvalidRequest,
                    $"The vhdx provider protects the system volume only ({system}); these volumes cannot be protected: {string.Join(", ", others)}.")
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "volume_not_supported", ["volumes"] = others });
            }

            VhdxObservation obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
            if (obs.Paths is null || obs.Slot == VhdxSlot.Other)
            {
                return ProviderOpResult.Fail(ErrorCodes.ProviderUnavailable, "Windows is not running from a VHDX in the DMSNative layout.")
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "native_boot_not_active" });
            }

            if (obs.Slot == VhdxSlot.Base)
            {
                // The baseline is booted directly (for example while the engine is installed into it): the provider only reports. It never creates or writes control
                // and never touches the boot configuration; control is written by the provisioning.
                if (request.FilterEnabled == true)
                {
                    return ProviderOpResult.Fail(ErrorCodes.StateConflict,
                        "Windows is running from the baseline itself (read-write). Protection cannot be armed from here and nothing is changed: boot the frozen entry, or provision the layout from the service OS.")
                        .WithDetails(new Dictionary<string, object?> { ["reason"] = "baseline_booted_directly" });
                }

                return ProviderOpResult.Ok([new ProviderStep("baseline_booted_directly", true, "nothing is protected and nothing was changed (the baseline is booted directly)")]);
            }

            if (obs.Control?.Status == VhdxControlStatus.Corrupt)
            {
                return ProviderOpResult.Fail(ErrorCodes.StateConflict, "control is corrupt; nothing is changed: " + string.Join("; ", obs.Control.Problems))
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "control_corrupt" });
            }

            if (obs.Bcd is null)
            {
                return ProviderOpResult.Fail(ErrorCodes.ProviderUnavailable, "The boot configuration could not be read: " + obs.BcdError)
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "bcd_unreadable" });
            }

            VhdxControlStore store = StoreFor(obs.Paths);
            if (obs.Control?.Status == VhdxControlStatus.Empty)
            {
                return ProviderOpResult.Fail(ErrorCodes.StateConflict, "The DMSNative layout has not been prepared (no control record): run dmsfreeze vhdx provision from the service OS.")
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "layout_not_prepared" });
            }

            VhdxControl control = obs.Value!;
            control.KeepVersions = _options.KeepVersions;
            var steps = new List<ProviderStep>();

            bool frozen = request.FilterEnabled == true;
            return frozen
                ? await FreezeAsync(obs, control, store, steps, cancellationToken).ConfigureAwait(false)
                : await ThawAsync(obs, control, store, request, steps, cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            _gate.Release();
        }
    }

    /// <summary>Settings that must be written into the baseline (a session whose writes persist): ExpandOnMount, the state junctions, the three boot entries.</summary>
    private async Task<string?> PrepareBaselineAsync(
        VhdxObservation obs, VhdxControl control, VhdxControlStore store, List<ProviderStep> steps, CancellationToken cancellationToken)
    {
        var problems = new List<string>();
        if (_registry.GetDword(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue) != VhdxOptions.ExpandOnMountRequired)
        {
            _registry.SetValue(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue, VhdxOptions.ExpandOnMountRequired, RegistryValueType.DWord);
            bool ok = _registry.GetDword(VhdxOptions.RegistryKey, VhdxOptions.ExpandOnMountValue) == VhdxOptions.ExpandOnMountRequired;
            steps.Add(new ProviderStep("expand_on_mount", ok, ok ? "set to 4 in the baseline" : "could not be read back"));
            if (!ok)
            {
                problems.Add("VirtualDiskExpandOnMount could not be set");
            }
        }

        if (_stateLinks is not null && obs.Paths is not null)
        {
            IReadOnlyList<string> link = await _stateLinks.EnsureAsync(obs.Paths.PersistDirectory, cancellationToken).ConfigureAwait(false);
            steps.Add(new ProviderStep("state_links", link.Count == 0, link.Count == 0 ? "engine and agent state are on the host volume" : string.Join("; ", link)));
            problems.AddRange(link);
        }

        string? hidden = EnsureHostHidden(obs);
        steps.Add(new ProviderStep("host_volume_hidden", hidden is null, hidden ?? "the host volume is hidden from Explorer (NoDrives)"));
        if (hidden is not null)
        {
            problems.Add(hidden);
        }

        string? entries = await EnsureEntriesAsync(obs, control, store, cancellationToken).ConfigureAwait(false);
        steps.Add(new ProviderStep("boot_entries", entries is null, entries ?? "the frozen, thaw and transition entries exist"));
        if (entries is not null)
        {
            problems.Add(entries);
        }

        return problems.Count == 0 ? null : string.Join("; ", problems);
    }

    /// <summary>
    /// Makes sure the three engine entries exist: entries whose ids control names and the store has are never touched; a role without a valid id is ADOPTED from an
    /// existing DMS entry by its description (the id is written to control); only when none exists is one copied from the service OS loader entry.
    /// </summary>
    private async Task<string?> EnsureEntriesAsync(VhdxObservation obs, VhdxControl control, VhdxControlStore store, CancellationToken cancellationToken)
    {
        BootStoreSnapshot? snapshot = obs.Bcd;
        if (snapshot is null)
        {
            return "the boot configuration could not be read";
        }

        var roles = new (Func<string?> Get, Action<string> Set, string Description)[]
        {
            (() => control.EntryFrozen, v => control.EntryFrozen = v, BootEntryLocator.DescriptionPrefix + "frozen)"),
            (() => control.EntryThaw, v => control.EntryThaw = v, BootEntryLocator.DescriptionPrefix + "thaw)"),
            (() => control.EntryTransition, v => control.EntryTransition = v, BootEntryLocator.DescriptionPrefix + "transition)"),
        };

        bool changed = false;
        var missing = new List<(Func<string?> Get, Action<string> Set, string Description)>();
        foreach (var role in roles)
        {
            string? id = role.Get();
            if (id is not null && snapshot.Find(id) is { Kind: BootEntryKind.OsLoader })
            {
                continue;
            }

            string?[] taken = [control.EntryFrozen, control.EntryThaw, control.EntryTransition];
            BootEntry? adopt = snapshot.OsLoaders.FirstOrDefault(e => e.Description == role.Description && !taken.Any(t => BcdIds.Equal(t, e.Id)));
            if (adopt is not null)
            {
                role.Set(adopt.Id);
                changed = true;
            }
            else
            {
                missing.Add(role);
            }
        }

        string? error = null;
        if (missing.Count > 0)
        {
            string? source = BootEntryLocator.ResolveLoaderSource(null, control.EntryOriginal,
                [control.EntryFrozen, control.EntryThaw, control.EntryTransition], snapshot, out string? sourceError);
            if (source is null)
            {
                error = sourceError;
            }
            else
            {
                control.EntryOriginal ??= source;
                foreach (var role in missing)
                {
                    BootCopyResult copy = await _bcd.CopyEntryAsync(source, role.Description, cancellationToken).ConfigureAwait(false);
                    if (!copy.Ok)
                    {
                        error = copy.Error;
                        break;
                    }

                    role.Set(copy.NewId!);
                    changed = true;
                }
            }
        }

        if (changed)
        {
            string? saved = Save(store, control);
            return error ?? saved; // the ids are durable before anything points at them
        }

        return error;
    }

    // ---- freeze ----

    private async Task<ProviderOpResult> FreezeAsync(
        VhdxObservation obs, VhdxControl control, VhdxControlStore store, List<ProviderStep> steps, CancellationToken cancellationToken)
    {
        // Readiness: everything that does not need a thawed session is checked now. Settings that must be written into the baseline are prepared
        // first when this session persists its writes (thawed).
        if (obs.Slot == VhdxSlot.Thaw)
        {
            // What the guard wrote to pause Windows Update must not become part of the next baseline.
            if (obs.Paths is not null)
            {
                await Guard.ResumeUpdatesAsync(obs.Paths, cancellationToken).ConfigureAwait(false);
            }

            string? prepared = await PrepareBaselineAsync(obs, control, store, steps, cancellationToken).ConfigureAwait(false);
            if (prepared is not null)
            {
                return ProviderOpResult.Fail(ErrorCodes.StateConflict, "The baseline could not be prepared for protection: " + prepared, steps)
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "baseline_not_prepared" });
            }

            obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
            control = obs.Value!;
        }

        if (obs.Slot is VhdxSlot.ChildA or VhdxSlot.ChildB)
        {
            // Entries whose ids control names are left alone; missing ids are adopted from existing DMS entries (by description) before anything is copied.
            string? early = await EnsureEntriesAsync(obs, control, store, cancellationToken).ConfigureAwait(false);
            if (early is not null)
            {
                return ProviderOpResult.Fail(ErrorCodes.StateConflict, early, steps).WithDetails(new Dictionary<string, object?> { ["reason"] = "boot_entries_missing" });
            }

            obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
            control = obs.Value!;
        }

        IReadOnlyList<BootReadinessCheck> checks = await EvaluateReadinessAsync(obs, cancellationToken).ConfigureAwait(false);
        if (Refusal(checks) is { } refusal)
        {
            return refusal;
        }

        switch (obs.Slot)
        {
            case VhdxSlot.Transition:
                steps.Add(new ProviderStep("refreeze", true, "already in progress (second step runs in this session)"));
                return ProviderOpResult.Ok(steps);

            case VhdxSlot.Thaw:
                return await RefreezeStepOneAsync(obs, control, store, steps, cancellationToken).ConfigureAwait(false);

            default: // a frozen child
                if (control.Phase is VhdxPhase.ThawPending or VhdxPhase.Thawed)
                {
                    control.Mode = "frozen";
                    control.Phase = VhdxPhase.Idle;
                    control.ThawRestarts = null; // ThawVersion stays: it names the file to delete at the next frozen start
                    steps.Add(new ProviderStep("thaw_cancelled", true, "the pending thaw was cancelled; its child is deleted at the next frozen start"));
                }
                else
                {
                    control.Mode = "frozen";
                }

                if (Save(store, control) is { } error)
                {
                    return ProviderOpResult.Fail(ErrorCodes.InternalError, "control could not be written: " + error, steps);
                }

                string? ensured = await EnsureEntriesAsync(obs, control, store, cancellationToken).ConfigureAwait(false);
                if (ensured is not null)
                {
                    return ProviderOpResult.Fail(ErrorCodes.StateConflict, ensured, steps).WithDetails(new Dictionary<string, object?> { ["reason"] = "boot_entries_missing" });
                }

                await RotateAsync(await ObserveAsync(cancellationToken).ConfigureAwait(false), control, store, cancellationToken).ConfigureAwait(false);
                return await ConvergeStepAsync("frozen", control, steps, cancellationToken).ConfigureAwait(false);
        }
    }

    /// <summary>Step 1 of the refreeze, in T: create R, record the intent, point the transition entry at R and make it the default.</summary>
    private async Task<ProviderOpResult> RefreezeStepOneAsync(
        VhdxObservation obs, VhdxControl control, VhdxControlStore store, List<ProviderStep> steps, CancellationToken cancellationToken)
    {
        VhdxPaths paths = obs.Paths!;
        VhdxVersion? version = control.Current;
        if (version is null || !_host.FileExists(paths.Version(version)))
        {
            return ProviderOpResult.Fail(ErrorCodes.StateConflict, "The current baseline version file is missing.", steps)
                .WithDetails(new Dictionary<string, object?> { ["reason"] = "baseline_missing" });
        }

        string? created = await CreateChildAsync(paths.Transition, paths.Version(version), cancellationToken).ConfigureAwait(false);
        steps.Add(new ProviderStep("create_transition_child", created is null, created));
        if (created is not null)
        {
            return ProviderOpResult.Fail(ErrorCodes.InternalError, "The refreeze helper child could not be created: " + created, steps)
                .WithDetails(new Dictionary<string, object?> { ["reason"] = "child_creation_failed" });
        }

        control.Mode = "frozen";
        control.Phase = VhdxPhase.RefreezePending;
        if (Save(store, control) is { } error)
        {
            return ProviderOpResult.Fail(ErrorCodes.InternalError, "control could not be written: " + error, steps);
        }

        steps.Add(new ProviderStep("control_refreeze_pending", true, null));
        return await ConvergeStepAsync("transition", control, steps, cancellationToken).ConfigureAwait(false);
    }

    /// <summary>
    /// Step 2 of the refreeze, in R (T is closed): promote T to the next baseline version, create the frozen child X with it as parent, point the frozen
    /// entry at X and make it the default. Every sub-step is idempotent, so a power loss anywhere re-enters here at the next boot of R.
    /// </summary>
    private async Task RefreezeStepTwoAsync(VhdxObservation obs, VhdxControl control, VhdxControlStore store, CancellationToken cancellationToken)
    {
        VhdxPaths paths = obs.Paths!;
        VhdxVersion? current = control.Current;
        if (current is null)
        {
            return;
        }

        if (control.ThawVersion is { } next)
        {
            // Promotion is a control change only: T was created at base\v<next>.vhdx and is never moved (a moved disk's relative parent locator is wrong).
            string promotedFile = paths.ThawFile(next);
            if (!_host.FileExists(promotedFile))
            {
                RecordRotation(store, control, 0, $"the thaw child base\\v{next}.vhdx does not exist; the refreeze cannot continue");
                return;
            }

            if (!ParentIsCurrent(promotedFile, current))
            {
                RecordRotation(store, control, 0, "the thaw child's parent is not the current baseline version; it is not promoted");
                return;
            }

            VirtualDiskIdentifiers ident = _disks.GetIdentifiers(promotedFile);
            VhdxFileFact? fact = _host.GetFileFact(promotedFile);
            if (control.Find(next) is null)
            {
                control.Versions.Add(new VhdxVersion
                {
                    N = next,
                    File = Path.GetFileName(promotedFile),
                    Parent = current.N,
                    CreatedAt = _clock.UtcNow,
                    Identifier = ident.Identifier?.ToString(),
                    Length = fact?.Length,
                    LastWrite = fact?.LastWriteUtc,
                });
            }

            control.CurrentVersion = next;
            control.ThawVersion = null;
            if (Save(store, control) is { } saved)
            {
                RecordRotation(store, control, 0, saved);
                return;
            }
        }

        string nextFile = paths.Version(control.Current!);

        // b) the frozen child X, child of the promoted version; both child files are free (R is running)
        var clock = Stopwatch.StartNew();
        _host.DeleteFile(paths.Child('b'));
        string? created = await CreateChildAsync(paths.Child('a'), nextFile, cancellationToken).ConfigureAwait(false);
        if (created is not null)
        {
            RecordRotation(store, control, clock.ElapsedMilliseconds, created);
            return;
        }

        MarkPrepared(control, 'a');
        control.FrozenChild = "a";
        control.Mode = "frozen";
        control.Phase = VhdxPhase.Idle;
        control.LastRotationAt = _clock.UtcNow;
        control.LastRotationMs = clock.ElapsedMilliseconds;
        control.LastRotationError = null;
        PruneVersions(control, paths);
        if (Save(store, control) is { } error)
        {
            RecordRotation(store, control, clock.ElapsedMilliseconds, error);
            return;
        }

        // c) the BCD follows control (frozen entry -> X, default -> frozen entry); the restart into X is requested by MaintainAsync
        await ConvergeAsync(await ObserveAsync(cancellationToken).ConfigureAwait(false), control, cancellationToken).ConfigureAwait(false);
    }

    // ---- thaw ----

    private async Task<ProviderOpResult> ThawAsync(
        VhdxObservation obs, VhdxControl control, VhdxControlStore store, NextSessionRequest request, List<ProviderStep> steps, CancellationToken cancellationToken)
    {
        VhdxPaths paths = obs.Paths!;
        switch (obs.Slot)
        {
            case VhdxSlot.Transition:
                return ProviderOpResult.Fail(ErrorCodes.StateConflict, "A refreeze is in progress in this session; thaw after the restart.", steps)
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "refreeze_in_progress" });

            case VhdxSlot.Thaw:
                // A refreeze that has not restarted yet is cancelled: R is unused, the default goes back to T.
                control.Mode = "thawed";
                control.Phase = VhdxPhase.Thawed;
                control.ThawRestarts = request.ThawRestarts;
                if (Save(store, control) is { } error)
                {
                    return ProviderOpResult.Fail(ErrorCodes.InternalError, "control could not be written: " + error, steps);
                }

                return await ConvergeStepAsync("thaw", control, steps, cancellationToken).ConfigureAwait(false);
        }

        // From a frozen child: create T as a fresh child of the current version (allowed: the version is open read-only).
        IReadOnlyList<BootReadinessCheck> checks = await EvaluateReadinessAsync(obs, cancellationToken).ConfigureAwait(false);
        if (Refusal(checks, "expand_on_mount", "state_durable", "hibernation", "bitlocker_host", "boot_entries", "layout") is { } refusal)
        {
            return refusal;
        }

        // A thaw or maintenance session persists its writes and grows (an update can take gigabytes): it starts only with at least the warning level free, not just the critical level.
        if (obs.Facts.HostLetter is { } hostLetter && _systemInfo.GetVolumeFacts(hostLetter).FreeBytes is { } hostFree && hostFree / (1024 * 1024) < _options.WarningFreeMb)
        {
            long freeNow = hostFree / (1024 * 1024);
            return ProviderOpResult.Fail(ErrorCodes.StateConflict,
                    $"The host volume has {freeNow} MB free; a thaw or maintenance session grows and needs at least {_options.WarningFreeMb} MB (the warning level). Free space on {hostLetter} first.", steps)
                .WithDetails(new Dictionary<string, object?> { ["reason"] = "host_space", ["free_mb"] = freeNow, ["warning_free_mb"] = _options.WarningFreeMb });
        }

        string? ensured = await EnsureEntriesAsync(obs, control, store, cancellationToken).ConfigureAwait(false);
        if (ensured is not null)
        {
            return ProviderOpResult.Fail(ErrorCodes.StateConflict, ensured, steps).WithDetails(new Dictionary<string, object?> { ["reason"] = "boot_entries_missing" });
        }

        VhdxVersion? version = control.Current;
        if (version is null || !_host.FileExists(paths.Version(version)))
        {
            return ProviderOpResult.Fail(ErrorCodes.StateConflict, "The current baseline version file is missing.", steps)
                .WithDetails(new Dictionary<string, object?> { ["reason"] = "baseline_missing" });
        }

        int thawNumber = control.ThawVersion ?? control.Versions.Max(v => v.N) + 1;
        string thawFile = paths.ThawFile(thawNumber); // created at its final path, next to its parent, and never moved
        bool reuse = control.Phase == VhdxPhase.ThawPending && control.ThawVersion is not null && _host.FileExists(thawFile); // requested before, never booted: nothing in it yet
        if (!reuse)
        {
            string? created = await CreateChildAsync(thawFile, paths.Version(version), cancellationToken).ConfigureAwait(false);
            steps.Add(new ProviderStep("create_thaw_child", created is null, created));
            if (created is not null)
            {
                return ProviderOpResult.Fail(ErrorCodes.InternalError, "The thaw child could not be created: " + created, steps)
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "child_creation_failed" });
            }
        }

        control.Mode = "thawed";
        control.Phase = VhdxPhase.ThawPending;
        control.ThawVersion = thawNumber;
        control.ThawRestarts = request.ThawRestarts;
        if (Save(store, control) is { } saveError)
        {
            return ProviderOpResult.Fail(ErrorCodes.InternalError, "control could not be written: " + saveError, steps);
        }

        return await ConvergeStepAsync("thaw", control, steps, cancellationToken).ConfigureAwait(false);
    }

    // ---- discard / rollback ----

    /// <summary>
    /// Maintenance rollback: forgets everything done in the thaw child and goes back to frozen children of the current version. From a thawed
    /// session a fresh frozen child is created (the version is open read-only) and T is deleted at the next frozen start.
    /// </summary>
    public async Task<ProviderOpResult> DiscardThawAsync(CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            VhdxObservation obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
            if (obs.Value is not { } control || obs.Paths is null)
            {
                return ProviderOpResult.Fail(ErrorCodes.StateConflict, "The layout is not prepared.");
            }

            var steps = new List<ProviderStep>();
            VhdxControlStore store = StoreFor(obs.Paths);
            switch (obs.Slot)
            {
                case VhdxSlot.Thaw or VhdxSlot.ChildA or VhdxSlot.ChildB:
                    break;
                default:
                    return ProviderOpResult.Fail(ErrorCodes.StateConflict, $"A thaw cannot be discarded from the {VhdxPaths.Wire(obs.Slot)} session.")
                        .WithDetails(new Dictionary<string, object?> { ["reason"] = "wrong_session" });
            }

            VhdxVersion? version = control.Current;
            if (version is null || !_host.FileExists(obs.Paths.Version(version)))
            {
                return ProviderOpResult.Fail(ErrorCodes.StateConflict, "The current baseline version file is missing.");
            }

            string? created = null;
            if (obs.Slot == VhdxSlot.Thaw)
            {
                _host.DeleteFile(obs.Paths.Child('b'));
                created = await CreateChildAsync(obs.Paths.Child('a'), obs.Paths.Version(version), cancellationToken).ConfigureAwait(false);
                if (created is not null && Guard.ReleaseReserveNow(obs.Paths))
                {
                    // a discard frees space, so it must not fail for lack of it: the reserve is given up and the child created again
                    created = await CreateChildAsync(obs.Paths.Child('a'), obs.Paths.Version(version), cancellationToken).ConfigureAwait(false);
                }
                steps.Add(new ProviderStep("create_frozen_child", created is null, created));
                if (created is not null)
                {
                    return ProviderOpResult.Fail(ErrorCodes.InternalError, "The frozen child could not be created: " + created, steps);
                }

                MarkPrepared(control, 'a');
                control.FrozenChild = "a";
            }

            control.Mode = "frozen";
            control.Phase = VhdxPhase.Idle;
            control.ThawRestarts = null; // ThawVersion stays: the file is deleted at the next frozen start
            if (Save(store, control) is { } error)
            {
                return ProviderOpResult.Fail(ErrorCodes.InternalError, "control could not be written: " + error, steps);
            }

            if (obs.Slot != VhdxSlot.Thaw)
            {
                await RotateAsync(await ObserveAsync(cancellationToken).ConfigureAwait(false), control, store, cancellationToken).ConfigureAwait(false);
            }

            return await ConvergeStepAsync("frozen", control, steps, cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            _gate.Release();
        }
    }

    /// <summary>
    /// Baseline rollback: a new frozen child of version <paramref name="version"/> (an ancestor of the running chain is open read-only, so this is
    /// allowed), the frozen entry points at it, the machine restarts into it. Only from a frozen session.
    /// </summary>
    public async Task<ProviderOpResult> RollbackBaselineAsync(int version, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            VhdxObservation obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
            if (obs.Value is not { } control || obs.Paths is null || obs.Slot is not (VhdxSlot.ChildA or VhdxSlot.ChildB) || control.Phase != VhdxPhase.Idle)
            {
                return ProviderOpResult.Fail(ErrorCodes.StateConflict, "A baseline rollback needs a frozen session with nothing pending.")
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "wrong_session" });
            }

            VhdxVersion? target = control.Find(version);
            if (target is null || version == control.CurrentVersion || !RollbackTargets(control).Contains(version) || !_host.FileExists(obs.Paths.Version(target)))
            {
                return ProviderOpResult.Fail(ErrorCodes.InvalidRequest, $"Baseline version {version} is not a rollback target.")
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "version_not_available", ["targets"] = RollbackTargets(control).ToArray() });
            }

            char running = obs.Slot == VhdxSlot.ChildA ? 'a' : 'b';
            char other = running == 'a' ? 'b' : 'a';
            var steps = new List<ProviderStep>();
            string? created = await CreateChildAsync(obs.Paths.Child(other), obs.Paths.Version(target), cancellationToken).ConfigureAwait(false);
            steps.Add(new ProviderStep("create_child_of_version", created is null, created));
            if (created is not null)
            {
                return ProviderOpResult.Fail(ErrorCodes.InternalError, "The child could not be created: " + created, steps);
            }

            control.CurrentVersion = version;
            MarkPrepared(control, other);
            control.FrozenChild = other.ToString();
            VhdxControlStore store = StoreFor(obs.Paths);
            if (Save(store, control) is { } error)
            {
                return ProviderOpResult.Fail(ErrorCodes.InternalError, "control could not be written: " + error, steps);
            }

            return await ConvergeStepAsync("frozen", control, steps, cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            _gate.Release();
        }
    }

    /// <summary>The versions a rollback may go to: the current version's chain (first <c>keep_versions</c>) plus the newest <c>keep_versions</c> versions overall.</summary>
    public static IReadOnlyCollection<int> RollbackTargets(VhdxControl control)
    {
        int keep = Math.Clamp(control.KeepVersions, 1, 5);
        var targets = new HashSet<int>(control.Chain().Take(keep).Select(v => v.N));
        foreach (VhdxVersion v in control.Versions.OrderByDescending(v => v.N).Take(keep))
        {
            targets.Add(v.N);
        }

        targets.Remove(control.CurrentVersion);
        return targets;
    }

    /// <summary>Deletes versions that are neither an ancestor of anything worth keeping nor within the newest <c>keep_versions</c> (abandoned branches after a rollback).</summary>
    private void PruneVersions(VhdxControl control, VhdxPaths paths)
    {
        int keep = Math.Clamp(control.KeepVersions, 1, 5);
        var keepSet = new HashSet<int>();
        foreach (VhdxVersion root in new[] { control.Current! }.Concat(control.Versions.OrderByDescending(v => v.N).Take(keep)))
        {
            foreach (VhdxVersion v in control.Chain(root.N))
            {
                keepSet.Add(v.N);
            }
        }

        foreach (VhdxVersion v in control.Versions.Where(v => !keepSet.Contains(v.N)).ToList())
        {
            if (_host.DeleteFile(paths.Version(v)) is null)
            {
                control.Versions.Remove(v);
            }
        }
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // BCD convergence (control -> BCD)
    // ------------------------------------------------------------------------------------------------------------------------

    private async Task<ProviderOpResult> ConvergeStepAsync(string targetDefault, VhdxControl control, List<ProviderStep> steps, CancellationToken cancellationToken)
    {
        VhdxObservation obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
        IReadOnlyList<string> failures = await ConvergeAsync(obs, control, cancellationToken).ConfigureAwait(false);
        steps.Add(new ProviderStep("boot_configuration", failures.Count == 0, failures.Count == 0 ? $"the default boot entry is {targetDefault}" : string.Join("; ", failures)));
        return failures.Count == 0
            ? ProviderOpResult.Ok(steps)
            : ProviderOpResult.Fail(ErrorCodes.VerificationFailed, "The boot configuration could not be set: " + string.Join("; ", failures), steps)
                .WithDetails(new Dictionary<string, object?> { ["reason"] = "boot_configuration_failed" });
    }

    /// <summary>The entry id that must be the boot manager's default for the control record.</summary>
    private static string? ExpectedDefault(VhdxControl control) => control.Phase switch
    {
        VhdxPhase.ThawPending or VhdxPhase.Thawed => control.EntryThaw,
        VhdxPhase.RefreezePending => control.EntryTransition,
        _ => control.EntryFrozen,
    };

    /// <summary>The file (relative to DMSNative, for example <c>child-a.vhdx</c> or <c>base\v2.vhdx</c>) an entry must boot, or <c>null</c> when the entry is not in use in this phase.</summary>
    private static string? ExpectedFile(VhdxControl control, string entryId)
    {
        if (BcdIds.Equal(entryId, control.EntryFrozen))
        {
            return $"child-{control.FrozenChild}.vhdx";
        }

        if (BcdIds.Equal(entryId, control.EntryThaw))
        {
            return control.Phase is VhdxPhase.ThawPending or VhdxPhase.Thawed && control.ThawVersion is not null ? @"base\" + VhdxPaths.VersionFileName(control.ThawVersion ?? 0) : null;
        }

        if (BcdIds.Equal(entryId, control.EntryTransition))
        {
            return control.Phase == VhdxPhase.RefreezePending ? "transition.vhdx" : null;
        }

        return null;
    }

    private string RelativeOf(VhdxPaths paths, string file) => Path.Combine(paths.Root, file);

    /// <summary>
    /// The display order the boot manager must have: only the entry that boots next. Exception, the first step of a refreeze (phase <c>RefreezePending</c>): [transition, frozen]. The transition
    /// session runs the engine that is inside the OLD version (a child of the read-write thaw disk cannot be made, so the version skew is inherent), and that engine may not know the display
    /// order hardening: when it sets the default to the frozen entry without touching the display order, the boot manager must still find the frozen entry in it. The frozen session's engine
    /// then reduces the order to the frozen entry alone.
    /// </summary>
    private IReadOnlyList<string> ExpectedOrder(VhdxControl control, string expected, VhdxPaths paths)
    {
        if (control.Phase == VhdxPhase.RefreezePending && BcdIds.Equal(expected, control.EntryTransition) && control.EntryFrozen is { } frozen
            && ExpectedFile(control, frozen) is { } frozenFile && _host.FileExists(RelativeOf(paths, frozenFile)))
        {
            return [expected, frozen];
        }

        return [expected];
    }

    /// <summary>
    /// Compares the BCD with control and fixes every difference, each one verified by readback, and NEVER points an entry or the default at a file that
    /// does not exist. Returns the failures (empty = converged).
    /// </summary>
    private async Task<IReadOnlyList<string>> ConvergeAsync(VhdxObservation obs, VhdxControl control, CancellationToken cancellationToken)
    {
        var failures = new List<string>();
        var fixes = new List<string>();
        if (obs.Paths is null || obs.Bcd is null)
        {
            failures.Add(obs.BcdError ?? "the host volume could not be read");
            return failures;
        }

        string? letter = obs.Facts.HostLetter;
        foreach (string? entryId in new[] { control.EntryFrozen, control.EntryThaw, control.EntryTransition })
        {
            if (entryId is null || ExpectedFile(control, entryId) is not { } file)
            {
                continue;
            }

            BootEntry? entry = obs.Bcd.Find(entryId);
            if (entry is null)
            {
                failures.Add($"the engine entry {entryId} is missing from the BCD");
                continue;
            }

            if (string.Equals(RelPathOf(entry.OsDeviceVhd), file, StringComparison.OrdinalIgnoreCase)
                && string.Equals(RelPathOf(entry.DeviceVhd), file, StringComparison.OrdinalIgnoreCase))
            {
                continue;
            }

            if (!_host.FileExists(RelativeOf(obs.Paths, file)))
            {
                failures.Add($"{file} does not exist, so entry {entryId} is not pointed at it");
                continue;
            }

            if (letter is null)
            {
                failures.Add("the host volume has no drive letter in this session; a BCD entry cannot be written");
                continue;
            }

            string? error = await _bcd.SetVhdDeviceAsync(entryId, new VhdReference(letter, VhdxPaths.BcdPath(file)), cancellationToken).ConfigureAwait(false);
            if (error is null)
            {
                fixes.Add($"entry {entryId} -> {file}");
            }
            else
            {
                failures.Add(error);
            }
        }

        string? expected = ExpectedDefault(control);
        bool defaultMismatch = expected is not null && !BcdIds.Equal(obs.Bcd.Manager.DefaultId, expected);
        bool expectedUsable = expected is not null && ExpectedFile(control, expected) is { } usableFile && _host.FileExists(RelativeOf(obs.Paths, usableFile));
        if (defaultMismatch && !expectedUsable)
        {
            failures.Add($"the default entry cannot be set to {expected}: its disk file does not exist");
        }

        // The default and the display order are ONE operation (BootDefaultOrder): never a default outside the order. No boot menu for students: the menu shows only the entry that
        // boots next (in a refreeze's first step also the frozen entry, see ExpectedOrder) and does not wait. The other entries stay in the store (a bootsequence still boots them).
        if (expected is not null && expectedUsable)
        {
            IReadOnlyList<string> wantedOrder = ExpectedOrder(control, expected, obs.Paths);
            bool orderWrong = !(obs.Bcd.Manager.DisplayOrder.Count == wantedOrder.Count && obs.Bcd.Manager.DisplayOrder.Zip(wantedOrder).All(p => BcdIds.Equal(p.First, p.Second)));
            if (defaultMismatch || orderWrong)
            {
                string? error = await BootDefaultOrder.SetAsync(_bcd, obs.Bcd.Manager, expected, wantedOrder, cancellationToken).ConfigureAwait(false);
                (error is null ? fixes : failures).Add(error ?? (defaultMismatch ? $"default -> {expected} (displayorder with it)" : "displayorder -> the next entry only"));
            }

            if (obs.Bcd.Manager.TimeoutSeconds != VhdxOptions.MenuTimeoutSeconds)
            {
                string? error = await _bcd.SetTimeoutAsync(VhdxOptions.MenuTimeoutSeconds, cancellationToken).ConfigureAwait(false);
                (error is null ? fixes : failures).Add(error ?? "timeout -> 0");
            }
        }

        if (obs.Bcd.Manager.BootSequence.Count > 0 && !BootSequenceAllowed(obs, control))
        {
            string? error = await _bcd.ClearBootSequenceAsync(cancellationToken).ConfigureAwait(false);
            (error is null ? fixes : failures).Add(error ?? "a foreign bootsequence was cleared");
        }

        _ = fixes;
        return failures;
    }

    /// <summary>Re-applies the host hardening of this session. Never throws; what could not be done shows as a failed readiness item.</summary>
    private async Task HardenAsync(VhdxObservation obs, CancellationToken cancellationToken)
    {
        try
        {
            if (obs.Slot is VhdxSlot.ChildA or VhdxSlot.ChildB or VhdxSlot.Thaw or VhdxSlot.Transition)
            {
                await EnsureAclLockedAsync(obs, cancellationToken).ConfigureAwait(false);
            }

            if (obs.Slot == VhdxSlot.Thaw)
            {
                EnsureHostHidden(obs);
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or InvalidOperationException)
        {
            // reported by the readiness items
        }
    }

    private static string AclPath(VhdxObservation obs) =>
        obs.Facts.HostLetter is { } letter ? letter + @"\" + VhdxPaths.RootName : obs.Paths!.Root;

    private async Task<DirectoryAclState> ReadAclCachedAsync(VhdxObservation obs, CancellationToken cancellationToken)
    {
        if (_aclState is null || _aclAt is null || _clock.UtcNow - _aclAt > TimeSpan.FromMinutes(5))
        {
            _aclState = await _hostSecurity!.ReadAclAsync(AclPath(obs), cancellationToken).ConfigureAwait(false);
            _aclAt = _clock.UtcNow;
        }

        return _aclState;
    }

    /// <summary>Locks <c>\DMSNative</c> to SYSTEM and Administrators when it is not (every start and every upkeep; verified by readback). Returns an error text or <c>null</c>.</summary>
    private async Task<string?> EnsureAclLockedAsync(VhdxObservation obs, CancellationToken cancellationToken)
    {
        if (_hostSecurity is null || obs.Paths is null)
        {
            return null;
        }

        DirectoryAclState state = await _hostSecurity.ReadAclAsync(AclPath(obs), cancellationToken).ConfigureAwait(false);
        _aclState = state;
        _aclAt = _clock.UtcNow;
        if (state.Locked == true)
        {
            return null;
        }

        string? error = await _hostSecurity.LockDirectoryAsync(AclPath(obs), cancellationToken).ConfigureAwait(false);
        if (error is not null)
        {
            return error;
        }

        _aclState = await _hostSecurity.ReadAclAsync(AclPath(obs), cancellationToken).ConfigureAwait(false);
        return _aclState.Locked == true ? null : "the folder security could not be verified after it was set: " + _aclState.Detail;
    }

    /// <summary>
    /// Hides the host volume from Explorer: the host drive's bit in the machine wide <c>NoDrives</c> policy (existing bits are kept). Only meaningful in a session whose
    /// registry persists into the baseline (the thaw session): callers pass only that. Returns an error text or <c>null</c>.
    /// </summary>
    private string? EnsureHostHidden(VhdxObservation obs)
    {
        if (obs.Facts.HostLetter is not { Length: >= 1 } letter || !char.IsLetter(letter[0]))
        {
            return "the host volume has no drive letter in this session";
        }

        int bit = 1 << (char.ToUpperInvariant(letter[0]) - 'A');
        // NoDrives hides the drive, NoViewOnDrive stops Explorer and file dialogs opening it when the path is typed (owner request after CIU, E29).
        foreach (string value in new[] { VhdxOptions.NoDrivesValue, VhdxOptions.NoViewOnDriveValue })
        {
            int mask = _registry.GetDword(VhdxOptions.NoDrivesKey, value) ?? 0;
            if ((mask & bit) != 0)
            {
                continue;
            }

            _registry.SetValue(VhdxOptions.NoDrivesKey, value, mask | bit, RegistryValueType.DWord);
            if (((_registry.GetDword(VhdxOptions.NoDrivesKey, value) ?? 0) & bit) == 0)
            {
                return $"the {value} policy could not be read back";
            }
        }

        return null;
    }

    /// <summary>
    /// Boots recovery once: the boot sequence names the remembered original (service OS) loader entry, which is not displayed (the menu shows only the entry that
    /// boots next) but is still in the store. The next restart boots it; the boot manager then forgets the sequence. Never from a baseline booted directly.
    /// </summary>
    public async Task<ProviderOpResult> BootOnceAsync(string target, CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            return await BootOnceCoreAsync(target, cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            _gate.Release();
        }
    }

    /// <summary>The boot-once work without the lock (the upkeep already holds it).</summary>
    private async Task<ProviderOpResult> BootOnceCoreAsync(string target, CancellationToken cancellationToken)
    {
        {
            if (!string.Equals(target, "service-os", StringComparison.OrdinalIgnoreCase))
            {
                return ProviderOpResult.Fail(ErrorCodes.InvalidRequest, "the only boot-once target is service-os")
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "unknown_target" });
            }

            VhdxObservation obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
            if (obs.Slot == VhdxSlot.Base)
            {
                return ProviderOpResult.Fail(ErrorCodes.StateConflict, "Windows runs from the baseline itself; nothing is changed there.")
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "baseline_booted_directly" });
            }

            if (obs.Value is not { } control || obs.Bcd is null)
            {
                return ProviderOpResult.Fail(ErrorCodes.StateConflict, obs.BcdError ?? "the layout has not been prepared (no control record)")
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "layout_not_prepared" });
            }

            if (control.EntryOriginal is not { } original || !BootEntryLocator.IsWindowsLoader(obs.Bcd.Find(original)))
            {
                return ProviderOpResult.Fail(ErrorCodes.StateConflict, "the original (service OS) loader entry is not remembered or no longer in the boot configuration")
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "original_entry_missing" });
            }

            string? error = await _bcd.SetBootSequenceAsync([original], cancellationToken).ConfigureAwait(false);
            return error is null
                ? ProviderOpResult.Ok([new ProviderStep("boot_sequence", true, $"the next restart boots {original} once")])
                : ProviderOpResult.Fail(ErrorCodes.VerificationFailed, error);
        }
    }

    private bool BootSequenceAllowed(VhdxObservation obs, VhdxControl control) =>
        obs.Bcd!.Manager.BootSequence.All(id =>
            BcdIds.Equal(id, control.EntryFrozen) || BcdIds.Equal(id, control.EntryThaw) || BcdIds.Equal(id, control.EntryTransition) || BcdIds.Equal(id, control.EntryOriginal)
            || IsRecoveryBootEntry(id, obs));

    /// <summary>
    /// True when <paramref name="id"/> is the one-time WinPE entry of the recovery provider. Not recognised by description text alone (anybody can
    /// name an entry that way): the id must be the entry GUID the recovery provider recorded in <c>\DMSRecovery\pending-op.json</c> on the host volume
    /// AND the BCD must show that entry as an OS loader with that description booting a ramdisk from <c>\DMSRecovery\winpe\boot.wim</c>.
    /// Anything else stays a foreign boot sequence (tamper) and is cleared.
    /// </summary>
    private bool IsRecoveryBootEntry(string id, VhdxObservation obs)
    {
        BootEntry? entry = obs.Bcd?.Find(id);
        if (entry is null || entry.Kind != BootEntryKind.OsLoader || entry.Description != Recovery.RecoveryPaths.EntryDescription
            || entry.Device is null
            || !entry.Device.StartsWith("ramdisk=", StringComparison.OrdinalIgnoreCase)
            || entry.Device.IndexOf(Recovery.RecoveryPaths.BcdPath(@"winpe\boot.wim"), StringComparison.OrdinalIgnoreCase) < 0)
        {
            return false;
        }

        string? hostRoot = obs.Facts.HostRoot;
        if (string.IsNullOrEmpty(hostRoot))
        {
            return false;
        }

        try
        {
            byte[]? bytes = _host.ReadAllBytes(Path.Combine(hostRoot, Recovery.RecoveryPaths.RootName, "pending-op.json"));
            if (bytes is null || bytes.Length == 0 || bytes.Length > 1_000_000)
            {
                return false;
            }

            Recovery.PendingOp? pending = FreezeJson.Deserialize<Recovery.PendingOp>(System.Text.Encoding.UTF8.GetString(bytes));
            return pending?.EntryId is { Length: > 0 } recorded && BcdIds.Equal(recorded, id);
        }
        catch (Exception ex) when (ex is System.Text.Json.JsonException or IOException or UnauthorizedAccessException or ArgumentException)
        {
            return false;
        }
    }

    private static bool InDmsNativeRoot(VhdReference? vhd) =>
        vhd is not null && vhd.Path.StartsWith(@"\" + VhdxPaths.RootName + @"\", StringComparison.OrdinalIgnoreCase);

    // ------------------------------------------------------------------------------------------------------------------------
    // Analysis (read only) and maintenance (tamper repair, integrity, exhaustion, restart needs)
    // ------------------------------------------------------------------------------------------------------------------------

    public VhdxFindings Analyse(VhdxObservation obs)
    {
        var findings = new VhdxFindings();
        VhdxControl? control = obs.Value;
        if (control is null || obs.Paths is null)
        {
            return findings;
        }

        if (obs.Bcd is not null)
        {
            string? expected = ExpectedDefault(control);
            BootEntry? defaultEntry = obs.Bcd.Manager.DefaultId is null ? null : obs.Bcd.Find(obs.Bcd.Manager.DefaultId);
            findings.DefaultEntry = defaultEntry is null ? "unknown"
                : BcdIds.Equal(defaultEntry.Id, control.EntryFrozen) ? "frozen"
                : BcdIds.Equal(defaultEntry.Id, control.EntryThaw) ? "thaw"
                : BcdIds.Equal(defaultEntry.Id, control.EntryTransition) ? "transition"
                : "other";
            findings.NextBoot = defaultEntry is null ? "unknown" : NextBootName(RelPathOf(defaultEntry.OsDeviceVhd), findings.DefaultEntry);

            foreach (string? entryId in new[] { control.EntryFrozen, control.EntryThaw, control.EntryTransition })
            {
                if (entryId is null || ExpectedFile(control, entryId) is not { } file)
                {
                    continue;
                }

                BootEntry? entry = obs.Bcd.Find(entryId);
                if (entry is null)
                {
                    findings.BcdMismatches.Add($"entry {entryId} is missing");
                }
                else if (!string.Equals(RelPathOf(entry.OsDeviceVhd), file, StringComparison.OrdinalIgnoreCase)
                    || !string.Equals(RelPathOf(entry.DeviceVhd), file, StringComparison.OrdinalIgnoreCase))
                {
                    findings.BcdMismatches.Add($"entry {entryId} boots {RelPathOf(entry.OsDeviceVhd) ?? "?"} instead of {file}");
                }
            }

            if (expected is not null && !BcdIds.Equal(obs.Bcd.Manager.DefaultId, expected))
            {
                findings.BcdMismatches.Add($"the default entry is {obs.Bcd.Manager.DefaultId ?? "unset"} instead of {expected}");
            }

            if (expected is not null && ExpectedFile(control, expected) is { } expectedPath && _host.FileExists(RelativeOf(obs.Paths, expectedPath)))
            {
                IReadOnlyList<string> order = obs.Bcd.Manager.DisplayOrder;
                IReadOnlyList<string> wantedOrder = ExpectedOrder(control, expected, obs.Paths);
                if (!(order.Count == wantedOrder.Count && order.Zip(wantedOrder).All(p => BcdIds.Equal(p.First, p.Second))))
                {
                    findings.BcdMismatches.Add(BootDefaultOrder.DefaultOutsideOrder(obs.Bcd.Manager)
                        ? "the default entry is not in the boot menu order (the boot manager would boot the first entry of the order instead)"
                        : $"the boot menu shows {order.Count} entr{(order.Count == 1 ? "y" : "ies")} instead of {(wantedOrder.Count == 1 ? "only the next one" : "the next one and the frozen entry")}");
                }

                if (obs.Bcd.Manager.TimeoutSeconds != VhdxOptions.MenuTimeoutSeconds)
                {
                    findings.BcdMismatches.Add($"the boot menu timeout is {obs.Bcd.Manager.TimeoutSeconds?.ToString() ?? "unset"} instead of {VhdxOptions.MenuTimeoutSeconds}");
                }
            }

            if (obs.Bcd.Manager.BootSequence.Count > 0 && !BootSequenceAllowed(obs, control))
            {
                findings.BcdMismatches.Add("a foreign bootsequence is set");
            }

            findings.BcdConsistent = findings.BcdMismatches.Count == 0;
        }

        if (control.Phase == VhdxPhase.Idle && obs.Slot is VhdxSlot.ChildA or VhdxSlot.ChildB or VhdxSlot.Transition)
        {
            string nextChild = Path.Combine(obs.Paths.Root, $"child-{control.FrozenChild}.vhdx");
            bool isRunning = (obs.Slot == VhdxSlot.ChildA && control.FrozenChild == "a") || (obs.Slot == VhdxSlot.ChildB && control.FrozenChild == "b");
            findings.NextChildReady = !isRunning && _host.FileExists(nextChild) && findings.DefaultEntry == "frozen";
        }

        // Baseline integrity: only versions that were sealed (identifier recorded) can be compared.
        bool anySealed = false;
        foreach (VhdxVersion v in control.Versions)
        {
            string path = obs.Paths.Version(v);
            if (!_host.FileExists(path))
            {
                findings.IntegrityFailures.Add($"baseline version {v.N} ({v.File}) is missing");
                continue;
            }

            if (v.Identifier is null)
            {
                continue;
            }

            anySealed = true;
            VhdxFileFact? fact = _host.GetFileFact(path);
            if (v.Length is { } length && fact is not null && fact.Length != length)
            {
                findings.IntegrityFailures.Add($"baseline version {v.N} changed size ({length} -> {fact.Length} bytes)");
            }
            else if (v.LastWrite is { } stamp && fact is not null && fact.LastWriteUtc != stamp)
            {
                findings.IntegrityFailures.Add($"baseline version {v.N} was written after it was sealed");
            }
            else
            {
                VirtualDiskIdentifiers ident = _disks.GetIdentifiers(path);
                if (ident.Identifier is { } id && !string.Equals(id.ToString(), v.Identifier, StringComparison.OrdinalIgnoreCase))
                {
                    findings.IntegrityFailures.Add($"baseline version {v.N} has a different identifier");
                }
            }
        }

        findings.BaselineUnchanged = findings.IntegrityFailures.Count > 0 ? false : anySealed ? true : null;
        return findings;
    }

    private static string NextBootName(string? relativePath, string entry) => entry switch
    {
        "other" => "other",
        "thaw" => "thaw",
        "transition" => "transition",
        _ => relativePath?.ToLowerInvariant() switch
        {
            "child-a.vhdx" => "child_a",
            "child-b.vhdx" => "child_b",
            _ => "unknown",
        },
    };

    /// <summary>
    /// Upkeep. Repairs boot configuration tampering (control wins), seals versions that were not sealed yet (only while the baseline is closed),
    /// checks integrity and the host volume, and returns the restart reason when a restart is needed now.
    /// </summary>
    public async Task<string?> MaintainAsync(CancellationToken cancellationToken)
    {
        await _gate.WaitAsync(cancellationToken).ConfigureAwait(false);
        try
        {
            bool due = _lastMaintain is null || _clock.UtcNow - _lastMaintain >= _options.MaintainInterval;
            VhdxObservation obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
            await Guard.RunAsync(obs, cancellationToken).ConfigureAwait(false); // at every upkeep: a thaw session can fill the disk within the hour
            if (obs.Value is not { } control || obs.Paths is null || obs.Slot is VhdxSlot.Other or VhdxSlot.Base)
            {
                return null; // a baseline booted directly is only reported
            }

            if (obs.Slot == VhdxSlot.Transition && control.Phase == VhdxPhase.RefreezePending)
            {
                // The second refreeze step failed at start (for example no space for the child): it is retried at every upkeep.
                await RefreezeStepTwoAsync(obs, control, StoreFor(obs.Paths), cancellationToken).ConfigureAwait(false);
                obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
                if (obs.Value is not { } refreshed)
                {
                    return null;
                }

                control = refreshed;
            }

            if (due && obs.Bcd is not null)
            {
                _lastMaintain = _clock.UtcNow;
                VhdxFindings before = Analyse(obs);
                if (before.BcdMismatches.Count > 0)
                {
                    IReadOnlyList<string> failures = await ConvergeAsync(obs, control, cancellationToken).ConfigureAwait(false);
                    control.TamperRepairedAt = _clock.UtcNow;
                    control.TamperDetail = string.Join("; ", before.BcdMismatches) + (failures.Count > 0 ? " | NOT repaired: " + string.Join("; ", failures) : string.Empty);
                    Save(StoreFor(obs.Paths!), control);
                }

                if (obs.Slot is VhdxSlot.ChildA or VhdxSlot.ChildB or VhdxSlot.Transition && SealUnsealed(control, obs.Paths!))
                {
                    Save(StoreFor(obs.Paths!), control);
                }

                await HardenAsync(obs, cancellationToken).ConfigureAwait(false);
                obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
            }

            // The event log of a child that was just booted may not be readable in the first seconds: the unknown finding is tried again (a few times per run).
            if (obs.Slot is VhdxSlot.ChildA or VhdxSlot.ChildB && control.SessionChildReused is null && _stampRetries < MaxStampRetries
                && SameBootSession(control.SessionBootId, control.SessionBoot, ReadBootId(), _systemInfo.GetBootInfo().BootTime))
            {
                _stampRetries++;
                await RefineStampAsync(obs, control, StoreFor(obs.Paths!), cancellationToken).ConfigureAwait(false);
            }

            // First-boot health gate: a protected Windows that did not get C: cannot sign anybody in (the profile paths say C:\), so it asks for the way out.
            if (await SystemDriveGateAsync(obs, cancellationToken).ConfigureAwait(false) is { } gateReason)
            {
                return gateReason;
            }

            return await DecideRestartAsync(obs, control, cancellationToken).ConfigureAwait(false);
        }
        finally
        {
            _gate.Release();
        }
    }

    /// <summary>The drive letter the protected Windows must have (the registry of the baseline says C:\ everywhere).</summary>
    public const string ExpectedSystemDrive = "C:";

    /// <summary>How many times the gate may ask for the self-recovery per layout; after that it only reports (a failing recovery must not loop).</summary>
    public const int MaxSystemDriveRecoveries = 2;

    private bool _systemDriveChecked;

    /// <summary>
    /// The system drive gate (lab E-lab-5: a converted PC booted its VHDX as D: because the captured MountedDevices still mapped C: to the physical partition). Once per
    /// engine run, in a session booted from the DMS virtual disk: the running Windows must have <c>C:</c> as its system drive and every real user profile
    /// (<c>S-1-5-21-*</c> under ProfileList) must live on it. Otherwise: the critical event <c>system_drive_mismatch</c>, then the self-recovery of <c>vhdx uninstall --request</c>
    /// (<c>\DMSNative\pending-service-op.json</c> on the host volume, reached by its volume GUID, plus the one-time boot into the service OS) and the restart reason, which the
    /// engine carries out behind its restart guard. Bounded by <see cref="MaxSystemDriveRecoveries"/> and by one attempt per boot, recorded in persist. Never throws.
    /// </summary>
    private async Task<string?> SystemDriveGateAsync(VhdxObservation obs, CancellationToken cancellationToken)
    {
        if (_systemDriveChecked || obs.Paths is null || obs.Slot is VhdxSlot.Other or VhdxSlot.Base)
        {
            return null;
        }

        try
        {
            string system = _platform.SystemDrive.TrimEnd('\\').ToUpperInvariant();
            List<string> foreign = ForeignProfilePaths(system);
            _systemDriveChecked = true;
            if (system == ExpectedSystemDrive && foreign.Count == 0)
            {
                return null;
            }

            Guard.Raise("system_drive_mismatch", EventSeverity.Critical, new Dictionary<string, object?>
            {
                ["system_drive"] = system,
                ["expected"] = ExpectedSystemDrive,
                ["offending_profile_paths"] = foreign,
                ["slot"] = VhdxPaths.Wire(obs.Slot),
            });

            string recordPath = Path.Combine(obs.Paths.PersistDirectory, SystemDriveGateRecord.FileName);
            DateTimeOffset bootTime = _systemInfo.GetBootInfo().BootTime;
            SystemDriveGateRecord record = ReadGateRecord(recordPath);
            int? bootId = ReadBootId();
            bool sameBoot = record.BootId is { } recordedId && bootId is { } currentId
                ? recordedId == currentId
                : record.Boot is { } last && DateTimeOffset.TryParse(last, out DateTimeOffset lastBoot) && Math.Abs((lastBoot - bootTime).TotalSeconds) < 60;
            if (sameBoot)
            {
                return null; // already handled in this boot (the engine restarted inside it)
            }

            string requestPath = Path.Combine(obs.Paths.Root, Install.ServiceOsHelper.RequestFileName);
            string? skipped = null;
            string? reason = null;
            if (record.Attempts >= MaxSystemDriveRecoveries)
            {
                skipped = $"the self-recovery was already requested {record.Attempts} times and the system drive is still wrong; automatic recovery stopped";
            }
            else if (_host.FileExists(requestPath))
            {
                skipped = "a service-OS request is already pending (the next restart boots the service OS)";
            }
            else
            {
                var request = new Install.ServiceOpRequest
                {
                    Op = Install.ServiceOpRequest.OpUndo,
                    RequestedAt = _clock.UtcNow,
                    RequestedBy = "dms-freeze engine: system_drive_mismatch",
                };
                if (_host.WriteAllBytes(requestPath, System.Text.Encoding.UTF8.GetBytes(System.Text.Json.JsonSerializer.Serialize(request))) is { } writeError)
                {
                    skipped = "the service-OS request could not be written: " + writeError;
                }
                else
                {
                    ProviderOpResult bootOnce = await BootOnceCoreAsync("service-os", cancellationToken).ConfigureAwait(false);
                    if (!bootOnce.Success)
                    {
                        _host.DeleteFile(requestPath); // no half-armed request: without the one-time boot nothing would act on it
                        skipped = "the one-time boot into the service OS could not be set: " + bootOnce.Message;
                    }
                    else
                    {
                        reason = $"system drive is {system}, not {ExpectedSystemDrive}: restarting into the service OS to remove the protection";
                    }
                }
            }

            record.Boot = bootTime.ToString("O");
            record.BootId = bootId;
            record.Attempts++;
            record.LastAt = _clock.UtcNow;
            record.Outcome = reason is null ? "not_requested: " + skipped : "requested";
            WriteGateRecord(recordPath, record, obs.Paths);
            Guard.Raise(reason is null ? "system_drive_recovery_skipped" : "system_drive_recovery_requested", reason is null ? EventSeverity.Critical : EventSeverity.Warning,
                new Dictionary<string, object?> { ["system_drive"] = system, ["detail"] = reason ?? skipped, ["attempts"] = record.Attempts });
            return reason;
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            Guard.Raise("provider_error", EventSeverity.Warning, new Dictionary<string, object?> { ["message"] = "the system drive check failed: " + ex.Message });
            return null;
        }
    }

    private SystemDriveGateRecord ReadGateRecord(string file)
    {
        try
        {
            return _host.ReadAllBytes(file) is { } bytes
                ? System.Text.Json.JsonSerializer.Deserialize<SystemDriveGateRecord>(System.Text.Encoding.UTF8.GetString(bytes)) ?? new SystemDriveGateRecord()
                : new SystemDriveGateRecord();
        }
        catch (System.Text.Json.JsonException)
        {
            return new SystemDriveGateRecord();
        }
    }

    private void WriteGateRecord(string file, SystemDriveGateRecord record, VhdxPaths paths)
    {
        _host.EnsureDirectory(paths.PersistDirectory);
        _host.WriteAllBytes(file, System.Text.Encoding.UTF8.GetBytes(System.Text.Json.JsonSerializer.Serialize(record)));
    }

    /// <summary>The ProfileImagePath of every real user profile (<c>S-1-5-21-*</c>) that is not on <paramref name="systemDrive"/>. Service and system profiles are not considered.</summary>
    private List<string> ForeignProfilePaths(string systemDrive)
    {
        const string ProfileList = @"HKLM\SOFTWARE\Microsoft\Windows NT\CurrentVersion\ProfileList";
        var foreign = new List<string>();
        foreach (string sid in _registry.GetSubKeyNames(ProfileList))
        {
            if (!sid.StartsWith("S-1-5-21-", StringComparison.OrdinalIgnoreCase) || sid.EndsWith(".bak", StringComparison.OrdinalIgnoreCase))
            {
                continue;
            }

            string? path = _registry.GetString(ProfileList + "\\" + sid, "ProfileImagePath");
            if (string.IsNullOrWhiteSpace(path))
            {
                continue;
            }

            path = path.Replace("%SystemDrive%", systemDrive, StringComparison.OrdinalIgnoreCase);
            if (!path.StartsWith(systemDrive + "\\", StringComparison.OrdinalIgnoreCase))
            {
                foreign.Add(path);
            }
        }

        return foreign;
    }

    /// <summary>Records identifier, size and timestamp of versions that have none (a version is only sealed while it is closed). Returns true when something changed.</summary>
    private bool SealUnsealed(VhdxControl control, VhdxPaths paths)
    {
        bool changed = false;
        foreach (VhdxVersion v in control.Versions.Where(v => v.Identifier is null))
        {
            string path = paths.Version(v);
            VhdxFileFact? fact = _host.GetFileFact(path);
            VirtualDiskIdentifiers ident = _disks.GetIdentifiers(path);
            if (fact is null || ident.Identifier is null)
            {
                continue;
            }

            v.Identifier = ident.Identifier.ToString();
            v.Length = fact.Length;
            v.LastWrite = fact.LastWriteUtc;
            changed = true;
        }

        return changed;
    }

    /// <summary>The first part of the upkeep result: the restart reason, behind the boot-loop guard for the transition session.</summary>
    private async Task<string?> DecideRestartAsync(VhdxObservation obs, VhdxControl control, CancellationToken cancellationToken)
    {
        string? reason = RestartReason(obs, control);
        if (obs.Paths is null)
        {
            return reason;
        }

        string file = Path.Combine(obs.Paths.PersistDirectory, RefreezeLoopRecord.FileName);
        if (obs.Slot is VhdxSlot.ChildA or VhdxSlot.ChildB)
        {
            if (_host.FileExists(file))
            {
                _host.DeleteFile(file); // the frozen session is running: the loop, if there was one, is over
            }

            return reason;
        }

        if (reason is null || !(obs.Slot == VhdxSlot.Transition && control.Phase == VhdxPhase.Idle))
        {
            return reason;
        }

        // The transition session asks for the restart into the new frozen session. If that was already asked twice for this control state and the machine still boots the transition
        // session, restarting again changes nothing (a boot loop, seen in the lab: an older engine in the transition session left the display order wrong): stop, repair, report, and
        // restart once more only after a successful repair.
        string key = $"v{control.CurrentVersion}-{control.FrozenChild}";
        string boot = _systemInfo.GetBootInfo().BootTime.ToString("O");
        RefreezeLoopRecord record = ReadLoopRecord(file);
        if (record.Key != key)
        {
            record = new RefreezeLoopRecord { Key = key };
        }

        if (record.LastBoot == boot)
        {
            return record.Tripped ? (record.Repaired && record.RepairBoot == boot ? reason : null) : reason;
        }

        if (record.Tripped)
        {
            record.LastBoot = boot; // restarted after the repair and still here: no further restart, the critical error stays
            WriteLoopRecord(file, record, obs.Paths);
            return null;
        }

        if (record.Count < MaxRefreezeRestarts)
        {
            record.Count++;
            record.LastBoot = boot;
            WriteLoopRecord(file, record, obs.Paths);
            return reason;
        }

        IReadOnlyList<string> failures = await ConvergeAsync(await ObserveAsync(cancellationToken).ConfigureAwait(false), control, cancellationToken).ConfigureAwait(false);
        record.Tripped = true;
        record.Repaired = failures.Count == 0;
        record.LastBoot = boot;
        record.RepairBoot = boot;
        record.TrippedAt = _clock.UtcNow;
        WriteLoopRecord(file, record, obs.Paths);
        Guard.Raise(ErrorCodes.RefreezeBootLoop, EventSeverity.Critical, new Dictionary<string, object?>
        {
            ["restarts"] = record.Count,
            ["repaired"] = record.Repaired,
            ["message"] = RefreezeLoopMessage(record, failures),
        });
        return record.Repaired ? reason : null;
    }

    /// <summary>How many times the transition session may ask for the restart before the loop guard acts.</summary>
    public const int MaxRefreezeRestarts = 2;

    private static string RefreezeLoopMessage(RefreezeLoopRecord record, IReadOnlyList<string> failures) =>
        record.Repaired
            ? $"The refreeze restarted this computer {record.Count} times and it still started the transition session (the boot configuration did not point at the new frozen session). The engine repaired the boot configuration and restarts once more."
            : $"The refreeze restarted this computer {record.Count} times and it still started the transition session, and the boot configuration could not be repaired automatically ({string.Join("; ", failures)}). Automatic restarts stopped: boot the service OS (dmsfreeze vhdx boot-once service-os) or set the default boot entry to the frozen entry by hand.";

    private RefreezeLoopRecord ReadLoopRecord(string file)
    {
        try
        {
            return _host.ReadAllBytes(file) is { } bytes
                ? System.Text.Json.JsonSerializer.Deserialize<RefreezeLoopRecord>(System.Text.Encoding.UTF8.GetString(bytes)) ?? new RefreezeLoopRecord()
                : new RefreezeLoopRecord();
        }
        catch (System.Text.Json.JsonException)
        {
            return new RefreezeLoopRecord();
        }
    }

    private void WriteLoopRecord(string file, RefreezeLoopRecord record, VhdxPaths paths)
    {
        _host.EnsureDirectory(paths.PersistDirectory);
        _host.WriteAllBytes(file, System.Text.Encoding.UTF8.GetBytes(System.Text.Json.JsonSerializer.Serialize(record)));
    }

    private string? RestartReason(VhdxObservation obs, VhdxControl control)
    {
        if (obs.Slot == VhdxSlot.Transition && control.Phase == VhdxPhase.Idle)
        {
            return "refreeze: start the new frozen session";
        }



        if (obs.Slot is VhdxSlot.ChildA or VhdxSlot.ChildB && control.Phase == VhdxPhase.Idle && obs.Facts.HostLetter is { } letter)
        {
            long? freeMb = _systemInfo.GetVolumeFacts(letter).FreeBytes is { } b ? b / (1024 * 1024) : null;
            if (freeMb is { } free && free < _options.CriticalFreeMb)
            {
                return "host volume critically low: a restart discards this session";
            }
        }

        return null;
    }

    // ------------------------------------------------------------------------------------------------------------------------
    // Report
    // ------------------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// The result of the service-OS helper (<c>\DMSNative\persist\service-op-result.json</c>), or <c>null</c>. With <paramref name="markReported"/> the file is rewritten
    /// with <c>reported_at</c> (so the engine reports it once), unless it was reported already. Reading never throws.
    /// </summary>
    public async Task<(Install.ServiceOpResult? Result, bool NewlyMarked)> ReadServiceOpResultAsync(bool markReported, CancellationToken cancellationToken)
    {
        try
        {
            VhdxObservation obs = await ObserveAsync(cancellationToken, readBcd: false).ConfigureAwait(false);
            if (obs.Paths is null)
            {
                return (null, false);
            }

            string file = Path.Combine(obs.Paths.PersistDirectory, Install.ServiceOsHelper.ResultFileName);
            if (_host.ReadAllBytes(file) is not { } bytes)
            {
                return (null, false);
            }

            Install.ServiceOpResult? result = System.Text.Json.JsonSerializer.Deserialize<Install.ServiceOpResult>(System.Text.Encoding.UTF8.GetString(bytes));
            if (result is null || !markReported || result.ReportedAt is not null)
            {
                return (result, false);
            }

            result.ReportedAt = _clock.UtcNow;
            _host.WriteAllBytes(file, System.Text.Encoding.UTF8.GetBytes(System.Text.Json.JsonSerializer.Serialize(result, new System.Text.Json.JsonSerializerOptions { WriteIndented = true })));
            return (result, true);
        }
        catch (Exception ex) when (ex is System.Text.Json.JsonException or IOException or UnauthorizedAccessException)
        {
            return (null, false);
        }
    }

    public async Task<ProviderState> ReadStateAsync(IReadOnlyCollection<string> volumes, string? createMethod, CancellationToken cancellationToken)
    {
        VhdxObservation obs = await ObserveAsync(cancellationToken).ConfigureAwait(false);
        if (!obs.Facts.Readable || obs.Paths is null)
        {
            return ProviderState.Failure(VhdxIds.Id, obs.Facts.Error ?? "the host volume could not be read", "vhdx");
        }

        string system = _platform.SystemDrive.ToUpperInvariant();
        VhdxControl? control = obs.Value;
        VhdxFindings findings = Analyse(obs);
        var problems = new List<ProviderProblem>();
        var issues = new List<string>();

        bool? filterCurrent = obs.Slot switch
        {
            VhdxSlot.ChildA or VhdxSlot.ChildB or VhdxSlot.Transition => true,
            VhdxSlot.Thaw or VhdxSlot.Base or VhdxSlot.Other => false,
            _ => null,
        };

        if (obs.Slot == VhdxSlot.Other)
        {
            problems.Add(new ProviderProblem(ErrorCodes.NativeBootNotActive, "The vhdx provider is configured but Windows is not running from a VHDX in the DMSNative layout.", true));
        }
        else if (obs.Slot == VhdxSlot.Base)
        {
            problems.Add(new ProviderProblem(ErrorCodes.BaselineIntegrityFailed, "Windows is running from the baseline itself (read-write); changes are written into the baseline.", true));
        }

        bool? filterNext = null;
        if (control is not null && obs.Bcd is not null)
        {
            filterNext = findings.DefaultEntry switch
            {
                "frozen" or "transition" => true,
                "thaw" or "other" => false,
                _ => null,
            };
        }
        else if (obs.Control?.Status == VhdxControlStatus.Corrupt)
        {
            issues.Add("control is corrupt: " + string.Join("; ", obs.Control.Problems));
        }
        else if (obs.Control?.Status == VhdxControlStatus.Empty)
        {
            issues.Add("the layout has not been prepared");
        }

        if (obs.BcdError is not null)
        {
            issues.Add("the boot configuration could not be read: " + obs.BcdError);
        }

        if (findings.BcdMismatches.Count > 0)
        {
            problems.Add(new ProviderProblem(ErrorCodes.BootConfigurationTampered, "The boot configuration differs from control: " + string.Join("; ", findings.BcdMismatches), true));
        }
        else if (control?.TamperRepairedAt is { } at && _clock.UtcNow - at < _options.TamperReportWindow)
        {
            problems.Add(new ProviderProblem(ErrorCodes.BootConfigurationTampered, $"The boot configuration was changed outside the engine; repaired at {at:u} (the boot entries are consistent now; this note is kept for {_options.TamperReportWindow.TotalHours:F0} h): {control.TamperDetail}", false));
        }

        foreach (string failure in findings.IntegrityFailures)
        {
            problems.Add(new ProviderProblem(ErrorCodes.BaselineIntegrityFailed, failure, true));
        }

        if (control?.LastRotationError is { } rotationError)
        {
            problems.Add(new ProviderProblem(ErrorCodes.ChildRotationFailed, "The next frozen child is not prepared, so the next boot would not start clean: " + rotationError, true));
        }

        if (obs.Slot == VhdxSlot.Transition && ReadLoopRecord(Path.Combine(obs.Paths.PersistDirectory, RefreezeLoopRecord.FileName)) is { Tripped: true } loop)
        {
            problems.Add(new ProviderProblem(ErrorCodes.RefreezeBootLoop, RefreezeLoopMessage(loop, Array.Empty<string>()), true));
        }

        VolumeFacts? hostVolume = obs.Facts.HostLetter is null ? null : _systemInfo.GetVolumeFacts(obs.Facts.HostLetter);
        double? freeMb = hostVolume?.FreeBytes is { } freeBytes ? freeBytes / (1024.0 * 1024) : null;
        OverlayStatus spaceStatus = OverlayStatus.Unknown;
        if (freeMb is { } f)
        {
            spaceStatus = f < _options.CriticalFreeMb ? OverlayStatus.Critical : f < _options.WarningFreeMb ? OverlayStatus.Warning : OverlayStatus.Normal;
            if (spaceStatus != OverlayStatus.Normal)
            {
                bool persisting = obs.Slot is VhdxSlot.Thaw or VhdxSlot.Transition;
                problems.Add(new ProviderProblem(ErrorCodes.HostVolumeLowSpace,
                    $"The host volume has {f:F0} MB free ({(spaceStatus == OverlayStatus.Critical ? "critical" : "warning")} below {(spaceStatus == OverlayStatus.Critical ? _options.CriticalFreeMb : _options.WarningFreeMb)} MB)."
                    + (spaceStatus == OverlayStatus.Critical && persisting ? " Refreeze or discard maintenance now; an update in maintenance can fill the disk." : string.Empty),
                    spaceStatus == OverlayStatus.Critical));
                if (persisting && Guard.UpdatesPaused(obs.Paths))
                {
                    problems.Add(new ProviderProblem(ErrorCodes.MaintenanceUpdatesPaused,
                        "Windows Update was paused for 24 hours and its services stopped because the host volume is running out of space; it resumes when the space recovers or at the refreeze.", false));
                }
            }
        }

        string? runningFile = Path.GetFileName(obs.Facts.RunningDiskLocation);
        double? childUsedMb = runningFile is not null && obs.Slot is not (VhdxSlot.Other or VhdxSlot.Base)
            && _host.GetFileFact(Path.Combine(obs.Paths.Root, runningFile)) is { } childFact ? childFact.Length / (1024.0 * 1024) : null;

        IReadOnlyList<BootReadinessCheck> readiness = await EvaluateReadinessAsync(obs, cancellationToken).ConfigureAwait(false);
        BootReport boot = BuildBoot(obs, control, findings, freeMb, childUsedMb, readiness, createMethod);

        string[] watched = volumes.Append(system).Distinct(StringComparer.OrdinalIgnoreCase).ToArray();
        var volumeStates = watched.Select(v => new VolumeProviderState(v.ToUpperInvariant(),
            string.Equals(v, system, StringComparison.OrdinalIgnoreCase) ? filterCurrent : false,
            string.Equals(v, system, StringComparison.OrdinalIgnoreCase) ? filterNext : false)).ToList();

        return new ProviderState
        {
            ProviderId = VhdxIds.Id,
            Outcome = filterNext is null || obs.BcdError is not null ? ProbeOutcome.Partial : ProbeOutcome.Ok,
            Source = "vhdx",
            FilterCurrent = filterCurrent,
            FilterNext = filterNext,
            Volumes = volumeStates,
            Overlay = new OverlayProviderState
            {
                CurrentType = OverlayType.Disk,
                NextType = OverlayType.Disk,
                CurrentMaxSizeMb = freeMb is { } fm ? (int)Math.Min(int.MaxValue, fm + (childUsedMb ?? 0)) : null,
                NextMaxSizeMb = freeMb is { } fm2 ? (int)Math.Min(int.MaxValue, fm2 + (childUsedMb ?? 0)) : null,
                ConsumptionMb = childUsedMb,
                AvailableMb = freeMb,
                ReportedStatus = spaceStatus == OverlayStatus.Unknown ? null : spaceStatus,
                IgnoreSizeInRestartCheck = true,
            },
            Exclusions = new ExclusionProviderState
            {
                FilesCurrent = Array.Empty<string>(),
                FilesNext = Array.Empty<string>(),
                RegistryCurrent = Array.Empty<string>(),
                RegistryNext = Array.Empty<string>(),
                // True when the baseline cannot lose the machine account password (DisablePasswordChange = 1, set by DMS or already there): the engine's
                // domain_trust warning is then not raised for this device.
                PersistDomainSecretCurrent = DomainPasswordHandled(obs.Paths),
                PersistDomainSecretNext = DomainPasswordHandled(obs.Paths),
            },
            DurablePathsCurrent = _durablePaths,
            Problems = problems,
            Issues = issues,
            Boot = boot,
        };
    }

    /// <summary>True when the provisioning record says the baseline has <c>DisablePasswordChange = 1</c> (<see cref="ProvisionRecord.DomainPasswordChange"/> exists: DMS set it or it was already 1).</summary>
    private bool DomainPasswordHandled(VhdxPaths? paths)
    {
        if (paths is null || _host.ReadAllBytes(Path.Combine(paths.Root, "provision.json")) is not { } bytes)
        {
            return false;
        }

        try
        {
            return System.Text.Json.JsonSerializer.Deserialize<ProvisionRecord>(System.Text.Encoding.UTF8.GetString(bytes))?.DomainPasswordChange is not null;
        }
        catch (System.Text.Json.JsonException)
        {
            return false;
        }
    }

    private BootReport BuildBoot(
        VhdxObservation obs, VhdxControl? control, VhdxFindings findings, double? freeMb, double? childUsedMb, IReadOnlyList<BootReadinessCheck> readiness, string? createMethod)
    {
        var boot = new BootReport
        {
            BootedFrom = obs.Facts.Readable ? VhdxPaths.Wire(obs.Slot) : "unknown",
            Session = obs.Slot switch
            {
                VhdxSlot.ChildA or VhdxSlot.ChildB => "frozen",
                VhdxSlot.Transition => "transition",
                VhdxSlot.Thaw or VhdxSlot.Base => "thawed",
                _ => "unknown",
            },
            NextBoot = findings.NextBoot,
            NextChildReady = findings.NextChildReady,
            Phase = control?.Phase,
            ChildReused = control is { SessionChildReused: { } reused } && SameBootSession(control.SessionBootId, control.SessionBoot, ReadBootId(), _systemInfo.GetBootInfo().BootTime) && obs.Slot is VhdxSlot.ChildA or VhdxSlot.ChildB ? reused : null,
            HostFreeMb = freeMb,
            ChildUsedMb = childUsedMb,
            CreateMethod = createMethod,
            Readiness = readiness.ToList(),
        };

        boot.BootEntries.Frozen = control?.EntryFrozen;
        boot.BootEntries.Thaw = control?.EntryThaw;
        boot.BootEntries.Transition = control?.EntryTransition;
        boot.BootEntries.Default = findings.DefaultEntry;
        boot.BootEntries.Consistent = findings.BcdConsistent;
        boot.Integrity.BaselineUnchangedSinceFreeze = findings.BaselineUnchanged;
        boot.Integrity.BootConfigurationExpected = findings.BcdConsistent;

        if (control is not null)
        {
            IReadOnlyCollection<int> targets = RollbackTargets(control);
            IReadOnlyList<VhdxVersion> chain = control.Chain();
            boot.ChainDepth = chain.Count;
            boot.ConsolidationRecommended = chain.Count >= _options.ConsolidationRecommendedDepth;
            boot.Rotation.LastAt = control.LastRotationAt;
            boot.Rotation.DurationMs = control.LastRotationMs;
            boot.Rotation.Error = control.LastRotationError;
            foreach (VhdxVersion v in control.Versions.OrderByDescending(v => v.N))
            {
                var item = new BootBaselineReport
                {
                    Version = v.N,
                    Parent = v.Parent,
                    CreatedAt = v.CreatedAt,
                    SizeMb = v.Length is { } l ? l / (1024.0 * 1024) : null,
                    Identifier = v.Identifier,
                    Current = v.N == control.CurrentVersion,
                    RollbackTarget = targets.Contains(v.N) && obs.Paths is not null && _host.FileExists(obs.Paths.Version(v)),
                };
                boot.Baselines.Add(item);
                if (item.Current)
                {
                    boot.Baseline = item;
                }
            }
        }

        return boot;
    }
}

/// <summary>The provider id, kept here so the manager does not depend on the provider class.</summary>
internal static class VhdxIds
{
    public const string Id = ProviderCatalog.Vhdx;
}
