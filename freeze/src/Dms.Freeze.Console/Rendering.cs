using System.Globalization;
using System.Text;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Console;

/// <summary>Plain text rendering of engine results. Nothing here ever prints a secret (the console never asks for the recovery key).</summary>
internal static class Rendering
{
    public static string Wire(RequestedMode mode) => FreezeJson.Serialize(mode).Trim('"');

    public static string Wire(EffectiveState state) => FreezeJson.Serialize(state).Trim('"');

    public static string Timestamp(DateTimeOffset value) =>
        value.ToUniversalTime().ToString("yyyy-MM-dd HH:mm:ss 'UTC'", CultureInfo.InvariantCulture);

    public static string Tri(bool? value) => value switch { true => "yes", false => "no", null => "unknown" };

    private static string Size(double? megabytes) => megabytes is null ? "?" : $"{megabytes.Value.ToString("0.#", CultureInfo.InvariantCulture)} MB";

    /// <summary>The human readable status screen.</summary>
    public static void Status(TextWriter writer, ProtectionReport report, HelloResult? hello = null)
    {
        EngineInfo engine = report.Engine;
        writer.WriteLine($"DMS Freeze engine {engine.Version ?? "?"} (API {engine.ApiVersion?.ToString(CultureInfo.InvariantCulture) ?? "?"}), install {engine.InstallId ?? "?"}, operating mode {engine.OperatingMode ?? "?"}");
        writer.WriteLine($"Collected          : {Timestamp(report.CollectedAt)}");
        writer.WriteLine($"Provider           : {report.ActiveProvider ?? "none"}");
        writer.WriteLine($"Requested mode     : {(report.RequestedMode is { } mode ? Wire(mode) : "none yet")}");
        writer.WriteLine($"Protection (now)   : {Wire(report.EffectiveState)}");

        if (report.Pending is { } pending)
        {
            writer.WriteLine($"At next restart    : {Wire(pending.Mode)} ({pending.Reason})");
        }

        writer.WriteLine($"Restart required   : {(report.RestartRequired ? "yes" : "no")}");
        if (report.ThawRestartsRemaining is { } remaining)
        {
            writer.WriteLine($"Thawed restarts    : {remaining} left");
        }

        if (report.Maintenance is { } maintenance)
        {
            writer.WriteLine($"Maintenance        : {maintenance.Id}, phase {FreezeJson.Serialize(maintenance.Phase).Trim('"')}, deadline {Timestamp(maintenance.DeadlineAt)}, tasks {maintenance.TasksCompleted}/{maintenance.TasksTotal}");
            if (!string.IsNullOrEmpty(maintenance.LastError))
            {
                writer.WriteLine($"                     last error: {maintenance.LastError}");
            }
        }

        foreach (VolumeReport volume in report.Volumes)
        {
            writer.WriteLine($"Volume {volume.Volume,-12}: protected now {Tri(volume.ProtectedCurrent)}, at next restart {Tri(volume.ProtectedNext)}");
        }

        if (report.Overlay is { } overlay)
        {
            writer.WriteLine($"Overlay            : {overlay.Type ?? "?"}, {Size(overlay.UsedMb)} of {(overlay.MaxSizeMb is { } max ? max + " MB" : "?")} used, status {FreezeJson.Serialize(overlay.Status).Trim('"')}");
        }

        writer.WriteLine($"Exclusions         : {report.Exclusions.Files.Count} file/folder, {report.Exclusions.Registry.Count} registry");

        CompatibilityReport compatibility = report.Compatibility;
        if (compatibility.OsCaption is not null)
        {
            writer.WriteLine($"Windows            : {compatibility.OsCaption} (edition {compatibility.EditionId ?? "?"}, build {compatibility.Build ?? "?"})");
        }

        if (report.Events.Count > 0)
        {
            writer.WriteLine($"Unreported events  : {report.Events.Count} (see 'dmsfreeze events')");
        }

        foreach (ReportError error in report.Errors)
        {
            writer.WriteLine($"{(error.Severity == EventSeverity.Critical ? "CRITICAL" : "Warning")}: [{error.Code}] {error.Message}");
        }

        if (hello is { PasswordConfigured: true })
        {
            writer.WriteLine("Local console password is set.");
        }
    }

    public static void Preflight(TextWriter writer, IEnumerable<PreflightCheck> checks)
    {
        foreach (PreflightCheck check in checks)
        {
            string mark = check.Status switch { "pass" => "ok  ", "warn" => "warn", _ => "FAIL" };
            writer.WriteLine($"[{mark}] {check.Check}: {check.Detail}");
        }
    }

    public static void Events(TextWriter writer, IEnumerable<EventListItem> items)
    {
        int count = 0;
        foreach (EventListItem item in items)
        {
            count++;
            EngineEvent e = item.Event;
            string severity = e.Severity switch { EventSeverity.Critical => "CRIT", EventSeverity.Warning => "warn", _ => "info" };
            writer.WriteLine($"{Timestamp(e.OccurredAt)} {severity} {e.Type}{(item.Acked ? string.Empty : " *")}{Details(e.Details)}");
        }

        if (count == 0)
        {
            writer.WriteLine("No events.");
        }
        else
        {
            writer.WriteLine("(* = not yet delivered to the DMS server)");
        }
    }

    private static string Details(IReadOnlyDictionary<string, object?> details)
    {
        if (details.Count == 0)
        {
            return string.Empty;
        }

        var builder = new StringBuilder("  ");
        foreach ((string key, object? value) in details.Take(6))
        {
            string text = value switch
            {
                null => "null",
                System.Text.Json.JsonElement element => element.ToString(),
                _ => Convert.ToString(value, CultureInfo.InvariantCulture) ?? string.Empty,
            };
            if (text.Length > 80)
            {
                text = text[..77] + "...";
            }

            builder.Append(key).Append('=').Append(text.Replace('\n', ' ')).Append(' ');
        }

        return builder.ToString().TrimEnd();
    }

    /// <summary>What happened to the restart that accompanied a command.</summary>
    public static string Restart(RestartOutcome restart, bool restartRequired)
    {
        if (restart.Scheduled)
        {
            return restart.Via == "provider"
                ? "The write filter's safe restart was started."
                : $"A restart is scheduled in {restart.DelaySeconds ?? 0} seconds (cancel it with 'dmsfreeze restart cancel').";
        }

        return restart.DeferredReason switch
        {
            "users_signed_in" => "The restart will happen when the last user has signed out.",
            "restart_loop_guard" => "No restart was scheduled: the engine already restarted several times in the last hour (restart loop guard). Use 'dmsfreeze restart --force' to override.",
            "executor_unavailable" => "No restart could be scheduled: this engine has no way to restart the computer.",
            "failed" => $"The restart could not be scheduled: {restart.Error ?? "unknown reason"}.",
            _ => restartRequired
                ? "A restart is needed to apply this. Run 'dmsfreeze restart' when convenient."
                : "No restart is needed.",
        };
    }
}
