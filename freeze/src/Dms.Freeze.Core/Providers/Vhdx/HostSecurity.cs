using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Platform;

namespace Dms.Freeze.Core.Providers.Vhdx;

/// <summary>One access rule of a directory, reduced to what the lock check needs.</summary>
public sealed record AclRule(string Sid, string Rights, bool Allow, bool Inherited);

/// <summary>What a directory's ACL says. <see cref="Locked"/> is <c>null</c> when it could not be read.</summary>
public sealed record DirectoryAclState(bool? Locked, string Detail);

/// <summary>
/// The host volume's folder security: <c>\DMSNative</c> must be readable and writable by SYSTEM and Administrators only (never Users or Authenticated Users), because the
/// baseline, the children and control live there and a standard user must not be able to read or replace them. The host volume is NOT reverted by a restore, so the ACL is
/// applied once and re-applied at every start (and by the provisioning). Real: PowerShell <c>Get-Acl</c>/<c>Set-Acl</c>; tests: a fake.
/// </summary>
public interface IHostSecurity
{
    Task<DirectoryAclState> ReadAclAsync(string directory, CancellationToken cancellationToken);

    /// <summary>Protects the directory from inheritance and grants SYSTEM and Administrators full control (inherited by everything below), nothing to anybody else. Returns an error text, or <c>null</c>.</summary>
    Task<string?> LockDirectoryAsync(string directory, CancellationToken cancellationToken);

    /// <summary>Stops services (best effort; used to stop Windows Update downloads when the host volume runs out of space). Returns an error text, or <c>null</c>.</summary>
    Task<string?> StopServicesAsync(IReadOnlyList<string> names, CancellationToken cancellationToken) => Task.FromResult<string?>(null);
}

/// <summary>Pure evaluation of an ACL for <see cref="IHostSecurity"/>.</summary>
public static class DmsNativeAcl
{
    public const string System = "S-1-5-18";
    public const string Administrators = "S-1-5-32-544";

    /// <summary>
    /// Locked = inheritance is blocked and the only access rules are Allow rules for SYSTEM and Administrators that include full control, both present.
    /// Any other identity (Users, Authenticated Users, Everyone, a named user) means not locked.
    /// </summary>
    public static DirectoryAclState Evaluate(bool inheritanceBlocked, IReadOnlyList<AclRule> rules)
    {
        if (!inheritanceBlocked)
        {
            return new DirectoryAclState(false, "the folder inherits permissions from its parent");
        }

        string[] others = rules.Where(r => r.Sid != System && r.Sid != Administrators).Select(r => r.Sid).Distinct().ToArray();
        if (others.Length > 0)
        {
            return new DirectoryAclState(false, "other identities have access: " + string.Join(", ", others));
        }

        bool Full(string sid) => rules.Any(r => r.Sid == sid && r.Allow && r.Rights.Contains("FullControl", StringComparison.OrdinalIgnoreCase));
        if (!Full(System) || !Full(Administrators))
        {
            return new DirectoryAclState(false, "SYSTEM and Administrators do not both have full control");
        }

        return new DirectoryAclState(true, "only SYSTEM and Administrators have access");
    }
}

/// <summary>The real <see cref="IHostSecurity"/> (PowerShell 5.1). Never run by unit tests.</summary>
public sealed class WindowsHostSecurity : IHostSecurity
{
    private readonly PowerShellRunner _powerShell;

    public WindowsHostSecurity(IProcessRunner runner, IPlatform platform) => _powerShell = new PowerShellRunner(runner, platform);

    public async Task<DirectoryAclState> ReadAclAsync(string directory, CancellationToken cancellationToken)
    {
        const string Script = """
            $acl = Get-Acl -LiteralPath $in.path
            $rules = @($acl.Access | ForEach-Object {
              $sid = $null
              try { $sid = $_.IdentityReference.Translate([Security.Principal.SecurityIdentifier]).Value } catch { $sid = [string]$_.IdentityReference }
              [ordered]@{ sid = $sid; rights = [string]$_.FileSystemRights; allow = ($_.AccessControlType -eq 'Allow'); inherited = [bool]$_.IsInherited }
            })
            [ordered]@{ ok = $true; blocked = [bool]$acl.AreAccessRulesProtected; rules = $rules }
            """;
        PowerShellResult result = await _powerShell.RunAsync(Script, new { path = directory }, TimeSpan.FromSeconds(60), cancellationToken).ConfigureAwait(false);
        if (!result.Ok)
        {
            return new DirectoryAclState(null, "the ACL could not be read: " + result.Describe());
        }

        System.Text.Json.JsonElement json = result.Json!.Value;
        var rules = new List<AclRule>();
        if (json.TryGetProperty("rules", out var list) && list.ValueKind == System.Text.Json.JsonValueKind.Array)
        {
            foreach (var item in list.EnumerateArray())
            {
                rules.Add(new AclRule(
                    item.GetProperty("sid").GetString() ?? string.Empty,
                    item.GetProperty("rights").GetString() ?? string.Empty,
                    item.GetProperty("allow").GetBoolean(),
                    item.GetProperty("inherited").GetBoolean()));
            }
        }

        return DmsNativeAcl.Evaluate(json.TryGetProperty("blocked", out var blocked) && blocked.GetBoolean(), rules);
    }

    public async Task<string?> LockDirectoryAsync(string directory, CancellationToken cancellationToken)
    {
        const string Script = """
            $acl = New-Object System.Security.AccessControl.DirectorySecurity
            $acl.SetAccessRuleProtection($true, $false)
            $inherit = [System.Security.AccessControl.InheritanceFlags]'ContainerInherit,ObjectInherit'
            $none = [System.Security.AccessControl.PropagationFlags]::None
            foreach ($sidText in @('S-1-5-18', 'S-1-5-32-544')) {
              $sid = New-Object System.Security.Principal.SecurityIdentifier($sidText)
              $acl.AddAccessRule((New-Object System.Security.AccessControl.FileSystemAccessRule($sid, 'FullControl', $inherit, $none, 'Allow')))
            }
            Set-Acl -LiteralPath $in.path -AclObject $acl
            [ordered]@{ ok = $true }
            """;
        PowerShellResult result = await _powerShell.RunAsync(Script, new { path = directory }, TimeSpan.FromMinutes(2), cancellationToken).ConfigureAwait(false);
        return result.Ok ? null : "the ACL could not be set: " + result.Describe();
    }

    public async Task<string?> StopServicesAsync(IReadOnlyList<string> names, CancellationToken cancellationToken)
    {
        const string Script = """
            $stopped = @()
            foreach ($n in @($in.names)) {
              $s = Get-Service -Name $n -ErrorAction SilentlyContinue
              if ($null -ne $s -and $s.Status -eq 'Running') { try { Stop-Service -Name $n -Force -ErrorAction Stop; $stopped += $n } catch { } }
            }
            [ordered]@{ ok = $true; stopped = $stopped }
            """;
        PowerShellResult result = await _powerShell.RunAsync(Script, new { names }, TimeSpan.FromMinutes(2), cancellationToken).ConfigureAwait(false);
        return result.Ok ? null : "the services could not be stopped: " + result.Describe();
    }
}
