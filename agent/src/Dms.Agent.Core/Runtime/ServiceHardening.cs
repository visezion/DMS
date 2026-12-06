using System.Security.AccessControl;
using System.Security.Principal;

namespace Dms.Agent.Core.Runtime;

/// <summary>
/// The service security descriptor of the agent. SYSTEM and local Administrators keep full control (the installer, the updater and
/// <c>uninstall_agent</c> need it); every other principal (interactive users, service accounts, authenticated users) may only query the
/// service. A standard user can therefore neither stop, pause, reconfigure nor delete it.
/// <para>
/// Honest limit: a local administrator can still stop the service, change its descriptor, kill the process or delete the files; no user-mode
/// design prevents that. The agent detects and reports it instead: a gap in the heartbeats (the server alerts on missed check-ins), a
/// <c>agent_gap</c> security event when the agent starts again after an unexplained stop, and integrity findings.
/// </para>
/// </summary>
public static class ServiceSecurity
{
    // SY: SYSTEM. BA: Administrators. IU: interactive users. SU: service logon users. Rights: CC query config, DC change config, LC query status,
    // SW enumerate dependents, RP start, WP stop, DT pause, LO interrogate, CR user control, SD delete, RC read control, WD change permissions, WO change owner.
    public const string Sddl =
        "D:(A;;CCLCSWRPWPDTLOCRRC;;;SY)(A;;CCDCLCSWRPWPDTLOCRSDRCWDWO;;;BA)(A;;CCLCSWLOCRRC;;;IU)(A;;CCLCSWLOCRRC;;;SU)";

    /// <summary>The rights a service access mask must NOT grant to non-administrators: start, stop, pause, change config, delete, change permissions or owner.</summary>
    internal const int ForbiddenForUsers = 0x0010 /* RP start */ | 0x0020 /* WP stop */ | 0x0040 /* DT pause */ | 0x0002 /* DC change config */
        | 0x00010000 /* SD delete */ | 0x00040000 /* WD */ | 0x00080000 /* WO */;

    /// <summary>The <c>sc.exe</c> arguments that set the descriptor of <paramref name="serviceName"/>.</summary>
    public static string BuildSdsetArguments(string serviceName) => $"sdset \"{serviceName.Replace("\"", string.Empty)}\" \"{Sddl}\"";

    /// <summary>Parses the descriptor and lists, per well-known SID, the access mask it grants (tests verify the policy without touching any service).</summary>
    public static IReadOnlyDictionary<string, int> ParseAllowedMasks(string sddl = Sddl)
    {
        var descriptor = new RawSecurityDescriptor(sddl);
        var masks = new Dictionary<string, int>(StringComparer.Ordinal);
        foreach (CommonAce ace in descriptor.DiscretionaryAcl!.OfType<CommonAce>().Where(a => a.AceType == AceType.AccessAllowed))
        {
            masks[ace.SecurityIdentifier.Value] = masks.GetValueOrDefault(ace.SecurityIdentifier.Value) | ace.AccessMask;
        }

        return masks;
    }

    /// <summary>Applies the descriptor with <c>sc.exe sdset</c> (the agent runs as LocalSystem). The runner is injected: tests never run it.</summary>
    public static async Task<Dictionary<string, object?>> ApplyAsync(
        Func<string, string, CancellationToken, Task<(int ExitCode, string StdOut, string StdErr)>> runner,
        string serviceName,
        CancellationToken cancellationToken)
    {
        var result = await runner("sc.exe", BuildSdsetArguments(serviceName), cancellationToken);
        return new Dictionary<string, object?>
        {
            ["service"] = serviceName,
            ["success"] = result.ExitCode == 0,
            ["exit_code"] = result.ExitCode,
            ["stderr"] = result.StdErr.Length <= 256 ? result.StdErr : result.StdErr[..256],
        };
    }
}

/// <summary>Notices that the agent was not running for a while (stopped, killed or the machine was off) when it starts again.</summary>
public static class HeartbeatGapDetector
{
    /// <summary>The unexplained gap since the last heartbeat, or <c>null</c> when it is within normal limits (at least 5 minutes, or three check-in intervals).</summary>
    public static TimeSpan? Evaluate(DateTimeOffset? lastHeartbeat, DateTimeOffset now, int checkinIntervalSeconds)
    {
        if (lastHeartbeat is null)
        {
            return null;
        }

        TimeSpan gap = now - lastHeartbeat.Value;
        TimeSpan allowed = TimeSpan.FromSeconds(Math.Max(300, 3 * Math.Max(1, checkinIntervalSeconds)));
        return gap > allowed ? gap : null;
    }
}
