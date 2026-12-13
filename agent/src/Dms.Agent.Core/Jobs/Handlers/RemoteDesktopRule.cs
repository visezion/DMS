using System.Net;
using System.Text.Json;
using Microsoft.Win32;

namespace Dms.Agent.Core.Jobs.Handlers;

/// <summary>The Remote Desktop registry values the rule reads and writes. The real one is the 64-bit HKLM view; tests use a fake.</summary>
public interface IRemoteDesktopRegistry
{
    /// <summary>fDenyTSConnections under HKLM\SYSTEM\CurrentControlSet\Control\Terminal Server, or null when absent.</summary>
    int? Deny { get; }

    /// <summary>fDenyTSConnections set by Group Policy (HKLM\SOFTWARE\Policies\Microsoft\Windows NT\Terminal Services); it wins over <see cref="Deny"/>.</summary>
    int? PolicyDeny { get; }

    /// <summary>The port Remote Desktop listens on (WinStations\RDP-Tcp PortNumber), or null when absent.</summary>
    int? Port { get; }

    void SetDeny(int value);
}

/// <summary>
/// Policy rule "remote_desktop": Remote Desktop on or off, and reachable. Turning it on only in the registry left PCs on a Public network
/// unreachable (found on a lab PC: listening on 3389, every connection dropped by Windows Firewall). So "on" also keeps two DMS firewall
/// rules (TCP and UDP, the PC's real RDP port, every profile) that let in only the addresses in <c>allow_from</c> (default: the PC's own
/// subnet). "Off" sets fDenyTSConnections=1 and deletes those rules. Windows' own "Remote Desktop" rules are never touched.
/// Compliant only when the registry value and the DMS rules are really in place.
/// </summary>
public sealed class RemoteDesktopRule
{
    public const string TcpRuleName = "DMS Remote Desktop (TCP-In)";
    public const string UdpRuleName = "DMS Remote Desktop (UDP-In)";
    public const int DefaultPort = 3389;
    public const int MaxAllowFrom = 32;

    private readonly Func<string, string, CancellationToken, Task<(int ExitCode, string StdOut, string StdErr)>> _run;
    private readonly IRemoteDesktopRegistry _registry;

    public RemoteDesktopRule(Func<string, string, CancellationToken, Task<(int ExitCode, string StdOut, string StdErr)>>? run = null, IRemoteDesktopRegistry? registry = null)
    {
        _run = run ?? ((file, args, ct) => ProcessRunner.RunAsync(file, args, ct));
        _registry = registry ?? new SystemRemoteDesktopRegistry();
    }

    public async Task<(bool Compliant, string Message)> ApplyAsync(JsonElement config, bool enforce, CancellationToken cancellationToken)
    {
        bool enabled = !config.TryGetProperty("enabled", out JsonElement enabledNode) || enabledNode.ValueKind != JsonValueKind.False;
        if (!TryReadAllowFrom(config, out string remoteIp, out string allowError))
        {
            return (false, "remote_desktop: " + allowError);
        }

        int port = _registry.Port is int p && p is > 0 and <= 65535 ? p : DefaultPort;
        if (enforce)
        {
            if (enabled)
            {
                if (_registry.Deny != 0)
                {
                    _registry.SetDeny(0);
                }

                foreach ((string name, string protocol) in Rules())
                {
                    bool exists = await RuleExistsAsync(name, cancellationToken);
                    string args = exists
                        ? $"advfirewall firewall set rule name=\"{name}\" new localport={port} remoteip={remoteIp} profile=any action=allow enable=yes"
                        : $"advfirewall firewall add rule name=\"{name}\" dir=in action=allow protocol={protocol} localport={port} remoteip={remoteIp} profile=any enable=yes";
                    var result = await _run("netsh", args, cancellationToken);
                    if (result.ExitCode != 0)
                    {
                        return (false, $"remote_desktop: the firewall rule \"{name}\" could not be {(exists ? "updated" : "added")} (netsh exit {result.ExitCode})");
                    }
                }
            }
            else
            {
                if (_registry.Deny != 1)
                {
                    _registry.SetDeny(1);
                }

                foreach ((string name, _) in Rules())
                {
                    if (await RuleExistsAsync(name, cancellationToken))
                    {
                        await _run("netsh", $"advfirewall firewall delete rule name=\"{name}\"", cancellationToken);
                    }
                }
            }
        }

        return await CheckAsync(enabled, port, remoteIp, cancellationToken);
    }

    private async Task<(bool Compliant, string Message)> CheckAsync(bool enabled, int port, string remoteIp, CancellationToken cancellationToken)
    {
        bool tcp = await RuleExistsAsync(TcpRuleName, cancellationToken);
        bool udp = await RuleExistsAsync(UdpRuleName, cancellationToken);
        if (enabled)
        {
            if (_registry.PolicyDeny == 1)
            {
                return (false, "remote_desktop: a Group Policy turns Remote Desktop off on this PC (Terminal Services fDenyTSConnections=1)");
            }

            if (_registry.Deny != 0)
            {
                return (false, "remote_desktop: Remote Desktop is still off (fDenyTSConnections is not 0)");
            }

            if (!tcp || !udp)
            {
                return (false, "remote_desktop: Remote Desktop is on, but the DMS firewall rule for it is missing, so other PCs cannot reach it");
            }

            return (true, $"remote_desktop: on, port {port}, firewall open for {remoteIp}");
        }

        if (_registry.Deny != 1 && _registry.PolicyDeny != 1)
        {
            return (false, "remote_desktop: Remote Desktop is still on");
        }

        if (tcp || udp)
        {
            return (false, "remote_desktop: Remote Desktop is off, but the DMS firewall rule for it is still there");
        }

        return (true, "remote_desktop: off");
    }

    private async Task<bool> RuleExistsAsync(string name, CancellationToken cancellationToken)
    {
        // netsh exits 0 when a rule of that name exists and 1 for "No rules match the specified criteria" (in any Windows language).
        var result = await _run("netsh", $"advfirewall firewall show rule name=\"{name}\"", cancellationToken);
        return result.ExitCode == 0;
    }

    private static IEnumerable<(string Name, string Protocol)> Rules()
    {
        yield return (TcpRuleName, "TCP");
        yield return (UdpRuleName, "UDP");
    }

    /// <summary>
    /// allow_from: the keyword "localsubnet" or IPv4/IPv6 addresses, CIDR blocks (prefix at least 1) and a-b ranges; default localsubnet.
    /// Returns the netsh remoteip value. "any" and /0 are refused: Remote Desktop open to every address is what this rule exists to avoid.
    /// </summary>
    public static bool TryReadAllowFrom(JsonElement config, out string remoteIp, out string error)
    {
        remoteIp = "localsubnet";
        error = string.Empty;
        if (!config.TryGetProperty("allow_from", out JsonElement node) || node.ValueKind == JsonValueKind.Null)
        {
            return true;
        }

        if (node.ValueKind != JsonValueKind.Array || node.GetArrayLength() is 0 or > MaxAllowFrom)
        {
            error = $"allow_from must be a list of 1 to {MaxAllowFrom} entries";
            return false;
        }

        var values = new List<string>();
        foreach (JsonElement item in node.EnumerateArray())
        {
            string value = item.ValueKind == JsonValueKind.String ? (item.GetString() ?? string.Empty).Trim() : string.Empty;
            string? normalized = NormalizeAddress(value);
            if (normalized is null)
            {
                error = $"allow_from entry \"{Truncate(value)}\" is not localsubnet, an IP address, a CIDR block or an address range";
                return false;
            }

            if (!values.Contains(normalized, StringComparer.OrdinalIgnoreCase))
            {
                values.Add(normalized);
            }
        }

        remoteIp = string.Join(',', values);
        return true;
    }

    internal static string? NormalizeAddress(string value)
    {
        if (string.Equals(value, "localsubnet", StringComparison.OrdinalIgnoreCase))
        {
            return "localsubnet";
        }

        if (value.Length is 0 or > 100)
        {
            return null;
        }

        int slash = value.IndexOf('/');
        if (slash > 0)
        {
            string address = value[..slash];
            if (!IPAddress.TryParse(address, out IPAddress? ip) || !int.TryParse(value[(slash + 1)..], out int prefix))
            {
                return null;
            }

            int max = ip.AddressFamily == System.Net.Sockets.AddressFamily.InterNetworkV6 ? 128 : 32;
            return prefix is >= 1 && prefix <= max ? $"{ip}/{prefix}" : null;
        }

        int dash = value.IndexOf('-');
        if (dash > 0)
        {
            return IPAddress.TryParse(value[..dash], out IPAddress? from) && IPAddress.TryParse(value[(dash + 1)..], out IPAddress? to)
                && from.AddressFamily == to.AddressFamily ? $"{from}-{to}" : null;
        }

        return IPAddress.TryParse(value, out IPAddress? single) && !value.Contains(' ') ? single.ToString() : null;
    }

    private static string Truncate(string value) => value.Length <= 60 ? value : value[..60];
}

/// <summary>The real Remote Desktop registry values (64-bit view, so a 32-bit process would not read the WOW6432Node copy).</summary>
public sealed class SystemRemoteDesktopRegistry : IRemoteDesktopRegistry
{
    private const string TerminalServer = @"SYSTEM\CurrentControlSet\Control\Terminal Server";
    private const string RdpTcp = @"SYSTEM\CurrentControlSet\Control\Terminal Server\WinStations\RDP-Tcp";
    private const string Policy = @"SOFTWARE\Policies\Microsoft\Windows NT\Terminal Services";

    public int? Deny => ReadInt(TerminalServer, "fDenyTSConnections");

    public int? PolicyDeny => ReadInt(Policy, "fDenyTSConnections");

    public int? Port => ReadInt(RdpTcp, "PortNumber");

    public void SetDeny(int value)
    {
        using RegistryKey baseKey = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64);
        using RegistryKey key = baseKey.CreateSubKey(TerminalServer, writable: true);
        key.SetValue("fDenyTSConnections", value, RegistryValueKind.DWord);
    }

    private static int? ReadInt(string path, string name)
    {
        using RegistryKey baseKey = RegistryKey.OpenBaseKey(RegistryHive.LocalMachine, RegistryView.Registry64);
        using RegistryKey? key = baseKey.OpenSubKey(path);
        return key?.GetValue(name) is int i ? i : null;
    }
}
