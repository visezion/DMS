using Dms.Agent.Core.Backup;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Power;

/// <summary>
/// <c>power_prepare</c> (<c>dms.power-prepare.v1</c>): check / apply / undo of everything a PC needs to wake from "off" on a Wake-on-LAN packet.
/// The result is the <c>dms.power-readiness.v1</c> report; failures of single items are inside it, the job fails only for a bad payload.
/// Unknown payload fields (such as a retired <c>wake_timers</c>) are ignored. The BIOS password arrives only sealed and is never logged.
/// </summary>
public sealed class PowerPrepareHandler(PowerPreparer preparer) : IJobHandler
{
    public const string Type = "power_prepare";

    public string JobType => Type;

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        PowerPrepareRequest request;
        try
        {
            request = Parse(PayloadReader.From(envelope));
        }
        catch (PayloadException ex)
        {
            return ("failed", 1, new Dictionary<string, object?> { ["error_code"] = "invalid_request", ["message"] = ex.Message });
        }

        Dictionary<string, object?> report = await preparer.RunAsync(request, envelope.DeviceId, cancellationToken).ConfigureAwait(false);
        return ("success", 0, report);
    }

    internal static PowerPrepareRequest Parse(PayloadReader payload)
    {
        string mode = (payload.GetString("mode") ?? string.Empty).ToLowerInvariant();
        if (mode is not ("check" or "apply" or "undo"))
        {
            throw new PayloadException("'mode' must be check, apply or undo.");
        }

        PayloadReader? bios = payload.GetObject("bios");
        string? sealedPassword = bios?.GetString("password_sealed");
        return new PowerPrepareRequest
        {
            Mode = mode,
            Nic = payload.GetBool("nic") ?? true,
            FastStartupOff = payload.GetBool("fast_startup_off") ?? true,
            BiosEnable = bios?.GetBool("enable") ?? false,
            BiosPasswordSealed = string.IsNullOrWhiteSpace(sealedPassword) ? null : sealedPassword,
        };
    }
}

/// <summary>Wires the power module: the job handler, and the re-apply at agent start for prepared PCs (frozen PCs lose registry changes at every restart).</summary>
public sealed class PowerRuntime
{
    private int _started;

    public PowerRuntime(PowerPlatform platform)
    {
        Preparer = new PowerPreparer(platform);
        StateFile = platform.Store.FilePath;
    }

    /// <summary>Where the undo and desired state lives (inside the agent state folder that survives Freeze).</summary>
    public string StateFile { get; }

    public PowerPreparer Preparer { get; }

    public IJobHandler Handler => new PowerPrepareHandler(Preparer);

    public static PowerRuntime CreateDefault(ProtectionRuntime runtime)
    {
        string stateDirectory = runtime.Paths.AgentStateDirectory;
        var keys = new FileBackupKeyStore(Path.Combine(stateDirectory, "backup"), runtime.HardenDirectory);
        return new PowerRuntime(new PowerPlatform
        {
            Nics = new WindowsNicPowerApi(),
            Registry = new WindowsPowerRegistry(),
            Wmi = new WindowsWmi(),
            Store = new PowerStateStore(Path.Combine(stateDirectory, "power"), runtime.HardenDirectory),
            LoadKey = keys.LoadPrivate,
            EnsureKey = keys.EnsureKey,
            Clock = runtime.Clock,
            Log = runtime.Log,
            FreezeActive = async ct =>
            {
                ProtectionSnapshot s = await runtime.Reports.GetSnapshotAsync(TimeSpan.FromMinutes(5), ct).ConfigureAwait(false);
                return s.EngineInstalled && (s.ProtectedInCurrentSession || s.AnyVolumeProtectedNext == true);
            },
        });
    }

    /// <summary>Once per process, in the background: re-applies the Windows-side values of a prepared PC. Never throws.</summary>
    public void Start()
    {
        if (Interlocked.Exchange(ref _started, 1) == 1)
        {
            return;
        }

        _ = Task.Run(() => ReapplyNow());
    }

    /// <summary>The synchronous body of <see cref="Start"/> (tests call it).</summary>
    public int ReapplyNow()
    {
        try
        {
            return Preparer.Reapply();
        }
        catch (Exception)
        {
            return 0; // a failed re-apply must never cost the agent anything
        }
    }
}
