using System.Text.Json;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Patch;

/// <summary>Whether Windows updates may be installed now. A protected (frozen) session discards them at the next restart, so they are deferred.</summary>
public sealed record PatchGuardDecision(bool Allowed, string? Code, string? Message)
{
    public static readonly PatchGuardDecision Ok = new(true, null, null);
    public static PatchGuardDecision Deferred(string code, string message) => new(false, code, message);
}

public static class PatchGuard
{
    public const string FrozenSession = "frozen_session";
    public const string ProtectionUnknown = "protection_state_unknown";
    public const string LowDiskSpace = "low_disk_space";
    public const string Busy = "agent_busy";

    /// <summary>
    /// Installs and policy writes happen only when their effect survives the next restart. The rule is the one the agent already uses for software jobs:
    /// <see cref="ProtectionSnapshot.SystemVolumeChangesDiscarded"/> without an active maintenance window means "discarded". An undeterminable state
    /// on a device that has the engine installed is refused too (never guess on a protected PC); no engine means an ordinary unprotected PC.
    /// </summary>
    public static PatchGuardDecision EvaluateProtection(ProtectionSnapshot? snapshot)
    {
        if (snapshot is null)
        {
            return PatchGuardDecision.Deferred(ProtectionUnknown, "The protection state could not be read, so no update was installed. It will be retried inside a maintenance window.");
        }

        if (snapshot.SystemVolumeChangesDiscarded && !snapshot.MaintenanceActive)
        {
            return PatchGuardDecision.Deferred(FrozenSession, "This device is protected: updates installed now would be discarded at the next restart. They are installed only inside a patch window, when the device is thawed.");
        }

        if (snapshot.EngineInstalled && snapshot.Undetermined && !snapshot.MaintenanceActive)
        {
            return PatchGuardDecision.Deferred(ProtectionUnknown, "The protection state is unknown, so no update was installed. Check the device's protection status first.");
        }

        return PatchGuardDecision.Ok;
    }

    /// <summary>Room for the download plus the installation (about twice the download) and a reserve. The engine (0.5.1) also pauses Windows Update when the host volume runs low.</summary>
    public static PatchGuardDecision EvaluateDisk(long? freeBytes, long updatesBytes, long reserveBytes = 2L * 1024 * 1024 * 1024)
    {
        if (freeBytes is null)
        {
            return PatchGuardDecision.Ok;
        }

        long needed = updatesBytes * 2 + reserveBytes;
        return freeBytes.Value >= needed
            ? PatchGuardDecision.Ok
            : PatchGuardDecision.Deferred(LowDiskSpace, $"Not enough free space on the system drive ({freeBytes.Value / 1048576} MB free, about {needed / 1048576} MB needed).");
    }
}

internal static class PatchPayload
{
    public static int Int(IReadOnlyDictionary<string, object?> payload, string name, int fallback)
    {
        if (payload.TryGetValue(name, out object? v) && v is not null)
        {
            if (v is JsonElement je && je.ValueKind == JsonValueKind.Number && je.TryGetInt32(out int n)) { return n; }
            if (int.TryParse(v.ToString(), out int p)) { return p; }
        }

        return fallback;
    }

    public static int? NullableInt(JsonElement obj, string name) =>
        obj.ValueKind == JsonValueKind.Object && obj.TryGetProperty(name, out JsonElement e) && e.ValueKind == JsonValueKind.Number && e.TryGetInt32(out int n) ? n : null;

    public static string? Str(JsonElement obj, string name) =>
        obj.ValueKind == JsonValueKind.Object && obj.TryGetProperty(name, out JsonElement e) && e.ValueKind == JsonValueKind.String ? e.GetString() : null;

    public static bool Bool(JsonElement obj, string name) =>
        obj.ValueKind == JsonValueKind.Object && obj.TryGetProperty(name, out JsonElement e) && e.ValueKind == JsonValueKind.True;

    public static JsonElement Element(IReadOnlyDictionary<string, object?> payload, string name)
    {
        if (payload.TryGetValue(name, out object? v) && v is not null)
        {
            if (v is JsonElement je) { return je; }
            return JsonSerializer.SerializeToElement(v);
        }

        return default;
    }

    public static List<ApprovedUpdate> Approved(IReadOnlyDictionary<string, object?> payload)
    {
        var list = new List<ApprovedUpdate>();
        JsonElement arr = Element(payload, "approved");
        if (arr.ValueKind != JsonValueKind.Array) { return list; }
        foreach (JsonElement item in arr.EnumerateArray())
        {
            if (item.ValueKind == JsonValueKind.Object)
            {
                list.Add(new ApprovedUpdate(Str(item, "update_id"), Str(item, "kb")));
            }
        }

        return list;
    }

    public static Dictionary<string, object?> Update(PatchUpdateInfo u) => new()
    {
        ["update_id"] = u.UpdateId,
        ["revision"] = u.RevisionNumber,
        ["kb"] = u.KbArticles,
        ["title"] = u.Title,
        ["classification"] = u.Classification,
        ["severity"] = u.MsrcSeverity,
        ["size_bytes"] = u.SizeBytes,
        ["reboot_behavior"] = u.RebootBehavior,
        ["release_date"] = u.ReleaseDate?.ToString("O"),
        ["downloaded"] = u.IsDownloaded,
        ["needs_user_input"] = u.NeedsUserInput,
    };

    /// <summary>A deferral is a failed job with the shared <c>state_conflict</c> error code so the server does not retry it automatically (contract sections 4 and 6).</summary>
    public static (string, int, object?) Deferred(PatchGuardDecision d) =>
        ("failed", 1, new Dictionary<string, object?>
        {
            ["state"] = "deferred",
            ["deferred"] = d.Code,
            ["error_code"] = "state_conflict",
            ["error"] = "deferred: " + d.Code,
            ["message"] = d.Message,
        });
}

/// <summary>
/// <c>patch_scan</c>: lists the updates Windows still offers (read only; safe on a protected device). Payload: <c>{ "history": 20 }</c> (0..100 history entries).
/// </summary>
public sealed class PatchScanHandler(IWindowsUpdateClient wua, IProtectionStateSource protection) : IJobHandler
{
    public string JobType => "patch_scan";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        int history = Math.Clamp(PatchPayload.Int(envelope.Payload, "history", 20), 0, 100);
        try
        {
            IReadOnlyList<PatchUpdateInfo> pending = await wua.SearchPendingAsync(cancellationToken).ConfigureAwait(false);
            IReadOnlyList<PatchHistoryEntry> entries = history == 0 ? [] : await wua.GetHistoryAsync(history, cancellationToken).ConfigureAwait(false);
            bool frozen = false;
            string effective = "unknown";
            try
            {
                ProtectionSnapshot s = await protection.GetSnapshotAsync(TimeSpan.FromMinutes(5), cancellationToken).ConfigureAwait(false);
                frozen = s.SystemVolumeChangesDiscarded && !s.MaintenanceActive;
                effective = s.EffectiveState.ToString().ToLowerInvariant();
            }
            catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
            {
                throw;
            }
            catch
            {
            }

            return ("success", 0, new Dictionary<string, object?>
            {
                ["state"] = "scanned",
                ["scanned_at"] = DateTimeOffset.UtcNow.ToString("O"),
                ["criteria"] = "IsInstalled=0 and IsHidden=0",
                ["pending"] = pending.Select(PatchPayload.Update).ToList(),
                ["reboot_required"] = wua.IsRebootRequired(),
                ["frozen_session"] = frozen,
                ["protection_state"] = effective,
                ["history"] = entries.Select(h => new Dictionary<string, object?>
                {
                    ["title"] = h.Title, ["update_id"] = h.UpdateId, ["operation"] = h.Operation, ["result"] = h.Result, ["hresult"] = h.HResult, ["date"] = h.Date?.ToString("O"),
                }).ToList(),
            });
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            return ("failed", 1, new Dictionary<string, object?> { ["state"] = "failed", ["error"] = "Windows Update scan failed: " + ex.Message, ["hresult"] = ex.HResult });
        }
    }
}

/// <summary>
/// <c>patch_install</c>: downloads and installs the approved updates. Payload: <c>{ "approved": [ { "update_id": "...", "kb": "KB5030211" } ] }</c>.
/// Refuses (deferred, <c>frozen_session</c>) while the system volume is protected: the installation would be discarded at the next restart.
/// Never restarts the device: it reports <c>reboot_required</c> and the server's patch run restarts it (bounded) while the device is still thawed.
/// </summary>
public sealed class PatchInstallHandler(IWindowsUpdateClient wua, IProtectionStateSource protection, IPatchDiskProbe disk) : IJobHandler
{
    private static readonly SemaphoreSlim Gate = new(1, 1);

    public string JobType => "patch_install";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        ProtectionSnapshot? snapshot = null;
        try
        {
            snapshot = await protection.GetSnapshotAsync(TimeSpan.FromMinutes(1), cancellationToken).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch
        {
        }

        PatchGuardDecision decision = PatchGuard.EvaluateProtection(snapshot);
        if (!decision.Allowed)
        {
            return PatchPayload.Deferred(decision);
        }

        List<ApprovedUpdate> approved = PatchPayload.Approved(envelope.Payload);
        if (approved.Count == 0)
        {
            return ("success", 0, new Dictionary<string, object?> { ["state"] = "nothing_approved", ["installed"] = new List<object>(), ["failed"] = new List<object>(), ["reboot_required"] = wua.IsRebootRequired() });
        }

        if (!await Gate.WaitAsync(0, cancellationToken).ConfigureAwait(false))
        {
            return PatchPayload.Deferred(PatchGuardDecision.Deferred(PatchGuard.Busy, "Another patch operation is already running on this device."));
        }

        try
        {
            IReadOnlyList<PatchUpdateInfo> available = await wua.SearchPendingAsync(cancellationToken).ConfigureAwait(false);
            List<PatchUpdateInfo> selected = WuaMapping.SelectApproved(available, approved);
            var notOffered = approved
                .Where(a => !selected.Any(s => string.Equals(s.UpdateId, a.UpdateId, StringComparison.OrdinalIgnoreCase)
                    || (!string.IsNullOrWhiteSpace(a.Kb) && s.KbArticles.Contains(WuaMapping.NormalizeKbs([a.Kb!])[0], StringComparer.OrdinalIgnoreCase))))
                .Select(a => new Dictionary<string, object?> { ["update_id"] = a.UpdateId, ["kb"] = a.Kb }).ToList();

            if (selected.Count == 0)
            {
                return ("success", 0, new Dictionary<string, object?>
                {
                    ["state"] = "nothing_to_install",
                    ["not_offered"] = notOffered,
                    ["installed"] = new List<object>(),
                    ["failed"] = new List<object>(),
                    ["reboot_required"] = wua.IsRebootRequired(),
                });
            }

            PatchGuardDecision room = PatchGuard.EvaluateDisk(disk.FreeBytesOnSystemVolume(), selected.Sum(s => s.SizeBytes));
            if (!room.Allowed)
            {
                return PatchPayload.Deferred(room);
            }

            PatchInstallOutcome outcome = await wua.DownloadAndInstallAsync(selected, null, cancellationToken).ConfigureAwait(false);
            static Dictionary<string, object?> Item(PatchInstallItemResult i) => new()
            {
                ["update_id"] = i.UpdateId, ["kb"] = i.KbArticles, ["title"] = i.Title, ["result"] = WuaMapping.ResultCodeName(i.ResultCode),
                ["hresult"] = i.HResult, ["reboot_required"] = i.RebootRequired, ["error"] = i.Error,
            };

            var installed = outcome.Items.Where(i => i.Succeeded).Select(Item).ToList();
            var failed = outcome.Items.Where(i => !i.Succeeded).Select(Item).ToList();
            var result = new Dictionary<string, object?>
            {
                ["state"] = failed.Count == 0 ? "completed" : "completed_with_failures",
                ["installed"] = installed,
                ["failed"] = failed,
                ["not_offered"] = notOffered,
                ["reboot_required"] = outcome.RebootRequired,
                ["finished_at"] = DateTimeOffset.UtcNow.ToString("O"),
            };
            if (failed.Count > 0)
            {
                result["error"] = $"{failed.Count} of {outcome.Items.Count} updates failed.";
            }

            return (failed.Count == 0 ? "success" : "failed", failed.Count == 0 ? 0 : 1, result);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (Exception ex)
        {
            return ("failed", 1, new Dictionary<string, object?> { ["state"] = "failed", ["error"] = "Windows Update installation failed: " + ex.Message, ["hresult"] = ex.HResult });
        }
        finally
        {
            Gate.Release();
        }
    }
}

/// <summary>
/// <c>patch_policy</c>: writes (or, with <c>"remove": true</c>, removes) the Windows Update for Business policy values (see <see cref="WuPolicyPlanner"/>).
/// Registry changes on a protected session are discarded at the restart, so the handler defers with <c>frozen_session</c> there; the patch run sends it first thing
/// after the device is thawed, so it becomes part of the next baseline.
/// </summary>
public sealed class PatchPolicyHandler(IWuPolicyStore store, IProtectionStateSource protection) : IJobHandler
{
    public string JobType => "patch_policy";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        ProtectionSnapshot? snapshot = null;
        try
        {
            snapshot = await protection.GetSnapshotAsync(TimeSpan.FromMinutes(1), cancellationToken).ConfigureAwait(false);
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch
        {
        }

        PatchGuardDecision decision = PatchGuard.EvaluateProtection(snapshot);
        if (!decision.Allowed)
        {
            return PatchPayload.Deferred(decision);
        }

        try
        {
            JsonElement policy = PatchPayload.Element(envelope.Payload, "policy");
            bool remove = PatchPayload.Element(envelope.Payload, "remove").ValueKind == JsonValueKind.True;
            List<WuPolicyOp> ops = remove ? WuPolicyPlanner.PlanRemoveAll() : WuPolicyPlanner.Plan(ParsePolicy(policy), DateTimeOffset.UtcNow);
            List<WuPolicyChange> changes = WuPolicyPlanner.Apply(store, ops);
            return ("success", 0, new Dictionary<string, object?>
            {
                ["state"] = remove ? "removed" : "applied",
                ["changed"] = changes.Select(c => new Dictionary<string, object?> { ["path"] = c.Path, ["before"] = c.Before?.ToString(), ["after"] = c.After?.ToString() }).ToList(),
                ["changed_count"] = changes.Count,
            });
        }
        catch (ArgumentException ex)
        {
            return ("failed", 1, new Dictionary<string, object?> { ["state"] = "invalid", ["error_code"] = "invalid_request", ["error"] = ex.Message });
        }
        catch (Exception ex) when (ex is UnauthorizedAccessException or System.Security.SecurityException or IOException)
        {
            return ("failed", 1, new Dictionary<string, object?> { ["state"] = "failed", ["error"] = "The Windows Update policy could not be written: " + ex.Message });
        }
    }

    internal static WuPolicy ParsePolicy(JsonElement p) => new()
    {
        QualityDeferralDays = PatchPayload.NullableInt(p, "quality_deferral_days"),
        FeatureDeferralDays = PatchPayload.NullableInt(p, "feature_deferral_days"),
        PauseUpdates = PatchPayload.Bool(p, "pause_updates"),
        TargetProductVersion = PatchPayload.Str(p, "target_product_version"),
        TargetReleaseVersion = PatchPayload.Str(p, "target_release_version"),
        ActiveHoursStart = PatchPayload.NullableInt(p, "active_hours_start"),
        ActiveHoursEnd = PatchPayload.NullableInt(p, "active_hours_end"),
        AutoUpdateOption = PatchPayload.NullableInt(p, "auto_update_option"),
        NoAutoUpdate = PatchPayload.Bool(p, "no_auto_update"),
        ScheduledInstallDay = PatchPayload.NullableInt(p, "scheduled_install_day"),
        ScheduledInstallTime = PatchPayload.NullableInt(p, "scheduled_install_time"),
        NoAutoRebootWithLoggedOnUsers = PatchPayload.Bool(p, "no_auto_reboot_with_logged_on_users"),
        ExcludeDrivers = PatchPayload.Bool(p, "exclude_drivers"),
        WsusServer = PatchPayload.Str(p, "wsus_server"),
        WsusStatusServer = PatchPayload.Str(p, "wsus_status_server"),
    };
}

/// <summary>Builds the three production handlers (WUA COM, HKLM policy store, system disk). One call site in the job processor.</summary>
public static class PatchHandlers
{
    internal static IEnumerable<IJobHandler> Create(IProtectionStateSource protection)
    {
        var wua = new WuaComClient();
        yield return new PatchScanHandler(wua, protection);
        yield return new PatchInstallHandler(wua, protection, new SystemPatchDiskProbe());
        yield return new PatchPolicyHandler(new RegistryWuPolicyStore(), protection);
    }
}
