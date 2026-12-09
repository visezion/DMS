using System.Runtime.InteropServices;
using System.Text.RegularExpressions;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protocol;
using Microsoft.Win32;

namespace Dms.Agent.Core.Jobs.Handlers;

/// <summary>The current domain/workgroup membership of this machine.</summary>
/// <param name="Joined">True when the machine is a member of a domain.</param>
/// <param name="Name">The domain name (when joined) or the workgroup name, or null when unknown.</param>
public sealed record JoinState(bool Joined, string? Name);

/// <summary>Everything <c>domain_leave</c> needs from Windows. Tests substitute a fake; the real API is never called from tests.</summary>
public interface IDomainMembership
{
    JoinState GetJoinState();

    bool IsDomainController();

    /// <summary>NetUnjoinDomain(null, null, null, <paramref name="options"/>). Returns the Win32 error (0 = success).</summary>
    int Unjoin(int options);

    /// <summary>Makes the machine a member of the workgroup. Returns the Win32 error (0 = success).</summary>
    int JoinWorkgroup(string workgroup);
}

internal sealed class WindowsDomainMembership : IDomainMembership
{
    private const int NetSetupWorkgroupName = 2;
    private const int NetSetupDomainName = 3;

    [DllImport("netapi32.dll", CharSet = CharSet.Unicode)]
    private static extern int NetGetJoinInformation(string? server, out IntPtr name, out int status);

    [DllImport("netapi32.dll")]
    private static extern int NetApiBufferFree(IntPtr buffer);

    [DllImport("netapi32.dll", CharSet = CharSet.Unicode)]
    private static extern int NetUnjoinDomain(string? server, string? account, string? password, int options);

    [DllImport("netapi32.dll", CharSet = CharSet.Unicode)]
    private static extern int NetJoinDomain(string? server, string domain, string? accountOu, string? account, string? password, int options);

    public JoinState GetJoinState()
    {
        int rc = NetGetJoinInformation(null, out IntPtr buffer, out int status);
        if (rc != 0)
        {
            throw new InvalidOperationException($"NetGetJoinInformation failed with Win32 error {rc}");
        }

        try
        {
            string? name = buffer == IntPtr.Zero ? null : Marshal.PtrToStringUni(buffer);
            return new JoinState(status == NetSetupDomainName, status is NetSetupDomainName or NetSetupWorkgroupName ? name : null);
        }
        finally
        {
            if (buffer != IntPtr.Zero)
            {
                NetApiBufferFree(buffer);
            }
        }
    }

    public bool IsDomainController()
    {
        using RegistryKey? key = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Control\ProductOptions");
        return string.Equals(key?.GetValue("ProductType") as string, "LanmanNT", StringComparison.OrdinalIgnoreCase);
    }

    public int Unjoin(int options) => NetUnjoinDomain(null, null, null, options);

    public int JoinWorkgroup(string workgroup) => NetJoinDomain(null, workgroup, null, null, null, 0);
}

/// <summary>
/// <c>domain_leave</c>: makes this machine leave its AD domain and become a workgroup member, without domain credentials (the server deletes
/// the AD computer account itself). It does not restart: the later <c>uninstall_agent</c> restarts the PC.
/// </summary>
public sealed class DomainLeaveHandler : IJobHandler
{
    private static readonly Regex WorkgroupPattern = new("^[A-Za-z0-9-]{1,15}$", RegexOptions.Compiled);

    private readonly IProtectionStateSource? _protectionState;
    private readonly IDomainMembership _membership;

    public DomainLeaveHandler(IProtectionStateSource? protectionState)
        : this(protectionState, new WindowsDomainMembership())
    {
    }

    public DomainLeaveHandler(IProtectionStateSource? protectionState, IDomainMembership membership)
    {
        _protectionState = protectionState;
        _membership = membership;
    }

    public string JobType => "domain_leave";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        if (_membership is WindowsDomainMembership && !RuntimeInformation.IsOSPlatform(OSPlatform.Windows))
        {
            return Fail("unsupported_platform", "domain_leave supports Windows endpoints only");
        }

        string workgroup = AgentUninstallAuthorization.ReadString(envelope.Payload, "workgroup").Trim();
        if (workgroup.Length == 0)
        {
            workgroup = "WORKGROUP";
        }

        if (!WorkgroupPattern.IsMatch(workgroup))
        {
            return Fail("invalid_request", "workgroup must be 1-15 characters: letters, digits and hyphens only.");
        }

        string expectedDomain = AgentUninstallAuthorization.ReadString(envelope.Payload, "expected_domain").Trim();

        // While the system volume is protected in this session, the unjoin would be undone at the next restart.
        IProtectionStateSource protectionState = _protectionState ?? ProtectionRuntime.Default.Reports;
        ProtectionSnapshot snapshot = await protectionState.GetSnapshotAsync(TimeSpan.Zero, cancellationToken);
        if (snapshot.SystemVolumeChangesDiscarded)
        {
            return ("failed", 1, new Dictionary<string, object?>
            {
                ["error_code"] = "state_conflict",
                ["message"] = "The device is protected in the current session: leaving the domain would be reverted at the next restart. Thaw the device (and restart it) first.",
                ["effective_state"] = ProtectionStatusHandler.EffectiveStateName(snapshot.EffectiveState),
            });
        }

        JoinState state;
        try
        {
            state = _membership.GetJoinState();
        }
        catch (Exception ex)
        {
            return Fail("join_state_unknown", ex.Message);
        }

        if (!state.Joined)
        {
            return ("success", 0, new Dictionary<string, object?>
            {
                ["already_workgroup"] = true,
                ["previous_domain"] = null,
                ["workgroup"] = state.Name,
                ["restart_required"] = false,
            });
        }

        if (_membership.IsDomainController())
        {
            return Fail("is_domain_controller", "This machine is a domain controller and cannot leave the domain.");
        }

        if (expectedDomain.Length > 0 && !DomainMatches(expectedDomain, state.Name))
        {
            return Fail("domain_mismatch", $"This PC is joined to '{state.Name}', not to the expected domain '{expectedDomain}'.");
        }

        // fUnjoinOptions = 0: the AD computer account is not touched here (no domain credentials are needed).
        int error = _membership.Unjoin(0);
        if (error != 0)
        {
            return ("failed", 1, new Dictionary<string, object?>
            {
                ["error_code"] = "unjoin_failed",
                ["win32_error"] = error,
                ["message"] = $"NetUnjoinDomain failed with Win32 error {error}.",
            });
        }

        bool workgroupSet = false;
        string? current = null;
        try
        {
            current = _membership.GetJoinState().Name;
        }
        catch (Exception)
        {
            // Unknown: set the workgroup below.
        }

        if (string.Equals(current, workgroup, StringComparison.OrdinalIgnoreCase))
        {
            workgroupSet = true;
        }
        else
        {
            try
            {
                workgroupSet = _membership.JoinWorkgroup(workgroup) == 0;
            }
            catch (Exception)
            {
                workgroupSet = false;
            }
        }

        return ("success", 0, new Dictionary<string, object?>
        {
            ["previous_domain"] = state.Name,
            ["workgroup"] = workgroup,
            ["already_workgroup"] = false,
            ["restart_required"] = true,
            ["workgroup_set"] = workgroupSet,
        });
    }

    private static bool DomainMatches(string expected, string? actual)
    {
        if (string.IsNullOrEmpty(actual))
        {
            return false;
        }

        // The join information carries the NetBIOS or DNS name: accept either form of the expected domain.
        string expectedFirst = expected.Split('.')[0];
        string actualFirst = actual.Split('.')[0];
        return string.Equals(expected, actual, StringComparison.OrdinalIgnoreCase)
            || string.Equals(expectedFirst, actualFirst, StringComparison.OrdinalIgnoreCase)
            && (!expected.Contains('.') || !actual.Contains('.'));
    }

    private static (string Status, int ExitCode, object? Result) Fail(string code, string message) =>
        ("failed", 1, new Dictionary<string, object?> { ["error_code"] = code, ["message"] = message });
}
