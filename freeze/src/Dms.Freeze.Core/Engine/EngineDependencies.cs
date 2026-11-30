using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Persistence;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Core.Engine;

/// <summary>Tunables of the engine. The defaults are the production values.</summary>
public sealed class FreezeEngineOptions
{
    /// <summary>Reboot-loop guard: at most this many engine requested restarts per <see cref="RestartGuardWindow"/>.</summary>
    public int MaxRestartsPerWindow { get; init; } = 4;

    public TimeSpan RestartGuardWindow { get; init; } = TimeSpan.FromMinutes(60);

    /// <summary>How long a provider state read is reused for status calls.</summary>
    public TimeSpan ProviderStateCacheDuration { get; init; } = TimeSpan.FromSeconds(5);

    /// <summary>How long BitLocker status is reused (it spawns PowerShell).</summary>
    public TimeSpan BitLockerCacheDuration { get; init; } = TimeSpan.FromMinutes(10);

    public int MaxRecentCommands { get; init; } = 512;

    public TimeSpan CommandRetention { get; init; } = TimeSpan.FromDays(14);

    public int MinMaintenanceMinutes { get; init; } = 1;

    public int MaxMaintenanceMinutes { get; init; } = 1440;

    public int MaxThawRestarts { get; init; } = 50;

    /// <summary>Two boot times closer than this are the same boot (clock jitter); further apart is a new boot.</summary>
    public TimeSpan BootTimeTolerance { get; init; } = TimeSpan.FromSeconds(20);

    /// <summary>A pending "restart when nobody is signed in" intent is dropped after this long.</summary>
    public TimeSpan PendingRestartExpiry { get; init; } = TimeSpan.FromHours(24);
}

/// <summary>Restricts ordinary interactive use while the mode is <c>thawed_locked</c> (or a maintenance session locks users).</summary>
public interface ISessionRestrictor
{
    /// <summary>Applies the restriction idempotently. Administrators are never touched. Returns what was done.</summary>
    Task<RestrictionResult> EnforceAsync(SessionRestrictionContext context, CancellationToken cancellationToken);

    /// <summary>Restores everything <see cref="EnforceAsync"/> changed.</summary>
    Task<RestrictionResult> RestoreAsync(SessionRestrictionContext context, CancellationToken cancellationToken);
}

/// <summary>Mutable bookkeeping the restrictor persists through the engine (originals to restore).</summary>
public sealed class SessionRestrictionContext
{
    public SessionRestrictionState? State { get; set; }

    public string Reason { get; init; } = "thawed_locked";
}

/// <summary>What a restriction pass did.</summary>
public sealed record RestrictionResult(int SessionsAffected, bool Changed, string? Error);

/// <summary>Diffs installed programs, services, drivers and autorun entries for <c>audit_only</c>.</summary>
public interface IChangeAuditor
{
    /// <summary>Takes a snapshot, compares it with the persisted one and returns the differences (empty on the first run).</summary>
    Task<IReadOnlyList<AuditChange>> RunAsync(CancellationToken cancellationToken);
}

/// <summary>One detected change.</summary>
public sealed record AuditChange(string Category, string Change, string Name, string? Detail);

/// <summary>Everything the engine needs from the outside world. Production wires real implementations; tests wire fakes.</summary>
public sealed class EngineDependencies
{
    public required IClock Clock { get; init; }

    public required IProcessRunner ProcessRunner { get; init; }

    public required IRegistryAccess Registry { get; init; }

    public required IFileSystem FileSystem { get; init; }

    public required IPlatform Platform { get; init; }

    public required ISystemInfo SystemInfo { get; init; }

    /// <summary>Providers in preference order: UWF first, then native.</summary>
    public required IReadOnlyList<IProtectionProvider> Providers { get; init; }

    public required EngineLayout Layout { get; init; }

    public required ISecretProtector SecretProtector { get; init; }

    public IFileSecurity FileSecurity { get; init; } = new Platform.NullFileSecurity();

    public IRestartExecutor? RestartExecutor { get; init; }

    public ISessionEnumerator? Sessions { get; init; }

    /// <summary><c>null</c>: <c>thawed_locked</c> is not supported by this build and is rejected with <c>invalid_request</c>.</summary>
    public ISessionRestrictor? SessionRestrictor { get; init; }

    /// <summary><c>null</c>: <c>audit_only</c> is not supported by this build and is rejected with <c>invalid_request</c>.</summary>
    public IChangeAuditor? ChangeAuditor { get; init; }

    /// <summary>
    /// What the service found when it attached the state space before the engine started (PHASE6_DESIGN.md section 5). <c>unavailable</c> makes the
    /// engine fail closed: it does not touch the (dangling) state directories and refuses every change.
    /// </summary>
    public Providers.Native.StateSpaceInfo? StateSpace { get; init; }

    public string Version { get; init; } = "0.1.0";

    public FreezeEngineOptions Options { get; init; } = new();

    /// <summary>Returns the last lines of the engine log for diagnostics (the service wires its file logger here).</summary>
    public Func<int, IReadOnlyList<string>>? LogTail { get; init; }
}
