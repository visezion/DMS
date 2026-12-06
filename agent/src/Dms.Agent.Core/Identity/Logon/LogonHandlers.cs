using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Patch;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Identity.Logon;

/// <summary>Job type names of the DMS Identity Agent lifecycle (contract section 5).</summary>
public static class LogonJobTypes
{
    public const string Install = "identity_logon_install";
    public const string Configure = "identity_logon_configure";
    public const string Uninstall = "identity_logon_uninstall";
    public const string Status = "identity_logon_status";

    public static bool IsLogonJob(string? jobType) =>
        jobType is Install or Configure or Uninstall or Status;
}

/// <summary>
/// Shared part of the handlers: the freeze rule. A change made on a protected (frozen) PC is discarded at the next restart, which would leave the sign-in
/// screen and the server out of step, so install, configure and uninstall are refused (with a clear error, not deferred) unless a maintenance (thaw) session is active.
/// </summary>
public abstract class LogonHandlerBase(LogonLifecycle lifecycle, IProtectionStateSource? protection) : IJobHandler
{
    protected LogonLifecycle Lifecycle { get; } = lifecycle;

    public abstract string JobType { get; }

    protected virtual bool ChangesDevice => true;

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        if (ChangesDevice && protection is not null)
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
                return Failed(decision.Code ?? PatchGuard.FrozenSession,
                    "This device is protected, so the sign-in component was not changed: the change would be discarded at the next restart. Run the job inside a protection maintenance (thaw) window.");
            }
        }

        PayloadReader payload;
        try
        {
            payload = PayloadReader.From(envelope);
            return await RunAsync(payload, cancellationToken).ConfigureAwait(false);
        }
        catch (Exception ex) when (ex is PayloadException or LogonStepException)
        {
            return Failed(ex is LogonStepException step ? step.Code : "E_PAYLOAD", ex.Message);
        }
    }

    protected abstract Task<(string Status, int ExitCode, object? Result)> RunAsync(PayloadReader payload, CancellationToken cancellationToken);

    protected static (string, int, object?) Failed(string code, string message) => IdentityJobSupport.Failed(code, message);
}

/// <summary>
/// <c>identity_logon_install</c>: payload <c>version</c>, <c>package_url</c>, <c>sha256</c>, optional <c>signature</c> (and <c>file_name</c>, which the signature covers).
/// Downloads under the agent's download rules, checks every file against the package manifest, switches the version, starts the service, registers the
/// provider once the service is healthy, and rolls back to the previous version on any failure.
/// </summary>
public sealed class LogonInstallHandler(LogonLifecycle lifecycle, IProtectionStateSource? protection = null) : LogonHandlerBase(lifecycle, protection)
{
    public override string JobType => LogonJobTypes.Install;

    protected override Task<(string Status, int ExitCode, object? Result)> RunAsync(PayloadReader payload, CancellationToken cancellationToken) =>
        Lifecycle.InstallAsync(
            payload.RequireString("version").Trim(),
            payload.RequireString("package_url").Trim(),
            payload.RequireString("sha256").Trim(),
            payload.GetString("signature") ?? payload.GetString("package_signature"),
            payload.GetString("file_name"),
            cancellationToken);
}

/// <summary>
/// <c>identity_logon_configure</c>: payload <c>bridges</c>, <c>bridge_ca_pem</c>, <c>bridge_timeout_ms</c>, <c>on_bridge_unavailable</c> (legacy: native or deny), optional <c>sign_in_availability</c> (deny, offline_grace, native; default deny) with <c>offline_grace_hours</c> (1 to 720, default 24), <c>tile_label</c>,
/// <c>tile_help</c>, <c>netbios_domain</c>, <c>realm</c>, optional <c>university_only</c> (bool, default false: the tile hides every other Windows sign-in option). Validated, then written atomically to <c>config.json</c> (SYSTEM and Administrators only).
/// </summary>
public sealed class LogonConfigureHandler(LogonLifecycle lifecycle, IProtectionStateSource? protection = null) : LogonHandlerBase(lifecycle, protection)
{
    public override string JobType => LogonJobTypes.Configure;

    protected override Task<(string Status, int ExitCode, object? Result)> RunAsync(PayloadReader payload, CancellationToken cancellationToken) =>
        Lifecycle.ConfigureAsync(LogonConfig.FromPayload(payload), cancellationToken);
}

/// <summary><c>identity_logon_uninstall</c>: payload <c>reason</c>, optional <c>remove_config</c> (default false: the configuration is kept).</summary>
public sealed class LogonUninstallHandler(LogonLifecycle lifecycle, IProtectionStateSource? protection = null) : LogonHandlerBase(lifecycle, protection)
{
    public override string JobType => LogonJobTypes.Uninstall;

    protected override Task<(string Status, int ExitCode, object? Result)> RunAsync(PayloadReader payload, CancellationToken cancellationToken) =>
        Lifecycle.UninstallAsync(payload.GetBool("remove_config") ?? false, cancellationToken);
}

/// <summary><c>identity_logon_status</c>: reports the health now (including a short reachability probe of the first bridge). Read-only, so it is also allowed on a frozen PC.</summary>
public sealed class LogonStatusHandler(LogonLifecycle lifecycle) : LogonHandlerBase(lifecycle, null)
{
    public override string JobType => LogonJobTypes.Status;

    protected override bool ChangesDevice => false;

    protected override async Task<(string Status, int ExitCode, object? Result)> RunAsync(PayloadReader payload, CancellationToken cancellationToken) =>
        ("success", 0, new Dictionary<string, object?> { ["identity_logon"] = await Lifecycle.Status.CollectAsync(probeBridge: true, cancellationToken).ConfigureAwait(false) });
}

/// <summary>
/// The Identity Agent part of the agent: the four job handlers, the status for the inventory, and the crash-loop watch. <see cref="Tick"/> runs at start and
/// every <see cref="TickInterval"/>, only when the component is installed, so a PC without it never touches the registry, the service manager or the event log.
/// </summary>
public sealed class LogonRuntime : IDisposable
{
    public static readonly TimeSpan TickInterval = TimeSpan.FromMinutes(10);

    private static LogonRuntime? _current;
    private readonly bool _timerEnabled;
    private Timer? _timer;

    public LogonRuntime(LogonLifecycle lifecycle, IProtectionStateSource? protection = null, bool timerEnabled = true)
    {
        Lifecycle = lifecycle;
        _timerEnabled = timerEnabled;
        Handlers =
        [
            new LogonInstallHandler(lifecycle, protection),
            new LogonConfigureHandler(lifecycle, protection),
            new LogonUninstallHandler(lifecycle, protection),
            new LogonStatusHandler(lifecycle),
        ];
    }

    public LogonLifecycle Lifecycle { get; }

    public IReadOnlyList<IJobHandler> Handlers { get; }

    /// <summary>The runtime of the running agent (the inventory reads its status); null until one is created.</summary>
    public static LogonRuntime? Current => _current;

    public static LogonRuntime CreateDefault(IProtectionStateSource? protection, Action<string, string>? securityEvent = null)
    {
        var runtime = new LogonRuntime(new LogonLifecycle(LogonPaths.FromEnvironment(), LogonPlatform.CreateDefault(), securityEvent), protection);
        _current = runtime;
        return runtime;
    }

    /// <summary>The <c>identity_logon</c> object for the inventory, or null when the component was never installed on this PC.</summary>
    public static Dictionary<string, object?>? InventorySection()
    {
        LogonRuntime? runtime = _current;
        if (runtime is null || runtime.Lifecycle.State.Load().Version is null)
        {
            return null;
        }

        return runtime.Lifecycle.Status.Cached();
    }

    public void Start()
    {
        if (_timerEnabled)
        {
            _timer ??= new Timer(_ => Tick().GetAwaiter().GetResult(), null, TimeSpan.Zero, TickInterval);
        }
    }

    /// <summary>Checks for a crash loop and refreshes the status snapshot. Never throws.</summary>
    public async Task Tick()
    {
        try
        {
            if (Lifecycle.State.Load().Version is null)
            {
                return;
            }

            await Lifecycle.EvaluateCrashLoopAsync(CancellationToken.None).ConfigureAwait(false);
            await Lifecycle.Status.CollectAsync(probeBridge: true, CancellationToken.None).ConfigureAwait(false);
        }
        catch (Exception)
        {
            // Watching must never take the agent down; the next tick tries again.
        }
    }

    public void Dispose()
    {
        _timer?.Dispose();
        _timer = null;
    }
}
