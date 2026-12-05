using System.Diagnostics;
using System.Text.Json;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers.Native;

public sealed partial class NativeProtectionProvider
{
    // ------------------------------------------------------------------------------------------------------------
    // Capabilities of the driver
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>Remembers what the control device said (in memory only: the read-only probe uses this class too and never writes).</summary>
    private void RememberCapabilities(NativeDriverStatus status)
    {
        _caps = new DriverCaps(status.ProtocolVersion, status.Capabilities, "control_device");
        _runningDriverVersion = string.IsNullOrWhiteSpace(status.DriverVersion) ? _runningDriverVersion : status.DriverVersion;
    }

    /// <summary>Keeps the last capabilities seen in the registry, because the control device does not exist before a volume is filtered. Engine paths only.</summary>
    private void PersistCapabilities(DriverCaps caps)
    {
        try
        {
            if (_registry.GetDword(EngineSettingsKey, DriverProtocolValue) != (int)caps.Protocol)
            {
                _registry.SetValue(EngineSettingsKey, DriverProtocolValue, (int)caps.Protocol, RegistryValueType.DWord);
            }

            if (_registry.GetDword(EngineSettingsKey, DriverCapabilitiesValue) != unchecked((int)caps.Mask))
            {
                _registry.SetValue(EngineSettingsKey, DriverCapabilitiesValue, unchecked((int)caps.Mask), RegistryValueType.DWord);
            }
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException or IOException)
        {
            // Not being able to cache is not an error; the next read of the control device does it again.
        }
    }

    private DriverCaps? CachedCaps()
    {
        if (_caps is not null)
        {
            return _caps;
        }

        int? protocol = _registry.GetDword(EngineSettingsKey, DriverProtocolValue);
        int? mask = _registry.GetDword(EngineSettingsKey, DriverCapabilitiesValue);
        return protocol is { } p && mask is { } m ? new DriverCaps((uint)p, unchecked((uint)m), "cached") : null;
    }

    /// <summary>The capabilities now: the control device when it exists, else what was cached from the last time it did (or recorded at install).</summary>
    private async Task<DriverCaps?> GetCapsAsync(CancellationToken cancellationToken)
    {
        NativeDriverReply<NativeDriverStatus> reply = await _client.GetStatusAsync(cancellationToken).ConfigureAwait(false);
        if (reply is { Device: NativeControlDevice.Open, Value: { } status })
        {
            RememberCapabilities(status);
            PersistCapabilities(_caps!);
            PersistInstalledDriverVersion();
            return _caps;
        }

        return CachedCaps();
    }

    /// <summary>A refusal with <c>details.reason = driver_lacks_capability</c> unless the driver is known to have every capability in <paramref name="required"/>.</summary>
    private async Task<ProviderOpResult?> RequireCapabilitiesAsync(uint required, string what, string? volume, CancellationToken cancellationToken)
    {
        DriverCaps? caps = await GetCapsAsync(cancellationToken).ConfigureAwait(false);
        if (caps is not null && caps.Has(required))
        {
            return null;
        }

        string[] needed = CapabilityNames(required);
        string[] have = caps is null ? [] : CapabilityNames(caps.Mask);
        string why = caps is null
            ? "the driver has not reported its capabilities (its control device exists only while a volume is filtered, and none was seen yet)"
            : caps.Protocol < NativeDriverProtocol.ProtocolVersion
                ? $"the driver speaks protocol {caps.Protocol} (protocol {NativeDriverProtocol.ProtocolVersion} is needed)"
                : $"the driver reports {(have.Length == 0 ? "no capabilities" : string.Join(", ", have))}";
        return Refuse("driver_lacks_capability",
            $"{what} needs the driver capabilities {string.Join(", ", needed)}, but {why}.",
            new Dictionary<string, object?>
            {
                ["volume"] = volume,
                ["required"] = needed,
                ["capabilities"] = have,
                ["protocol_version"] = caps is null ? null : (int)caps.Protocol,
                ["capabilities_known"] = caps is not null,
            });
    }

    private bool? ReadBootStart()
    {
        if (!_registry.KeyExists(DriverServiceKey))
        {
            return null;
        }

        return _registry.GetDword(DriverServiceKey, "Start") is { } start ? start == 0 : null;
    }

    private IReadOnlyDictionary<string, object?> StateSpaceDetails()
    {
        StateSpaceInfo? info = _stateSpaceInfo;
        return new Dictionary<string, object?>
        {
            ["status"] = info?.Status ?? (_stateSpace?.ConfiguredPath is null ? StateSpaceInfo.NotConfigured : "unknown"),
            ["size_mb"] = info?.SizeMb ?? (_stateSpace?.ConfiguredPath is null ? null : PersistentAreaPaths.StateSpaceBytes / (double)Mib),
        };
    }

    /// <summary>Adds what protocol 3 reports: <c>system_volume_supported</c>, <c>overlay_types</c> and the readiness of the system volume.</summary>
    private async Task AddProtocol3DetailsAsync(Dictionary<string, object?> details, CancellationToken cancellationToken)
    {
        DriverCaps? caps = CachedCaps();
        bool layout = caps is not null && caps.Has(NativeDriverProtocol.CapsForLayout);
        bool systemVolume = caps is not null && caps.Has(NativeDriverProtocol.CapSystemVolume | NativeDriverProtocol.CapsForLayout);
        bool disk = caps is not null && caps.Has(NativeDriverProtocol.CapDiskOverlay);
        details["system_volume_supported"] = systemVolume;
        details["overlay_types"] = disk ? new[] { "ram", "disk" } : new[] { "ram" };
        details["persistent_spaces_supported"] = layout;
        AddDriverUpdateDetails(details);
        if (systemVolume && _preparer is not null)
        {
            SystemVolumeReadiness readiness = await ReadReadinessAsync(_platform.SystemDrive, fresh: false, cancellationToken).ConfigureAwait(false);
            details["system_volume_readiness"] = readiness.ToReport();
            details["system_volume_ready"] = readiness.IsReady;
        }
    }

    private async Task<SystemVolumeReadiness> ReadReadinessAsync(string volume, bool fresh, CancellationToken cancellationToken)
    {
        if (!fresh && _readinessCache is { } cached && Stopwatch.GetElapsedTime(cached.At).TotalSeconds < 20)
        {
            return cached.Value;
        }

        SystemVolumeReadiness value = await _preparer!.ReadReadinessAsync(volume, cancellationToken).ConfigureAwait(false);
        _readinessCache = (value, Stopwatch.GetTimestamp());
        return value;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Settings of the overlay
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>The overlay type the engine was told to use (<c>ram</c> or <c>disk</c>); <c>null</c> when it never was.</summary>
    private OverlayType? ConfiguredOverlayType() => _registry.GetString(EngineSettingsKey, OverlayTypeValue) switch
    {
        "disk" => OverlayType.Disk,
        "ram" => OverlayType.Ram,
        _ => null,
    };

    /// <summary>The overlay of a volume with a layout: type (default <c>disk</c> for the system volume, <c>ram</c> otherwise) and size.</summary>
    private (uint Type, int Mb) EffectiveOverlay(bool isSystem, int sharers)
    {
        OverlayType? configured = ConfiguredOverlayType();
        bool disk = configured == OverlayType.Disk || (configured is null && isSystem);
        int? budget = ReadSetting(BudgetValue) is > 0 and { } stored ? stored : null;
        sharers = Math.Max(1, sharers);
        return disk
            ? (NativeLayout.OverlayDisk, Math.Clamp((budget ?? PersistentAreaPaths.DefaultSystemOverlayMb) / sharers, MinDiskOverlayMb, MaxDiskOverlayMb))
            : (NativeLayout.OverlayRam, Math.Clamp((budget ?? DefaultBudgetMb) / sharers, MinVolumeOverlayMb, MaxVolumeOverlayMb));
    }

    // ------------------------------------------------------------------------------------------------------------
    // Planning and validation
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>One volume to protect: where it lives and whether it is run from a layout (control block) or the legacy value (RAM overlay).</summary>
    private sealed record VolumePlan(string Letter, string Id, bool IsSystem, bool UsesLayout, bool HasLayout);

    private HashSet<string> LayoutIds() =>
        new(_registry.GetValueNames(PersistentAreaProvisioner.LayoutKey).Where(n => n.Length > 0), StringComparer.OrdinalIgnoreCase);

    /// <inheritdoc />
    public async Task<ProviderOpResult> PreflightProtectionAsync(IReadOnlyCollection<string> protectVolumes, CancellationToken cancellationToken)
    {
        (ProviderOpResult? failure, _) = await PlanAsync(protectVolumes, cancellationToken).ConfigureAwait(false);
        return failure ?? ProviderOpResult.Ok();
    }

    /// <summary>
    /// Resolves the volumes and refuses what cannot be protected, before anything is changed: a volume with a paging file or crash dump target
    /// (secondary volumes), a driver without the capability the volume needs, a layout whose files moved.
    /// </summary>
    private async Task<(ProviderOpResult? Failure, List<VolumePlan> Plans)> PlanAsync(IEnumerable<string> letters, CancellationToken cancellationToken)
    {
        var plans = new List<VolumePlan>();
        HashSet<string> layoutIds = LayoutIds();
        OverlayType? configuredType = ConfiguredOverlayType();
        foreach (string letter in letters.Select(l => l.ToUpperInvariant()).Distinct())
        {
            bool isSystem = string.Equals(letter, _platform.SystemDrive, StringComparison.OrdinalIgnoreCase);
            VolumeDeviceResolution resolution = _devices.ResolveInstanceId(letter);
            if (resolution.InstanceId is null)
            {
                return (InvalidVolume(letter, "volume_not_found", $"The volume {letter} could not be resolved to a volume device: {resolution.Error}."), plans);
            }

            string id = resolution.InstanceId;
            bool hasLayout = layoutIds.Contains(id);
            bool usesLayout = isSystem || hasLayout || configuredType == OverlayType.Disk;

            if (usesLayout)
            {
                uint required = NativeDriverProtocol.CapsForLayout
                    | (isSystem ? NativeDriverProtocol.CapSystemVolume : 0)
                    | (EffectiveOverlay(isSystem, 1).Type == NativeLayout.OverlayDisk ? NativeDriverProtocol.CapDiskOverlay | NativeDriverProtocol.CapOverlayEncryption : 0);
                string what = isSystem ? $"Protecting the system volume {letter}" : $"Protecting {letter} with a persistent area or a disk overlay";
                ProviderOpResult? lacking = await RequireCapabilitiesAsync(required, what, letter, cancellationToken).ConfigureAwait(false);
                if (lacking is not null)
                {
                    return (lacking, plans);
                }

                if (_provisioner is null)
                {
                    return (Refuse("driver_lacks_capability", "This engine build has no persistent area support configured.", new Dictionary<string, object?> { ["volume"] = letter }), plans);
                }

                // A layout whose files moved is rebuilt by the provisioning below while the volume is thawed. While the volume is frozen it cannot be
                // rebuilt (the registry change would be reverted), so a freeze request is refused until a thawed session has done it.
                if (hasLayout && VerificationOf(letter, id) is { State: LayoutVerificationState.Moved } moved
                    && await InUseAsync(id, cancellationToken).ConfigureAwait(false))
                {
                    return (Refuse("layout_moved",
                        $"The persistent area of {letter} is not where its layout says ({moved.Message}), and {letter} is frozen in this session. "
                        + "The layout is rebuilt when the configuration is applied while the volume is thawed.",
                        new Dictionary<string, object?> { ["volume"] = letter }), plans);
                }
            }

            if (!isSystem)
            {
                string? paging = FindPagingOrDumpEvidence(letter);
                if (paging is not null)
                {
                    return (InvalidVolume(letter, "paging_or_dump_on_volume",
                        $"The volume {letter} holds a paging file, hibernation file or crash dump target ({paging}) and cannot be protected."), plans);
                }
            }

            plans.Add(new VolumePlan(letter, id, isSystem, usesLayout, hasLayout));
        }

        return (null, plans);
    }

    private LayoutVerification? VerificationOf(string letter, string id)
    {
        if (_provisioner is null)
        {
            return null;
        }

        lock (_verifications)
        {
            if (_verifications.TryGetValue(id, out LayoutVerification? known))
            {
                return known;
            }
        }

        LayoutVerification fresh = _provisioner.Verify(letter, id);
        lock (_verifications)
        {
            _verifications[id] = fresh;
        }

        return fresh;
    }

    private void SetVerification(string id, LayoutVerification verification)
    {
        lock (_verifications)
        {
            _verifications[id] = verification;
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Configuration (next session only)
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>The control block state a request means for a volume: frozen, or the thawed variant of the engine's mode (restarts, maintenance, locked, audit, emergency).</summary>
    private static ControlState ControlFor(NextSessionRequest request, bool protect)
    {
        if (protect)
        {
            return new ControlState(ControlState.ModeFrozen, 0, 0, 0);
        }

        return request.Mode switch
        {
            RequestedMode.ThawedRestarts when request.ThawRestarts is >= 1 and <= 50 => new ControlState(ControlState.ModeThawedRestarts, (uint)request.ThawRestarts.Value, 0, 0),
            RequestedMode.Maintenance => new ControlState(ControlState.ModeThawed, 0, 0, ControlState.FlagMaintenance),
            RequestedMode.ThawedLocked => new ControlState(ControlState.ModeThawed, 0, 0, ControlState.FlagLocked),
            RequestedMode.AuditOnly => new ControlState(ControlState.ModeThawed, 0, 0, ControlState.FlagAuditOnly),
            RequestedMode.EmergencyRecovery => new ControlState(ControlState.ModeThawed, 0, 0, ControlState.FlagEmergency),
            _ => new ControlState(ControlState.ModeThawed, 0, 0, 0),
        };
    }

    public async Task<ProviderOpResult> ConfigureNextSessionAsync(NextSessionRequest request, CancellationToken cancellationToken)
    {
        var steps = new List<ProviderStep>();

        try
        {
            // A newer bundled driver is staged before a configuration is applied (never blocks it; never while the system volume is frozen).
            await TryUpdateDriverAsync(steps, cancellationToken).ConfigureAwait(false);

            // Filter off: the thaw. Every legacy volume value is removed (the UpperFilters entries stay: pass-through when no value exists) and
            // every volume with a layout gets a thawed control block. A thaw must always be possible.
            if (request.FilterEnabled == false)
            {
                foreach (string name in _registry.GetValueNames(VolumesKey).ToList())
                {
                    _registry.DeleteValue(VolumesKey, name);
                }

                steps.Add(new ProviderStep("remove_all_volume_values", true));
                int left = _registry.GetValueNames(VolumesKey).Count;
                if (left != 0)
                {
                    return ProviderOpResult.Fail(ErrorCodes.VerificationFailed, $"{left} volume configuration value(s) remain after removal.", steps);
                }

                ProviderOpResult? thawed = await CommitAllLayoutVolumesAsync(ControlFor(request, protect: false), steps, cancellationToken).ConfigureAwait(false);
                return thawed ?? ProviderOpResult.Ok(steps);
            }

            var protect = request.VolumeProtection.Where(p => p.Value).Select(p => p.Key.ToUpperInvariant()).Distinct().ToList();
            var unprotect = request.VolumeProtection.Where(p => !p.Value).Select(p => p.Key.ToUpperInvariant()).Distinct().ToList();

            // Everything is validated before the first change.
            (ProviderOpResult? failure, List<VolumePlan> plans) = await PlanAsync(protect, cancellationToken).ConfigureAwait(false);
            if (failure is not null)
            {
                return failure;
            }

            var removeIds = new List<string>();
            var thawLayouts = new List<(string Letter, string Id)>();
            HashSet<string> layoutIds = LayoutIds();
            foreach (string letter in unprotect)
            {
                bool isSystem = string.Equals(letter, _platform.SystemDrive, StringComparison.OrdinalIgnoreCase);
                if (isSystem && layoutIds.Count == 0)
                {
                    continue; // never protected without a layout; there is nothing to remove, and no need to resolve it
                }

                VolumeDeviceResolution resolution = _devices.ResolveInstanceId(letter);
                if (resolution.InstanceId is null)
                {
                    return InvalidVolume(letter, "volume_not_found", $"The volume {letter} could not be resolved to a device, so its protection cannot be removed: {resolution.Error}.");
                }

                if (layoutIds.Contains(resolution.InstanceId))
                {
                    thawLayouts.Add((letter, resolution.InstanceId));
                }
                else if (!isSystem)
                {
                    removeIds.Add(resolution.InstanceId);
                }
            }

            // The driver must be verifiably installed BEFORE anything is attached or written: a filter entry that names a missing driver
            // keeps the volume from starting at the next boot. Install it (pnputil) if needed, re-verify, otherwise change nothing.
            bool installed = CheckInstalled().Installed;
            if (protect.Count > 0 && !installed)
            {
                ProviderOpResult install = await EnsureFeatureInstalledAsync(cancellationToken).ConfigureAwait(false);
                (installed, string stillMissing, _) = CheckInstalled();
                if (!install.Success || !installed)
                {
                    return ProviderOpResult.Fail(ErrorCodes.ProviderUnavailable,
                        "The DMS Freeze kernel driver is not installed and could not be installed, so nothing was changed: "
                        + (install.Success ? stillMissing : install.Message),
                        install.Steps).WithDetails(new Dictionary<string, object?> { ["reason"] = "driver_not_installed" });
                }
            }

            var layoutPlans = plans.Where(p => p.UsesLayout).ToList();
            var legacyPlans = plans.Where(p => !p.UsesLayout).ToList();

            // 1. Volumes with a layout: prepare (system volume), provision the persistent area, attach the filter, then the readiness gate.
            foreach (VolumePlan plan in layoutPlans)
            {
                ProviderOpResult? prepared = await PrepareLayoutVolumeAsync(plan, protect, layoutPlans.Count, steps, cancellationToken).ConfigureAwait(false);
                if (prepared is not null)
                {
                    return prepared;
                }
            }

            // 2. Legacy volumes: append DmsFreezeFlt to that one device's UpperFilters (never class wide, never overwriting).
            foreach (VolumePlan plan in legacyPlans)
            {
                ProviderOpResult? attach = EnsureFilterAttached(plan.Letter, plan.Id, steps);
                if (attach is not null)
                {
                    return attach;
                }
            }

            // 3. Legacy values. Existing values of volumes this request does not mention stay; the shared budget is split over all protected volumes.
            foreach (string id in removeIds)
            {
                bool removed = _registry.DeleteValue(VolumesKey, id);
                steps.Add(new ProviderStep("remove_volume_value", true, removed ? id : id + " (was not configured)"));
            }

            var finalIds = _registry.GetValueNames(VolumesKey)
                .Where(n => _registry.GetDword(VolumesKey, n) is > 0)
                .Concat(legacyPlans.Select(p => p.Id))
                .Distinct(StringComparer.OrdinalIgnoreCase)
                .ToList();

            // Values are written (and so the driver's Parameters key touched) only with a verified driver. Without one, only removals happen.
            IReadOnlyDictionary<string, int> split = installed ? SplitBudget(ReadBudget(), finalIds) : new Dictionary<string, int>();
            ProviderOpResult? written = WriteSplit(split, steps);
            if (written is not null)
            {
                return written;
            }

            // 4. Control blocks: the next boot's mode of every volume with a layout.
            foreach (VolumePlan plan in layoutPlans)
            {
                ProviderOpResult? committed = await CommitControlAsync(plan.Letter, plan.Id, ControlFor(request, protect: true), steps, cancellationToken).ConfigureAwait(false);
                if (committed is not null)
                {
                    return committed;
                }
            }

            foreach ((string letter, string id) in thawLayouts)
            {
                ProviderOpResult? committed = await CommitControlAsync(letter, id, ControlFor(request, protect: false), steps, cancellationToken).ConfigureAwait(false);
                if (committed is not null)
                {
                    return committed;
                }
            }

            // 5. Read back.
            foreach (string id in removeIds)
            {
                if (_registry.GetDword(VolumesKey, id) is not null)
                {
                    return ProviderOpResult.Fail(ErrorCodes.VerificationFailed, $"The configuration value of {id} is still present after removal.", steps);
                }
            }

            foreach ((string id, int mb) in split)
            {
                if (_registry.GetDword(VolumesKey, id) != mb)
                {
                    return ProviderOpResult.Fail(ErrorCodes.VerificationFailed, $"The configuration value of {id} did not read back as {mb} MiB.", steps);
                }
            }

            _readinessCache = null;
            steps.Add(new ProviderStep("read_back", true));
            return ProviderOpResult.Ok(steps);
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException)
        {
            return ProviderOpResult.Fail(ErrorCodes.NotElevated, "The driver configuration could not be written (administrator rights are needed): " + ex.Message, steps);
        }
        catch (IOException ex)
        {
            return ProviderOpResult.Fail(ErrorCodes.InternalError, "The driver configuration could not be written: " + ex.Message, steps);
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // A volume with a layout: preparation, provisioning, readiness
    // ------------------------------------------------------------------------------------------------------------

    private async Task<NativeVolumeStatus?> DriverEntryAsync(string id, CancellationToken cancellationToken)
    {
        NativeDriverReply<IReadOnlyList<NativeVolumeStatus>> list = await _client.GetVolumesAsync(cancellationToken).ConfigureAwait(false);
        return list.Device == NativeControlDevice.Open && list.Value is { } entries
            ? entries.FirstOrDefault(v => string.Equals(v.InstanceId, id, StringComparison.OrdinalIgnoreCase))
            : null;
    }

    /// <summary>
    /// A volume is "in use" when the driver protects it in THIS session: its registry and its persistent area cannot change (a change would be
    /// reverted at the next restart while the driver keeps the extents it loaded).
    /// </summary>
    private async Task<bool> InUseAsync(string id, CancellationToken cancellationToken)
    {
        NativeVolumeStatus? entry = await DriverEntryAsync(id, cancellationToken).ConfigureAwait(false);
        return entry is not null && entry.State == (uint)NativeVolumeState.Protected;
    }

    /// <summary>True when the driver protects the system volume in this session (used before the state migration is finished at start).</summary>
    public async Task<bool> IsSystemVolumeProtectedNowAsync(CancellationToken cancellationToken)
    {
        string? id = _devices.ResolveInstanceId(_platform.SystemDrive).InstanceId;
        return id is not null && await InUseAsync(id, cancellationToken).ConfigureAwait(false);
    }

    private async Task<ProviderOpResult?> PrepareLayoutVolumeAsync(
        VolumePlan plan, IReadOnlyCollection<string> protectedVolumes, int layoutVolumes, List<ProviderStep> steps, CancellationToken cancellationToken)
    {
        bool inUse = await InUseAsync(plan.Id, cancellationToken).ConfigureAwait(false);

        // A. The system volume's settings (thawed only; a frozen system volume was prepared before it was frozen).
        if (plan.IsSystem && !inUse)
        {
            if (_preparer is null)
            {
                return Refuse("driver_lacks_capability", "The system volume cannot be prepared from this context (no process runner).", new Dictionary<string, object?> { ["volume"] = plan.Letter });
            }

            PreparationResult prepared = await _preparer.PrepareAsync(plan.Letter, protectedVolumes, cancellationToken).ConfigureAwait(false);
            steps.AddRange(prepared.Steps);
            _readinessCache = null;
            if (!prepared.Success)
            {
                return ProviderOpResult.Fail(ErrorCodes.InternalError, "The system volume could not be prepared: " + prepared.Error, steps)
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "system_volume_preparation_failed", ["volume"] = plan.Letter });
            }
        }

        // B. The persistent area and the layout. The first control record is THAWED: the requested mode is committed at the end, after the gate.
        (uint overlayType, int overlayMb) = EffectiveOverlay(plan.IsSystem, layoutVolumes);
        IReadOnlyList<PersistentSpaceDefinition> spaces = _provisioner!.ReadManifest(plan.Letter).Spaces;
        ProvisionOutcome outcome = await _provisioner.ProvisionAsync(
            new ProvisionRequest(plan.Letter, plan.Id, plan.IsSystem, overlayType, overlayMb,
                plan.IsSystem && _stateSpace is not null ? _stateSpace.MountPath : null, spaces, new ControlState(ControlState.ModeThawed, 0, 0, 0), inUse),
            cancellationToken).ConfigureAwait(false);
        steps.AddRange(outcome.Steps);
        if (!outcome.Success)
        {
            return ProvisionFailure(outcome, plan.Letter, steps);
        }

        SetVerification(plan.Id, new LayoutVerification(LayoutVerificationState.Ok, null, outcome.Layout));

        if (plan.IsSystem && _stateSpace is not null && !inUse)
        {
            string statePath = PersistentAreaPaths.State(plan.Letter);
            if (_persistence!.Files.FileExists(statePath) && (outcome.Changed || _stateSpace.ConfiguredPath is null))
            {
                _stateSpace.Record(statePath);
                if (_stateSpace.NeedsMigration())
                {
                    _stateSpace.PrepareMigration();
                    steps.Add(new ProviderStep("state_migration_prepared", true, "the state is copied into the state space and moved by junctions at the next start"));
                }
            }
        }

        // C. The filter on the volume (a thawed control block makes it pass-through until the control block says frozen).
        ProviderOpResult? attach = EnsureFilterAttached(plan.Letter, plan.Id, steps);
        if (attach is not null)
        {
            return attach;
        }

        // D. The gate: the system volume is frozen only when the CURRENT session is ready (paging file, hibernation, ... all off) and the state is moved.
        if (plan.IsSystem && !inUse)
        {
            SystemVolumeReadiness readiness = await ReadReadinessAsync(plan.Letter, fresh: true, cancellationToken).ConfigureAwait(false);
            bool migrationPending = _stateSpace?.MigrationPending == true;
            if (readiness.IsReady != true || migrationPending)
            {
                var blocking = readiness.Blocking().ToList();
                if (migrationPending)
                {
                    blocking.Add("the engine and agent state are not yet moved into the state space (done at the next start of the engine)");
                }

                return Refuse("system_volume_not_ready",
                    $"The system volume {plan.Letter} is prepared but this session is not ready to freeze it"
                    + (blocking.Count > 0 ? ": " + string.Join("; ", blocking) : $" (could not confirm: {string.Join(", ", readiness.Unknown())})")
                    + ". Restart the computer (it stays thawed), then apply the configuration again.",
                    new Dictionary<string, object?>
                    {
                        ["volume"] = plan.Letter,
                        ["readiness"] = readiness.ToReport(),
                        ["blocking"] = blocking.ToArray(),
                        ["unknown"] = readiness.Unknown().ToArray(),
                        ["state_migration_pending"] = migrationPending,
                        ["restart_required"] = true,
                        ["steps"] = steps.Select(s => new { step = s.Name, ok = s.Ok, detail = s.Detail }).ToArray(),
                    });
            }
        }

        return null;
    }

    private static ProviderOpResult ProvisionFailure(ProvisionOutcome outcome, string letter, List<ProviderStep> steps)
    {
        string code = outcome.Reason switch
        {
            "persistent_space_requires_thawed" or "provisioning_requires_thawed" => ErrorCodes.StateConflict,
            "provisioning_failed" => ErrorCodes.InternalError,
            _ => ErrorCodes.InvalidRequest,
        };
        return ProviderOpResult.Fail(code, outcome.Message ?? "The persistent area could not be prepared.", steps)
            .WithDetails(new Dictionary<string, object?> { ["reason"] = outcome.Reason, ["volume"] = letter });
    }

    // ------------------------------------------------------------------------------------------------------------
    // The control block: the next boot's mode
    // ------------------------------------------------------------------------------------------------------------

    private async Task<ProviderOpResult?> CommitAllLayoutVolumesAsync(ControlState state, List<ProviderStep> steps, CancellationToken cancellationToken)
    {
        if (_provisioner is null)
        {
            return null;
        }

        HashSet<string> ids = LayoutIds();
        if (ids.Count == 0)
        {
            return null;
        }

        Dictionary<string, string> letters = LetterMap();
        foreach (string id in ids)
        {
            if (!letters.TryGetValue(id, out string? letter))
            {
                steps.Add(new ProviderStep("control_block", true, $"{id}: the volume is not present, nothing to commit"));
                continue;
            }

            ProviderOpResult? result = await CommitControlAsync(letter, id, state, steps, cancellationToken).ConfigureAwait(false);
            if (result is not null)
            {
                return result;
            }
        }

        return null;
    }

    /// <summary>
    /// Commits the next boot's mode of one volume with a layout and reads it back. When the driver runs the volume from its layout the commit is
    /// <c>IOCTL_DMSFZ_SET_NEXT_STATE</c> (the driver owns the block). When it does not (the layout was just published, or the driver is not loaded) the
    /// block is written through <c>control.bin</c>: nothing else is writing it then.
    /// </summary>
    private async Task<ProviderOpResult?> CommitControlAsync(string letter, string id, ControlState state, List<ProviderStep> steps, CancellationToken cancellationToken)
    {
        string? invalid = state.Validate();
        if (invalid is not null)
        {
            return ProviderOpResult.Fail(ErrorCodes.InternalError, $"The control state for {letter} is not valid: {invalid}.", steps);
        }

        NativeVolumeStatus? entry = await DriverEntryAsync(id, cancellationToken).ConfigureAwait(false);
        if (entry is { HasControlBlock: true })
        {
            NativeDriverReply<NativeVolumeStatus> reply = await _client.SetNextStateAsync(new NativeNextState(id, state.Mode, state.ThawRestartsRemaining, state.Flags), cancellationToken).ConfigureAwait(false);
            if (reply.Device != NativeControlDevice.Open || reply.Value is not { } status)
            {
                return ProviderOpResult.Fail(ErrorCodes.ProviderUnavailable,
                    $"The driver did not accept the next state of {letter} (SET_NEXT_STATE): {reply.Error ?? ControlDeviceName(reply.Device)}.", steps);
            }

            bool matches = status.NextMode == state.Mode && (state.Mode != ControlState.ModeThawedRestarts || status.ThawRestartsRemaining == state.ThawRestartsRemaining);
            steps.Add(new ProviderStep("set_next_state", matches, $"{letter}: {state.ModeName}{(state.Mode == ControlState.ModeThawedRestarts ? " " + state.ThawRestartsRemaining : string.Empty)} (driver read back mode {status.NextMode})"));
            return matches
                ? null
                : ProviderOpResult.Fail(ErrorCodes.VerificationFailed, $"The driver read back next mode {status.NextMode} for {letter}, not {state.Mode}.", steps);
        }

        if (_persistence is null)
        {
            return ProviderOpResult.Fail(ErrorCodes.ProviderUnavailable, $"The control block of {letter} cannot be written from this context.", steps);
        }

        try
        {
            string path = PersistentAreaPaths.Control(letter);
            if (!_persistence.Files.FileExists(path))
            {
                return ProviderOpResult.Fail(ErrorCodes.VerificationFailed, $"{path} does not exist, so the next state of {letter} cannot be written.", steps);
            }

            byte[] region = _persistence.Files.ReadAt(path, 0, ControlBlock.RegionSize);
            var current = ControlBlock.Read(region);
            bool same = current is { } c && c.State.Mode == state.Mode && c.State.ThawRestartsRemaining == state.ThawRestartsRemaining && c.State.Flags == state.Flags;
            if (!same)
            {
                var next = state with { Generation = current?.State.Generation ?? 0 };
                (int offset, byte[] slot) = ControlBlock.NextCommit(region, next);
                _persistence.Files.WriteAt(path, offset, slot);
            }

            var after = ControlBlock.Read(_persistence.Files.ReadAt(path, 0, ControlBlock.RegionSize));
            bool good = after is { } a && a.State.Mode == state.Mode && a.State.ThawRestartsRemaining == state.ThawRestartsRemaining;
            steps.Add(new ProviderStep("control_file", good, $"{letter}: {state.ModeName}{(state.Mode == ControlState.ModeThawedRestarts ? " " + state.ThawRestartsRemaining : string.Empty)} written through control.bin{(same ? " (already)" : string.Empty)}"));
            return good
                ? null
                : ProviderOpResult.Fail(ErrorCodes.VerificationFailed, $"The control block of {letter} did not read back as {state.ModeName}.", steps);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return ProviderOpResult.Fail(ErrorCodes.InternalError, $"The control block of {letter} could not be written: {ex.Message}", steps);
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Overlay
    // ------------------------------------------------------------------------------------------------------------

    public async Task<ProviderOpResult> ConfigureOverlayAsync(OverlayRequest request, CancellationToken cancellationToken)
    {
        var steps = new List<ProviderStep>();
        try
        {
            if (request.Type == OverlayType.Disk)
            {
                ProviderOpResult? lacking = await RequireCapabilitiesAsync(
                    NativeDriverProtocol.CapDiskOverlay | NativeDriverProtocol.CapOverlayEncryption | NativeDriverProtocol.CapsForLayout, "A disk overlay", null, cancellationToken).ConfigureAwait(false);
                if (lacking is not null)
                {
                    return lacking;
                }
            }

            OverlayType effective = request.Type ?? ConfiguredOverlayType() ?? OverlayType.Ram;
            var activeIds = _registry.GetValueNames(VolumesKey).Where(n => _registry.GetDword(VolumesKey, n) is > 0).ToList();
            HashSet<string> layoutIds = LayoutIds();

            if (request.MaxSizeMb is { } budget)
            {
                int volumes = Math.Max(1, activeIds.Count + layoutIds.Count);
                if (effective == OverlayType.Ram && budget > (long)MaxVolumeOverlayMb * volumes)
                {
                    return Refuse("overlay_size_out_of_range",
                        $"The shared overlay budget of {budget} MB exceeds {MaxVolumeOverlayMb} MB per protected volume ({volumes} volume(s)).",
                        new Dictionary<string, object?> { ["max_size_mb"] = budget, ["per_volume_limit_mb"] = MaxVolumeOverlayMb, ["volumes"] = volumes });
                }

                int minimum = effective == OverlayType.Disk ? MinDiskOverlayMb : MinVolumeOverlayMb;
                if ((activeIds.Count > 0 || layoutIds.Count > 0) && budget < (long)minimum * (activeIds.Count + layoutIds.Count))
                {
                    return Refuse("overlay_size_out_of_range",
                        $"The shared overlay budget of {budget} MB is below {minimum} MB per protected volume ({activeIds.Count + layoutIds.Count} volume(s)).",
                        new Dictionary<string, object?> { ["max_size_mb"] = budget, ["per_volume_minimum_mb"] = minimum, ["volumes"] = activeIds.Count + layoutIds.Count });
                }
            }

            if (request.Type is { } type)
            {
                _registry.SetValue(EngineSettingsKey, OverlayTypeValue, type == OverlayType.Disk ? "disk" : "ram", RegistryValueType.String);
                steps.Add(new ProviderStep("store_overlay_type", true, type == OverlayType.Disk ? "disk" : "ram"));
            }

            if (request.MaxSizeMb is { } storedBudget)
            {
                _registry.SetValue(EngineSettingsKey, BudgetValue, storedBudget, RegistryValueType.DWord);
                steps.Add(new ProviderStep("store_budget", true, $"{storedBudget} MB"));

                // Legacy volumes that are already configured get the new split (the driver reads it when each volume starts).
                if (activeIds.Count > 0 && CheckInstalled().Installed)
                {
                    ProviderOpResult? written = WriteSplit(SplitBudget(storedBudget, activeIds), steps);
                    if (written is not null)
                    {
                        return written;
                    }
                }
            }

            // Volumes with a layout get the new overlay now (thawed only: the overlay file is part of the baseline).
            if ((request.Type is not null || request.MaxSizeMb is not null) && layoutIds.Count > 0 && _provisioner is not null)
            {
                Dictionary<string, string> letters = LetterMap();
                foreach (string id in layoutIds)
                {
                    if (!letters.TryGetValue(id, out string? letter))
                    {
                        continue;
                    }

                    ProviderOpResult? resized = await ReprovisionAsync(letter, id, layoutIds.Count, steps, cancellationToken).ConfigureAwait(false);
                    if (resized is not null)
                    {
                        return resized;
                    }
                }
            }

            if (request.WarningThresholdMb is { } warning)
            {
                _registry.SetValue(EngineSettingsKey, WarningValue, warning, RegistryValueType.DWord);
                steps.Add(new ProviderStep("store_warning_threshold", true, $"{warning} MB"));
            }

            if (request.CriticalThresholdMb is { } critical)
            {
                _registry.SetValue(EngineSettingsKey, CriticalValue, critical, RegistryValueType.DWord);
                steps.Add(new ProviderStep("store_critical_threshold", true, $"{critical} MB"));
            }

            if (request.MaxSizeMb is { } expected && _registry.GetDword(EngineSettingsKey, BudgetValue) != expected)
            {
                return ProviderOpResult.Fail(ErrorCodes.VerificationFailed, "The overlay budget did not read back.", steps);
            }

            if (request.Type is { } expectedType && ConfiguredOverlayType() != expectedType)
            {
                return ProviderOpResult.Fail(ErrorCodes.VerificationFailed, "The overlay type did not read back.", steps);
            }

            return ProviderOpResult.Ok(steps);
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException)
        {
            return ProviderOpResult.Fail(ErrorCodes.NotElevated, "The overlay settings could not be written (administrator rights are needed): " + ex.Message, steps);
        }
        catch (IOException ex)
        {
            return ProviderOpResult.Fail(ErrorCodes.InternalError, "The overlay settings could not be written: " + ex.Message, steps);
        }
    }

    /// <summary>Provisions an existing layout volume again with the current overlay settings (the control block and the filter are not touched).</summary>
    private async Task<ProviderOpResult?> ReprovisionAsync(string letter, string id, int layoutVolumes, List<ProviderStep> steps, CancellationToken cancellationToken)
    {
        bool isSystem = string.Equals(letter, _platform.SystemDrive, StringComparison.OrdinalIgnoreCase);
        bool inUse = await InUseAsync(id, cancellationToken).ConfigureAwait(false);
        (uint type, int mb) = EffectiveOverlay(isSystem, layoutVolumes);
        ProvisionOutcome outcome = await _provisioner!.ProvisionAsync(
            new ProvisionRequest(letter, id, isSystem, type, mb, isSystem && _stateSpace is not null ? _stateSpace.MountPath : null,
                _provisioner.ReadManifest(letter).Spaces, new ControlState(ControlState.ModeThawed, 0, 0, 0), inUse), cancellationToken).ConfigureAwait(false);
        steps.AddRange(outcome.Steps);
        if (!outcome.Success)
        {
            return ProvisionFailure(outcome, letter, steps);
        }

        SetVerification(id, new LayoutVerification(LayoutVerificationState.Ok, null, outcome.Layout));
        return null;
    }

    // ------------------------------------------------------------------------------------------------------------
    // Persistent spaces
    // ------------------------------------------------------------------------------------------------------------

    public async Task<ProviderOpResult> ConfigurePersistentSpacesAsync(PersistentSpacesRequest request, CancellationToken cancellationToken)
    {
        var steps = new List<ProviderStep>();
        try
        {
            if (_provisioner is null || _persistence is null)
            {
                return request.Spaces.Count == 0 ? ProviderOpResult.Ok() : Refuse("driver_lacks_capability", "This engine build has no persistent space support configured.", null);
            }

            // Which volume hosts a space: the one named, else the system volume when it is protected or has a layout, else the first protected volume.
            string DefaultHost()
            {
                if (request.ProtectedVolumes.Contains(_platform.SystemDrive, StringComparer.OrdinalIgnoreCase))
                {
                    return _platform.SystemDrive.ToUpperInvariant();
                }

                return request.ProtectedVolumes.Select(v => v.ToUpperInvariant()).OrderBy(v => v, StringComparer.Ordinal).FirstOrDefault() ?? _platform.SystemDrive.ToUpperInvariant();
            }

            var desired = new Dictionary<string, List<PersistentSpaceDefinition>>(StringComparer.OrdinalIgnoreCase);
            foreach (PersistentSpaceRequest space in request.Spaces)
            {
                string host = (space.HostVolume ?? DefaultHost()).ToUpperInvariant();
                if (!desired.TryGetValue(host, out List<PersistentSpaceDefinition>? list))
                {
                    list = new List<PersistentSpaceDefinition>();
                    desired[host] = list;
                }

                list.Add(new PersistentSpaceDefinition
                {
                    Id = space.Id,
                    Label = string.IsNullOrWhiteSpace(space.Label) ? space.Id : space.Label!,
                    SizeMb = space.SizeMb,
                    DriveLetter = space.Hidden || space.DriveLetter is null ? null : space.DriveLetter.ToUpperInvariant(),
                    Hidden = space.Hidden || space.DriveLetter is null,
                });
            }

            // Volumes that have spaces today but none in the request: their spaces are deleted.
            Dictionary<string, string> letters = LetterMap();
            foreach (string letter in letters.Values)
            {
                if (!desired.ContainsKey(letter) && _provisioner.ReadManifest(letter).Spaces.Count > 0)
                {
                    desired[letter] = new List<PersistentSpaceDefinition>();
                }
            }

            foreach ((string host, List<PersistentSpaceDefinition> wanted) in desired.OrderBy(d => d.Key, StringComparer.Ordinal))
            {
                ProviderOpResult? result = await ConfigureSpacesOfVolumeAsync(host, wanted, request.ProtectedVolumes, steps, cancellationToken).ConfigureAwait(false);
                if (result is not null)
                {
                    return result;
                }
            }

            return ProviderOpResult.Ok(steps);
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException)
        {
            return ProviderOpResult.Fail(ErrorCodes.NotElevated, "The persistent spaces could not be configured (administrator rights are needed): " + ex.Message, steps);
        }
        catch (IOException ex)
        {
            return ProviderOpResult.Fail(ErrorCodes.InternalError, "The persistent spaces could not be configured: " + ex.Message, steps);
        }
    }

    private async Task<ProviderOpResult?> ConfigureSpacesOfVolumeAsync(
        string host, List<PersistentSpaceDefinition> wanted, IReadOnlyCollection<string> protectedVolumes, List<ProviderStep> steps, CancellationToken cancellationToken)
    {
        VolumeDeviceResolution resolution = _devices.ResolveInstanceId(host);
        if (resolution.InstanceId is null)
        {
            return InvalidVolume(host, "volume_not_found", $"The volume {host} could not be resolved to a volume device: {resolution.Error}.");
        }

        string id = resolution.InstanceId;
        bool isSystem = string.Equals(host, _platform.SystemDrive, StringComparison.OrdinalIgnoreCase);
        List<PersistentSpaceDefinition> existing = _provisioner!.ReadManifest(host).Spaces;
        bool same = existing.Count == wanted.Count
            && wanted.All(w => existing.Any(e => string.Equals(e.Id, w.Id, StringComparison.OrdinalIgnoreCase)
                && e.SizeMb == w.SizeMb && e.Label == w.Label && string.Equals(e.DriveLetter, w.DriveLetter, StringComparison.OrdinalIgnoreCase) && e.Hidden == w.Hidden));
        bool filesPresent = wanted.All(w => _persistence!.Files.FileExists(PersistentAreaPaths.Space(host, w.Id)));
        if (same && filesPresent && LayoutIds().Contains(id))
        {
            steps.Add(new ProviderStep("persistent_spaces", true, $"{host}: {wanted.Count} space(s) already as requested"));
            return null;
        }

        // Changing the spaces changes the layout: thawed only.
        if (await InUseAsync(id, cancellationToken).ConfigureAwait(false))
        {
            return ProviderOpResult.Fail(ErrorCodes.StateConflict,
                $"The persistent spaces of {host} cannot change while {host} is frozen: creating or deleting one changes the layout, which is part of the baseline. Thaw {host} first (a maintenance window), then apply the configuration again.",
                steps).WithDetails(new Dictionary<string, object?> { ["reason"] = "persistent_space_requires_thawed", ["volume"] = host });
        }

        uint required = NativeDriverProtocol.CapsForLayout | (isSystem ? NativeDriverProtocol.CapSystemVolume : 0);
        ProviderOpResult? lacking = await RequireCapabilitiesAsync(required, $"Persistent spaces on {host}", host, cancellationToken).ConfigureAwait(false);
        if (lacking is not null)
        {
            return lacking;
        }

        foreach (PersistentSpaceDefinition space in wanted)
        {
            if (!PersistentAreaPaths.IsValidSpaceId(space.Id) || space.SizeMb < PersistentAreaPaths.MinSpaceMb || space.SizeMb > PersistentAreaPaths.MaxSpaceMb)
            {
                return InvalidVolume(host, "persistent_space_invalid", $"Persistent space '{space.Id}' is not valid (an id of letters, digits, dash and underscore; {PersistentAreaPaths.MinSpaceMb} MiB to 1 TiB).");
            }

            if (space.DriveLetter is { Length: > 0 } letter && string.Equals(letter, host, StringComparison.OrdinalIgnoreCase))
            {
                return InvalidVolume(host, "persistent_space_invalid", $"Persistent space '{space.Id}' cannot take the drive letter of its host volume {host}.");
            }
        }

        (uint type, int mb) = EffectiveOverlay(isSystem, 1);
        bool inUse = false;
        ProvisionOutcome outcome = await _provisioner.ProvisionAsync(
            new ProvisionRequest(host, id, isSystem, type, mb, isSystem && _stateSpace is not null ? _stateSpace.MountPath : null, wanted,
                new ControlState(ControlState.ModeThawed, 0, 0, 0), inUse), cancellationToken).ConfigureAwait(false);
        steps.AddRange(outcome.Steps);
        if (!outcome.Success)
        {
            return ProvisionFailure(outcome, host, steps);
        }

        SetVerification(id, new LayoutVerification(LayoutVerificationState.Ok, null, outcome.Layout));

        if (isSystem && _stateSpace is not null && _persistence!.Files.FileExists(PersistentAreaPaths.State(host)) && _stateSpace.ConfiguredPath is null)
        {
            _stateSpace.Record(PersistentAreaPaths.State(host));
            if (_stateSpace.NeedsMigration())
            {
                _stateSpace.PrepareMigration();
            }
        }

        ProviderOpResult? attach = EnsureFilterAttached(host, id, steps);
        if (attach is not null)
        {
            return attach;
        }

        // The spaces that are no longer wanted: the layout without them is published, so their files can go now.
        foreach (PersistentSpaceDefinition gone in existing.Where(e => !wanted.Any(w => string.Equals(w.Id, e.Id, StringComparison.OrdinalIgnoreCase))))
        {
            string path = PersistentAreaPaths.Space(host, gone.Id);
            string? detach = _persistence!.Disks.Detach(path);
            if (detach is not null)
            {
                steps.Add(new ProviderStep("detach_virtual_disk", false, detach));
            }

            _provisioner.ReleaseProtection(path);
            _persistence.Files.Delete(path);
            steps.Add(new ProviderStep("delete_persistent_space", true, $"{host}: {gone.Id}"));
        }

        // Spaces that were created now are attached (permanent lifetime) by the provisioner; make sure the ones that exist already are too.
        foreach (PersistentSpaceDefinition space in wanted)
        {
            await AttachSpaceAsync(host, space, cancellationToken).ConfigureAwait(false);
        }

        return null;
    }

    /// <summary>Attaches a persistent space and gives it its access path. Problems are not thrown: the report shows the space as <c>error</c> or <c>detached</c>.</summary>
    private async Task AttachSpaceAsync(string host, PersistentSpaceDefinition space, CancellationToken cancellationToken)
    {
        string path = PersistentAreaPaths.Space(host, space.Id);
        if (!_persistence!.Files.FileExists(path))
        {
            return;
        }

        VirtualDiskStatus attached = _persistence.Disks.Attach(path);
        if (!attached.IsAttached)
        {
            return;
        }

        bool reachable = space.Hidden || space.DriveLetter is null || _persistence.Directories.DirectoryExists(space.DriveLetter.TrimEnd('\\') + "\\");
        if (!reachable)
        {
            // A blank disk (a creation that was interrupted before the format) gets its file system first; the format refuses any disk that is not RAW.
            if (await _persistence.Disks.MountAsync(path, space.Mount, cancellationToken).ConfigureAwait(false) is not null
                && await _persistence.Disks.FormatNewAsync(path, space.Label, cancellationToken).ConfigureAwait(false) is null)
            {
                await _persistence.Disks.MountAsync(path, space.Mount, cancellationToken).ConfigureAwait(false);
            }
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Engine start
    // ------------------------------------------------------------------------------------------------------------

    public async Task OnEngineStartAsync(CancellationToken cancellationToken)
    {
        if (_provisioner is null || _persistence is null || !_platform.IsWindows)
        {
            return;
        }

        try
        {
            // The capabilities for the times the control device is absent.
            await GetCapsAsync(cancellationToken).ConfigureAwait(false);

            // A newer bundled driver is staged now (thawed system volume only); a frozen one reports driver_update_pending.
            await TryUpdateDriverAsync(null, cancellationToken).ConfigureAwait(false);

            HashSet<string> ids = LayoutIds();
            Dictionary<string, string> letters = ids.Count > 0 ? LetterMap() : new Dictionary<string, string>();
            foreach (string id in ids)
            {
                if (letters.TryGetValue(id, out string? letter))
                {
                    // Re-reads the extents against the layout and holds the cluster protection handles again.
                    SetVerification(id, _provisioner.Verify(letter, id, protect: true));
                    foreach (PersistentSpaceDefinition space in _provisioner.ReadManifest(letter).Spaces)
                    {
                        await AttachSpaceAsync(letter, space, cancellationToken).ConfigureAwait(false);
                    }
                }
            }

            await CompletePendingRemovalsAsync(cancellationToken).ConfigureAwait(false);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or System.Security.SecurityException)
        {
            // The report shows what could not be confirmed; starting must not fail because of it.
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Removing native protection from a volume
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// Removes the layout of a volume (thawed session only): the control block is set thawed, the layout value is deleted (the driver runs the
    /// volume without it from the next start), and for the system volume the driver goes back to demand start and the agent no longer waits for the engine.
    /// <para>
    /// The control and overlay files are NOT deleted now: the driver in this session still writes to those clusters directly. They are deleted at
    /// the next engine start, when the driver no longer reports a layout for the volume. The state space, its junctions and the persistent spaces
    /// stay (they hold the engine's state and user data); <c>KNOWN_LIMITATIONS.md</c> says how to remove them by hand.
    /// </para>
    /// </summary>
    public async Task<ProviderOpResult> ReleaseVolumeAsync(string volume, CancellationToken cancellationToken)
    {
        var steps = new List<ProviderStep>();
        volume = volume.ToUpperInvariant();
        try
        {
            VolumeDeviceResolution resolution = _devices.ResolveInstanceId(volume);
            if (resolution.InstanceId is not { } id || _provisioner is null || !LayoutIds().Contains(id))
            {
                return ProviderOpResult.Ok(steps); // nothing to release
            }

            if (await InUseAsync(id, cancellationToken).ConfigureAwait(false))
            {
                return ProviderOpResult.Fail(ErrorCodes.StateConflict,
                    $"The native protection of {volume} can only be removed while {volume} is thawed (the layout and the files are part of its baseline).", steps)
                    .WithDetails(new Dictionary<string, object?> { ["reason"] = "native_protection_requires_thawed", ["volume"] = volume });
            }

            ProviderOpResult? thawed = await CommitControlAsync(volume, id, new ControlState(ControlState.ModeThawed, 0, 0, 0), steps, cancellationToken).ConfigureAwait(false);
            if (thawed is not null)
            {
                return thawed;
            }

            _registry.DeleteValue(PersistentAreaProvisioner.LayoutKey, id);
            lock (_verifications)
            {
                _verifications.Remove(id);
            }

            if (_registry.GetValueNames(PersistentAreaProvisioner.LayoutKey).Contains(id, StringComparer.OrdinalIgnoreCase))
            {
                return ProviderOpResult.Fail(ErrorCodes.VerificationFailed, "The layout value is still present after removal.", steps);
            }

            steps.Add(new ProviderStep("remove_layout", true, id));

            if (string.Equals(volume, _platform.SystemDrive, StringComparison.OrdinalIgnoreCase) && LayoutIds().Count == 0)
            {
                _registry.SetValue(DriverServiceKey, "Start", 3, RegistryValueType.DWord);
                _preparer?.RemoveDependency(SystemVolumePreparer.AgentServiceKey, SystemVolumePreparer.EngineServiceName);
                steps.Add(new ProviderStep("driver_demand_start", _registry.GetDword(DriverServiceKey, "Start") == 3, "Start = 3; the agent no longer depends on the engine"));
            }

            string[] pending = (_registry.GetValue(EngineSettingsKey, PendingFileRemovalValue) as string[] ?? []).Append(volume).Distinct(StringComparer.OrdinalIgnoreCase).ToArray();
            _registry.SetValue(EngineSettingsKey, PendingFileRemovalValue, pending, RegistryValueType.MultiString);
            steps.Add(new ProviderStep("files_removed_at_next_start", true, $"{volume}\\{PersistentAreaPaths.DirectoryName}: control.bin and overlay.bin"));
            return ProviderOpResult.Ok(steps);
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException or IOException)
        {
            return ProviderOpResult.Fail(ErrorCodes.InternalError, "The native protection of " + volume + " could not be removed: " + ex.Message, steps);
        }
    }

    private async Task CompletePendingRemovalsAsync(CancellationToken cancellationToken)
    {
        if (_registry.GetValue(EngineSettingsKey, PendingFileRemovalValue) is not string[] pending || pending.Length == 0)
        {
            return;
        }

        var remaining = new List<string>();
        HashSet<string> layoutIds = LayoutIds();
        foreach (string volume in pending)
        {
            string? id = _devices.ResolveInstanceId(volume).InstanceId;
            NativeVolumeStatus? entry = id is null ? null : await DriverEntryAsync(id, cancellationToken).ConfigureAwait(false);
            bool driverUsesLayout = entry is { LayoutPresent: true };
            if (id is null || layoutIds.Contains(id) || driverUsesLayout)
            {
                remaining.Add(volume); // the layout came back, or the driver still runs it: not yet
                continue;
            }

            try
            {
                _provisioner!.ReleaseProtection(PersistentAreaPaths.Control(volume));
                _provisioner.ReleaseProtection(PersistentAreaPaths.Overlay(volume));
                _persistence!.Files.Delete(PersistentAreaPaths.Control(volume));
                _persistence.Files.Delete(PersistentAreaPaths.Overlay(volume));
            }
            catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
            {
                remaining.Add(volume);
            }
        }

        if (remaining.Count == 0)
        {
            _registry.DeleteValue(EngineSettingsKey, PendingFileRemovalValue);
        }
        else
        {
            _registry.SetValue(EngineSettingsKey, PendingFileRemovalValue, remaining.ToArray(), RegistryValueType.MultiString);
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Driver capabilities recorded at install
    // ------------------------------------------------------------------------------------------------------------

    /// <summary>
    /// Reads <c>capabilities</c> from the <c>driver.json</c> of the bundled package (the driver this engine just installed) and caches them, so the
    /// engine knows what the driver can do before its control device exists.
    /// </summary>
    private void RecordBundledCapabilities(string packageDirectory)
    {
        if (_persistence is null)
        {
            return;
        }

        try
        {
            byte[]? manifest = _persistence.Files.ReadAll(Path.Combine(packageDirectory, "driver.json"));
            if (manifest is null)
            {
                return;
            }

            using JsonDocument document = JsonDocument.Parse(manifest);
            JsonElement root = document.RootElement;
            uint protocol = root.TryGetProperty("protocol_version", out JsonElement p) && p.TryGetUInt32(out uint value) ? value : NativeDriverProtocol.MinProtocolVersion;
            uint mask = 0;
            if (root.TryGetProperty("capabilities", out JsonElement capabilities) && capabilities.ValueKind == JsonValueKind.Array)
            {
                mask = CapabilityMask(capabilities.EnumerateArray().Where(e => e.ValueKind == JsonValueKind.String).Select(e => e.GetString()!));
            }

            var caps = new DriverCaps(protocol, mask, "driver_package");
            _caps = caps;
            PersistCapabilities(caps);

            // The package that was just installed is the installed driver (until the control device says otherwise).
            if (root.TryGetProperty("version", out JsonElement version) && version.ValueKind == JsonValueKind.String && version.GetString() is { Length: > 0 } text)
            {
                _registry.SetValue(EngineSettingsKey, DriverVersionInstalledValue, text, RegistryValueType.String);
                _runningDriverVersion = null;
            }
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            // An unreadable manifest only means the capabilities stay unknown until the control device shows them.
        }
    }

    // ------------------------------------------------------------------------------------------------------------
    // Validation helpers shared with the legacy path
    // ------------------------------------------------------------------------------------------------------------

    internal int CurrentBudget => ReadBudget();
}
