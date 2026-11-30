using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers.Native;

public sealed partial class NativeProtectionProvider
{
    // ------------------------------------------------------------------------------------------------------------
    // State
    // ------------------------------------------------------------------------------------------------------------

    private enum SessionKnowledge
    {
        /// <summary>The driver listed its volumes.</summary>
        Listed,

        /// <summary>The driver cannot be protecting anything (service stopped or not installed, no control device).</summary>
        NoneInForce,

        Unknown,
    }

    /// <summary>The next-boot mode of a volume with a layout, from the driver (when it runs that layout) or from <c>control.bin</c>.</summary>
    private sealed record ControlNext(ControlState State, string Source);

    public async Task<ProviderState> ReadStateAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken)
    {
        if (!_platform.IsWindows)
        {
            return ProviderState.Failure(ProviderId, "not a Windows host", "driver");
        }

        var issues = new List<string>();
        var problems = new List<ProviderProblem>();

        // ---- Current session: the control device ----
        SessionKnowledge session = SessionKnowledge.Unknown;
        IReadOnlyList<NativeVolumeStatus> driverVolumes = Array.Empty<NativeVolumeStatus>();
        bool listComplete = false;
        NativeDriverReply<NativeDriverStatus> status = await _client.GetStatusAsync(cancellationToken).ConfigureAwait(false);
        switch (status.Device)
        {
            case NativeControlDevice.Open when status.Value is { } driver:
                RememberCapabilities(driver);
                if (!ProtocolAccepted(driver))
                {
                    issues.Add($"the loaded driver speaks protocol {driver.ProtocolVersion}; the current session cannot be read");
                    break;
                }

                NativeDriverReply<IReadOnlyList<NativeVolumeStatus>> list = await _client.GetVolumesAsync(cancellationToken).ConfigureAwait(false);
                if (list.Device == NativeControlDevice.Open && list.Value is { } entries)
                {
                    session = SessionKnowledge.Listed;
                    driverVolumes = entries;
                    listComplete = entries.Count < NativeDriverProtocol.MaxVolumes;
                }
                else
                {
                    issues.Add("the driver's volume list could not be read: " + (list.Error ?? ControlDeviceName(list.Device)));
                }

                break;

            case NativeControlDevice.Absent:
                NativeServiceState service = _client.QueryServiceState();
                if (service is NativeServiceState.Stopped or NativeServiceState.NotInstalled)
                {
                    session = SessionKnowledge.NoneInForce;
                }
                else
                {
                    issues.Add($"the control device does not exist but the driver service is {ServiceStateName(service)}: the current session cannot be confirmed");
                }

                break;

            default:
                issues.Add("the driver's control device could not be read: " + (status.Error ?? ControlDeviceName(status.Device)));
                break;
        }

        // ---- Next session: the legacy values and the layouts the driver reads when a volume starts ----
        var configured = new Dictionary<string, int>(StringComparer.OrdinalIgnoreCase);
        foreach (string name in _registry.GetValueNames(VolumesKey))
        {
            if (_registry.GetDword(VolumesKey, name) is { } mb)
            {
                configured[name] = mb;
            }
        }

        Dictionary<string, LayoutInfo> layouts = ReadLayouts(problems);

        bool? nextAnyActive = false;
        var activeNext = new List<string>();
        foreach (string id in configured.Where(c => c.Value > 0).Select(c => c.Key))
        {
            bool? attached = FilterAttached(id);
            if (attached == true)
            {
                activeNext.Add(id);
            }
            else if (attached is null)
            {
                nextAnyActive = null;
            }
        }

        // ---- Volumes ----
        var states = new List<VolumeProviderState>();
        var layoutNextFrozen = new List<string>();
        var requested = volumes.Select(v => v.ToUpperInvariant()).Distinct().ToList();
        bool? filterCurrent = session switch
        {
            SessionKnowledge.Listed => driverVolumes.Any(v => v.State == (uint)NativeVolumeState.Protected),
            SessionKnowledge.NoneInForce => false,
            _ => null,
        };

        bool? legacyFilterNext = activeNext.Count > 0 ? true : nextAnyActive;
        bool? layoutNextUnknown = false;
        foreach (string volume in requested)
        {
            states.Add(BuildVolumeState(
                volume, session, driverVolumes, listComplete, filterCurrent, legacyFilterNext, configured, activeNext, layouts, issues, layoutNextFrozen, ref layoutNextUnknown));
        }

        bool? filterNext = activeNext.Count > 0 || layoutNextFrozen.Count > 0 ? true : (legacyFilterNext is null || layoutNextUnknown is null ? null : false);

        // ---- Overlay ----
        OverlayProviderState overlay = BuildOverlay(session, driverVolumes, filterCurrent, configured, activeNext, layouts, layoutNextFrozen);

        // ---- Persistent area, state space ----
        var spaces = new List<PersistentSpaceStatusEntry>();
        foreach (LayoutInfo layout in layouts.Values.Where(l => l.Volume is not null))
        {
            problems.AddRange(LayoutProblems(layout));
            spaces.AddRange(PersistentSpaceEntries(layout));
        }

        if (_stateSpaceInfo is { IsUnavailable: true } unavailable)
        {
            problems.Add(new ProviderProblem(ErrorCodes.StateSpaceUnavailable,
                "The state space could not be attached, so the engine's and the agent's state directories lead nowhere and every change is refused: " + unavailable.Detail, true));
        }

        problems.AddRange(DriverUpdateProblems(driverVolumes));

        bool partial = session == SessionKnowledge.Unknown || filterNext is null || states.Any(s => s.ProtectedCurrent is null || s.ProtectedNext is null);
        return new ProviderState
        {
            ProviderId = ProviderId,
            Outcome = partial ? ProbeOutcome.Partial : ProbeOutcome.Ok,
            Source = "driver",
            FilterCurrent = filterCurrent,
            FilterNext = filterNext,
            Volumes = states,
            Overlay = overlay,
            // No file or registry exclusions exist for this provider: the confirmed answer is "none", never "unknown".
            Exclusions = new ExclusionProviderState
            {
                FilesCurrent = Array.Empty<string>(),
                FilesNext = Array.Empty<string>(),
                RegistryCurrent = Array.Empty<string>(),
                RegistryNext = Array.Empty<string>(),
                PersistDomainSecretCurrent = false,
                PersistDomainSecretNext = false,
            },
            Servicing = null,
            RestartRequired = DriverUpdateAwaitsRestart() ? true : null,
            Issues = issues,
            PersistentSpaces = spaces,
            DurablePathsCurrent = _stateSpace is not null && _stateSpaceInfo is { Status: StateSpaceInfo.Attached } ? _stateSpace.DurablePaths() : Array.Empty<string>(),
            Problems = problems,
        };
    }

    // ------------------------------------------------------------------------------------------------------------
    // Layouts
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>A published layout of one volume device, the volume it belongs to (when it could be resolved) and the last verification.</summary>
    private sealed record LayoutInfo(string InstanceId, string? Volume, NativeLayout? Layout, string? ParseError, LayoutVerification? Verification);

    private Dictionary<string, LayoutInfo> ReadLayouts(List<ProviderProblem> problems)
    {
        var result = new Dictionary<string, LayoutInfo>(StringComparer.OrdinalIgnoreCase);
        if (_provisioner is null)
        {
            return result;
        }

        IReadOnlyList<string> names = _registry.GetValueNames(PersistentAreaProvisioner.LayoutKey);
        if (names.Count == 0)
        {
            return result;
        }

        Dictionary<string, string> letters = LetterMap();
        foreach (string id in names.Where(n => n.Length > 0))
        {
            letters.TryGetValue(id, out string? volume);
            byte[]? blob = _provisioner.ReadBlob(id);
            NativeLayout? layout = null;
            string? error = blob is null ? "the layout value is not binary" : null;
            if (blob is not null && !NativeLayout.TryParse(blob, out layout, out error))
            {
                layout = null;
            }

            LayoutVerification? verification = null;
            if (volume is not null)
            {
                lock (_verifications)
                {
                    _verifications.TryGetValue(id, out verification);
                }

                if (verification is null)
                {
                    verification = _provisioner.Verify(volume, id);
                    lock (_verifications)
                    {
                        _verifications[id] = verification;
                    }
                }
            }

            result[id] = new LayoutInfo(id, volume, layout, error, verification);
        }

        return result;
    }

    /// <summary>Instance id to drive letter, for the fixed volumes that are present.</summary>
    private Dictionary<string, string> LetterMap()
    {
        var map = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        if (_persistence is null)
        {
            return map;
        }

        foreach (string letter in _persistence.Files.ListFixedVolumes())
        {
            if (_devices.ResolveInstanceId(letter).InstanceId is { } id)
            {
                map[id] = letter;
            }
        }

        return map;
    }

    private static IEnumerable<ProviderProblem> LayoutProblems(LayoutInfo layout)
    {
        if (layout.Verification is { State: LayoutVerificationState.Moved } moved)
        {
            yield return new ProviderProblem(ErrorCodes.LayoutMoved,
                $"The persistent area of {layout.Volume} is not where its layout says ({moved.Message}). {layout.Volume} must not be frozen until the layout is rebuilt in a thawed session "
                + "(apply the configuration again while the volume is thawed).", true);
        }
    }

    /// <summary>The control block next mode of a volume with a layout: the driver's answer when it runs that layout, else the file.</summary>
    private ControlNext? ReadControlNext(string? volume, NativeVolumeStatus? driverEntry)
    {
        if (driverEntry is { HasControlBlock: true } && driverEntry.NextMode is >= 1 and <= 3)
        {
            return new ControlNext(new ControlState(driverEntry.NextMode, driverEntry.ThawRestartsRemaining, driverEntry.Generation, 0), "driver");
        }

        if (volume is null || _persistence is null)
        {
            return null;
        }

        try
        {
            string path = PersistentAreaPaths.Control(volume);
            if (!_persistence.Files.FileExists(path))
            {
                return null;
            }

            byte[] region = _persistence.Files.ReadAt(path, 0, ControlBlock.RegionSize);
            var read = ControlBlock.Read(region);
            return new ControlNext(read?.State ?? ControlState.FailSafe, "control_file");
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return null;
        }
    }

    private static string? ModeName(uint mode) => mode switch
    {
        1 => "frozen",
        2 => "thawed",
        3 => "thawed_restarts",
        _ => null,
    };

    private static string? ControlStatusName(uint status) => status switch
    {
        0 => "ok",
        1 => "fail_safe_default",
        2 => "read_error",
        3 => "no_layout",
        _ => null,
    };

    // ------------------------------------------------------------------------------------------------------------
    // Volumes
    // ------------------------------------------------------------------------------------------------------------

    private VolumeProviderState BuildVolumeState(
        string volume,
        SessionKnowledge session,
        IReadOnlyList<NativeVolumeStatus> driverVolumes,
        bool listComplete,
        bool? filterCurrent,
        bool? legacyFilterNext,
        IReadOnlyDictionary<string, int> configured,
        IReadOnlyList<string> activeNext,
        IReadOnlyDictionary<string, LayoutInfo> layouts,
        List<string> issues,
        List<string> layoutNextFrozen,
        ref bool? layoutNextUnknown)
    {
        // When nothing is protected in a session, no volume is, and the volume's device id is not needed to say so. The id is resolved
        // lazily; a failure only matters (is reported as an issue) when a verdict depends on it.
        string? instanceId = null;
        bool resolved = false;

        string? Resolve(bool needed)
        {
            if (!resolved)
            {
                resolved = true;
                VolumeDeviceResolution resolution = _devices.ResolveInstanceId(volume);
                instanceId = resolution.InstanceId;
                if (instanceId is null && needed)
                {
                    issues.Add($"{volume}: the volume device could not be resolved ({resolution.Error})");
                }
            }

            return instanceId;
        }

        NativeVolumeStatus? driverEntry = null;
        bool? protectedCurrent;
        if (session == SessionKnowledge.Listed)
        {
            string? id = Resolve(needed: filterCurrent != false);
            driverEntry = id is null ? null : driverVolumes.FirstOrDefault(v => string.Equals(v.InstanceId, id, StringComparison.OrdinalIgnoreCase));
            protectedCurrent = filterCurrent == false ? false
                : id is null ? null
                : driverEntry is not null ? driverEntry.State == (uint)NativeVolumeState.Protected
                : listComplete ? false : null;
        }
        else
        {
            protectedCurrent = filterCurrent == false ? false : null;
        }

        // The layouts exist only for volumes the engine provisioned; a volume with one gets its next session from the control block.
        LayoutInfo? layout = null;
        if (layouts.Count > 0)
        {
            string? id = Resolve(needed: false);
            if (id is not null)
            {
                layouts.TryGetValue(id, out layout);
            }
        }

        bool? protectedNext;
        ControlNext? control = null;
        if (layout is not null)
        {
            string id = layout.InstanceId;
            control = layout.Layout is null ? null : ReadControlNext(volume, driverEntry);
            bool? attached = FilterAttached(id);
            if (layout.Layout is null)
            {
                protectedNext = false; // the driver ignores a layout that does not validate: the volume passes through
                issues.Add($"{volume}: the published layout is not valid ({layout.ParseError}); the driver ignores it");
            }
            else if (attached == false)
            {
                protectedNext = false;
            }
            else if (control is null)
            {
                protectedNext = null;
            }
            else if (control.State.Mode != ControlState.ModeFrozen)
            {
                protectedNext = false;
            }
            else
            {
                protectedNext = attached;
            }

            if (protectedNext == true)
            {
                layoutNextFrozen.Add(id);
            }
            else if (protectedNext is null)
            {
                layoutNextUnknown = null;
            }
        }
        else if (legacyFilterNext == false)
        {
            protectedNext = false;
        }
        else
        {
            string? id = Resolve(needed: true);
            if (id is null)
            {
                protectedNext = null;
            }
            else if (activeNext.Contains(id, StringComparer.OrdinalIgnoreCase))
            {
                protectedNext = true;
            }
            else if (configured.FirstOrDefault(c => string.Equals(c.Key, id, StringComparison.OrdinalIgnoreCase)) is { Key: not null, Value: > 0 })
            {
                // A value exists but the filter is not (or cannot be confirmed to be) in this device's UpperFilters.
                protectedNext = FilterAttached(id) == false ? false : null;
            }
            else
            {
                protectedNext = false; // no value for this volume
            }
        }

        DriverVolumeDetail? detail = null;
        if (driverEntry is not null)
        {
            detail = new DriverVolumeDetail
            {
                InstanceId = driverEntry.InstanceId,
                DriverState = driverEntry.State switch
                {
                    (uint)NativeVolumeState.Protected => "protected",
                    (uint)NativeVolumeState.ProtectionFailed => "protection_failed",
                    _ => "pass_through",
                },
                OverlayMaxMb = ToMb(driverEntry.OverlayMaxBytes),
                OverlayUsedMb = ToMb(driverEntry.OverlayUsedBytes),
                OverlayStatus = driverEntry.State == (uint)NativeVolumeState.Protected ? OverlayStatusName(LevelToStatus(driverEntry.Level)) : "unknown",
                WritesRedirected = ClampToLong(driverEntry.WritesRedirected),
                WritesFailed = ClampToLong(driverEntry.WritesFailed),
                ReadsServed = ClampToLong(driverEntry.ReadsServed),
                LastError = driverEntry.LastError != 0 ? $"0x{unchecked((uint)driverEntry.LastError):X8}" : null,
            };

            if (driverEntry.Protocol3)
            {
                detail = detail with
                {
                    IsSystem = driverEntry.IsSystemVolume,
                    OverlayType = driverEntry.OverlayType switch { 1 => "ram", 2 => "disk", _ => null },
                    SessionMode = driverEntry.SessionMode == 0 ? null : ModeName(driverEntry.SessionMode),
                    NextMode = ModeName(driverEntry.NextMode),
                    ThawRestartsRemaining = driverEntry.NextMode == ControlState.ModeThawedRestarts ? (int)driverEntry.ThawRestartsRemaining : 0,
                    ControlStatus = ControlStatusName(driverEntry.ControlStatus),
                    OverlayEncrypted = driverEntry.OverlayEncrypted,
                    PassThroughMb = ToMb(driverEntry.PassThroughBytes),
                    LayoutValid = driverEntry.LayoutInvalid ? false : driverEntry.LayoutPresent ? true : layout?.Layout is null ? null : (bool?)null,
                };
            }
        }
        else if (instanceId is not null)
        {
            detail = new DriverVolumeDetail
            {
                InstanceId = instanceId,
                DriverState = session == SessionKnowledge.Listed && listComplete ? "not_attached" : null,
            };
        }

        // The control block read from the file stands in for the driver's answer when the driver does not (yet) run the layout of this volume.
        if (layout is not null && instanceId is not null && detail is not null && detail.NextMode is null && control is not null)
        {
            detail = detail with
            {
                NextMode = control.State.ModeName,
                ThawRestartsRemaining = control.State.ThawRestartsRemaining == 0 && control.State.Mode != ControlState.ModeThawedRestarts ? 0 : (int)control.State.ThawRestartsRemaining,
                LayoutValid = layout.Layout is not null && layout.Verification?.State != LayoutVerificationState.Moved ? true : false,
                IsSystem = layout.Layout?.IsSystemVolume,
                OverlayType = layout.Layout is null ? null : layout.Layout.IsDiskOverlay ? "disk" : "ram",
            };
        }

        return new VolumeProviderState(volume, protectedCurrent, protectedNext) { Driver = detail };
    }

    /// <summary>Whether the filter is in the device's <c>UpperFilters</c>: <c>null</c> when that cannot be read.</summary>
    private bool? FilterAttached(string instanceId)
    {
        IReadOnlyList<string>? filters = _devices.GetUpperFilters(instanceId);
        return filters?.Contains(FilterName, StringComparer.OrdinalIgnoreCase);
    }

    // ------------------------------------------------------------------------------------------------------------
    // Overlay
    // ------------------------------------------------------------------------------------------------------------

    private OverlayProviderState BuildOverlay(
        SessionKnowledge session,
        IReadOnlyList<NativeVolumeStatus> driverVolumes,
        bool? filterCurrent,
        IReadOnlyDictionary<string, int> configured,
        IReadOnlyList<string> activeNext,
        IReadOnlyDictionary<string, LayoutInfo> layouts,
        IReadOnlyList<string> layoutNextFrozen)
    {
        int? budget = ReadSetting(BudgetValue);
        int? warning = ReadSetting(WarningValue);
        int? critical = ReadSetting(CriticalValue);

        int? currentMax = null;
        double? used = null;
        double? available = null;
        OverlayStatus? reported = null;
        OverlayType? currentType = null;

        if (session == SessionKnowledge.Listed)
        {
            var protectedVolumes = driverVolumes.Where(v => v.State == (uint)NativeVolumeState.Protected).ToList();
            currentType = protectedVolumes.Any(v => v.Protocol3 && v.OverlayType == NativeLayout.OverlayDisk) ? OverlayType.Disk : OverlayType.Ram;
            ulong max = 0;
            ulong usedBytes = 0;
            foreach (NativeVolumeStatus v in protectedVolumes)
            {
                max += v.OverlayMaxBytes;
                usedBytes += v.OverlayUsedBytes;
            }

            currentMax = (int)Math.Min(int.MaxValue, (long)Math.Round(max / (double)Mib));
            used = ToMb(usedBytes);
            available = Math.Max(0, ToMb(max) - ToMb(usedBytes));
            reported = protectedVolumes.Count == 0
                ? OverlayStatus.Unknown
                : protectedVolumes.Select(v => LevelToStatus(v.Level)).OrderBy(Severity).Last();
        }
        else if (session == SessionKnowledge.NoneInForce)
        {
            currentType = OverlayType.Ram;
            currentMax = 0;
            used = 0;
        }

        // Next session: the sum of the per volume values (legacy and layouts) when volumes are protected next, otherwise the configured budget.
        var frozenLayouts = layoutNextFrozen.Select(id => layouts[id].Layout).Where(l => l is not null).Select(l => l!).ToList();
        int nextVolumes = activeNext.Count + frozenLayouts.Count;
        int? nextMax = nextVolumes > 0
            ? activeNext.Sum(id => configured.First(c => string.Equals(c.Key, id, StringComparison.OrdinalIgnoreCase)).Value) + frozenLayouts.Sum(l => (int)l.OverlayMb)
            : budget;

        OverlayType nextType = frozenLayouts.Count > 0
            ? (frozenLayouts.Any(l => l.IsDiskOverlay) ? OverlayType.Disk : OverlayType.Ram)
            : ConfiguredOverlayType() ?? OverlayType.Ram;

        return new OverlayProviderState
        {
            CurrentType = currentType,
            NextType = nextType,
            CurrentMaxSizeMb = currentMax,
            NextMaxSizeMb = nextMax,
            ConsumptionMb = used,
            AvailableMb = available,
            WarningThresholdMb = warning,
            CriticalThresholdMb = critical,
            ReportedStatus = reported,
            IgnoreSizeInRestartCheck = filterCurrent == false && nextVolumes == 0,
        };
    }

    private static double ToMb(ulong bytes) => Math.Round(bytes / (double)Mib, 2);

    private static long ClampToLong(ulong value) => value > long.MaxValue ? long.MaxValue : (long)value;

    private static OverlayStatus LevelToStatus(uint level) => level switch
    {
        (uint)NativeOverlayLevel.Normal => OverlayStatus.Normal,
        (uint)NativeOverlayLevel.Warning => OverlayStatus.Warning,
        (uint)NativeOverlayLevel.Critical => OverlayStatus.Critical,
        (uint)NativeOverlayLevel.Exhausted => OverlayStatus.Exhausted,
        _ => OverlayStatus.Unknown,
    };

    private static int Severity(OverlayStatus status) => status switch
    {
        OverlayStatus.Normal => 0,
        OverlayStatus.Warning => 1,
        OverlayStatus.Critical => 2,
        OverlayStatus.Exhausted => 3,
        _ => -1,
    };

    private static string OverlayStatusName(OverlayStatus status) => status.ToString().ToLowerInvariant();

    // ------------------------------------------------------------------------------------------------------------
    // Persistent spaces and the state space (report persistent_spaces[])
    // ------------------------------------------------------------------------------------------------------------

    private IEnumerable<PersistentSpaceStatusEntry> PersistentSpaceEntries(LayoutInfo layout)
    {
        if (_persistence is null || _provisioner is null || layout.Volume is not { } volume)
        {
            yield break;
        }

        if (layout.Layout?.Extents.Any(e => e.Kind == LayoutExtentKind.StateSpace) == true)
        {
            string path = PersistentAreaPaths.State(volume);
            string statusName = _stateSpaceInfo?.Status switch
            {
                StateSpaceInfo.Attached => "attached",
                StateSpaceInfo.Unavailable => _persistence.Files.FileExists(path) ? "detached" : "missing",
                _ => _persistence.Files.FileExists(path) ? SpaceStatus(path, null, null) : "missing",
            };
            yield return new PersistentSpaceStatusEntry("state", "state", volume, "DMS state", PersistentAreaPaths.StateSpaceBytes / (double)Mib, null, true, statusName);
        }

        foreach (PersistentSpaceDefinition space in _provisioner.ReadManifest(volume).Spaces)
        {
            string path = PersistentAreaPaths.Space(volume, space.Id);
            string statusName = _persistence.Files.FileExists(path) ? SpaceStatus(path, space.DriveLetter, space.Hidden) : "missing";
            yield return new PersistentSpaceStatusEntry(space.Id, "user", volume, space.Label, space.SizeMb, space.Hidden ? null : space.DriveLetter, space.Hidden, statusName);
        }
    }

    /// <summary><c>attached</c> when the disk is attached (and its letter, when it has one, is present), <c>detached</c> when it is not, <c>error</c> otherwise.</summary>
    private string SpaceStatus(string path, string? letter, bool? hidden)
    {
        VirtualDiskStatus disk = _persistence!.Disks.Query(path);
        if (disk.State == VirtualDiskAttachState.NotAttached)
        {
            return "detached";
        }

        if (disk.State == VirtualDiskAttachState.Unknown)
        {
            return "error";
        }

        if (letter is { Length: > 0 } && hidden != true && !_persistence.Directories.DirectoryExists(letter.TrimEnd('\\') + "\\"))
        {
            return "error";
        }

        return "attached";
    }
}
