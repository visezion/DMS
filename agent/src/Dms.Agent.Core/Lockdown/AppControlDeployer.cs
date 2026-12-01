namespace Dms.Agent.Core.Lockdown;

public sealed record DeployOutcome(bool Ok, string Message, bool RebootRequired);

/// <summary>
/// Puts compiled policies on the machine and takes them off. Windows 11 22H2+ uses the inbox <c>CiTool</c>; Windows 10 1903+ and Windows 11 21H2 copy the
/// <c>{GUID}.cip</c> file into <c>System32\CodeIntegrity\CiPolicies\Active</c> and ask Windows to refresh through WMI
/// (<c>PS_UpdateAndCompareCIPolicy</c>). The agent never restarts the machine: when a refresh is refused it reports <c>reboot_required</c> and the
/// policy becomes active at the next restart. Reference: "Deploy App Control for Business policies using script" (Microsoft Learn).
/// </summary>
public sealed class AppControlDeployer(IProcessExecutor executor, AppControlPaths paths, IAppControlOsInfo os)
{
    public AppControlDeployMethod Method => AppControlPlatformRules.ChooseMethod(os.BuildNumber);

    public static string CipFileName(Guid id) => "{" + id.ToString().ToUpperInvariant() + "}.cip";

    public string ActiveFilePath(Guid id) => Path.Combine(paths.ActivePoliciesDirectory, CipFileName(id));

    public bool IsFilePresent(Guid id) => File.Exists(ActiveFilePath(id));

    /// <summary>Adds or updates a policy from a compiled file.</summary>
    public async Task<DeployOutcome> DeployAsync(Guid id, string cipPath, CancellationToken cancellationToken)
    {
        switch (Method)
        {
            case AppControlDeployMethod.CiTool:
            {
                string named = EnsureNamed(id, cipPath);
                (int code, string output, string error) = await executor.RunAsync(paths.CiToolPath, $"--update-policy \"{named}\" --json", cancellationToken).ConfigureAwait(false);
                return code == 0
                    ? new DeployOutcome(true, "deployed with CiTool", false)
                    : new DeployOutcome(false, "citool_update_failed: exit " + code + " " + Clip((error + " " + output).Trim()), false);
            }

            case AppControlDeployMethod.FilePlacement:
            {
                Directory.CreateDirectory(paths.ActivePoliciesDirectory);
                string destination = ActiveFilePath(id);
                File.Copy(cipPath, destination, overwrite: true);
                (bool refreshed, string message) = await RefreshAsync(destination, cancellationToken).ConfigureAwait(false);
                return refreshed
                    ? new DeployOutcome(true, "placed in CiPolicies\\Active and refreshed", false)
                    : new DeployOutcome(true, "placed in CiPolicies\\Active; refresh was not accepted (" + message + "): active after the next restart", true);
            }

            default:
                return new DeployOutcome(false, $"unsupported_os: build {os.BuildNumber} is older than Windows 10 1903 (no multiple-policy format)", false);
        }
    }

    /// <summary>
    /// Removes a policy. With CiTool this is immediate. Without CiTool the policy is first replaced by <paramref name="neutralCipPath"/> (an allow-all policy
    /// with the same id, when given) and refreshed, so that no restart is needed, then the file is deleted. If that is not possible the file is only deleted
    /// and a restart is required for the removal to take effect.
    /// </summary>
    public async Task<DeployOutcome> RemoveAsync(Guid id, string? neutralCipPath, CancellationToken cancellationToken)
    {
        switch (Method)
        {
            case AppControlDeployMethod.CiTool:
            {
                (int code, string output, string error) = await executor.RunAsync(paths.CiToolPath, $"--remove-policy {{{id.ToString().ToUpperInvariant()}}} --json", cancellationToken).ConfigureAwait(false);
                if (code != 0)
                {
                    return new DeployOutcome(false, "citool_remove_failed: exit " + code + " " + Clip((error + " " + output).Trim()), false);
                }

                TryDelete(ActiveFilePath(id));
                return new DeployOutcome(true, "removed with CiTool", false);
            }

            case AppControlDeployMethod.FilePlacement:
            {
                bool neutralised = false;
                if (neutralCipPath is not null && IsFilePresent(id))
                {
                    DeployOutcome swap = await DeployAsync(id, neutralCipPath, cancellationToken).ConfigureAwait(false);
                    neutralised = swap.Ok && !swap.RebootRequired;
                }

                TryDelete(ActiveFilePath(id));
                return neutralised
                    ? new DeployOutcome(true, "neutralised with an allow-all policy and deleted: no restart needed", false)
                    : new DeployOutcome(true, "file deleted; the policy stays loaded until the next restart", true);
            }

            default:
                return new DeployOutcome(false, "unsupported_os", false);
        }
    }

    /// <summary>Lists the policies. CiTool where it exists; otherwise the files in the Active folder (enforcement state unknown).</summary>
    public async Task<IReadOnlyList<ActivePolicyInfo>> ListAsync(CancellationToken cancellationToken)
    {
        if (Method == AppControlDeployMethod.CiTool)
        {
            (int code, string output, _) = await executor.RunAsync(paths.CiToolPath, "--list-policies -json", cancellationToken).ConfigureAwait(false);
            if (code == 0)
            {
                IReadOnlyList<ActivePolicyInfo> parsed = CiToolOutputParser.Parse(output);
                if (parsed.Count > 0)
                {
                    return parsed;
                }

                (code, output, _) = await executor.RunAsync(paths.CiToolPath, "--list-policies", cancellationToken).ConfigureAwait(false);
                return code == 0 ? CiToolOutputParser.Parse(output) : [];
            }

            return [];
        }

        var result = new List<ActivePolicyInfo>();
        if (Directory.Exists(paths.ActivePoliciesDirectory))
        {
            foreach (string file in Directory.EnumerateFiles(paths.ActivePoliciesDirectory, "*.cip").Take(64))
            {
                string id = CiToolOutputParser.NormalizeId(Path.GetFileNameWithoutExtension(file));
                result.Add(new ActivePolicyInfo(id, id, string.Empty, string.Empty, false, false, false, false, true, "files"));
            }
        }

        return result;
    }

    private async Task<(bool Refreshed, string Message)> RefreshAsync(string cipPath, CancellationToken cancellationToken)
    {
        string script = "$ErrorActionPreference='Stop'; "
            + "$r = Invoke-CimMethod -Namespace root\\Microsoft\\Windows\\CI -ClassName PS_UpdateAndCompareCIPolicy -MethodName Update -Arguments @{FilePath = "
            + PowerShellPolicyCompiler.PowerShellQuote(cipPath) + "}; if ($null -ne $r -and $null -ne $r.ReturnValue -and [int]$r.ReturnValue -ne 0) { exit 4 }";
        (int code, string output, string error) = await executor.RunAsync(paths.PowerShellPath, PowerShellPolicyCompiler.EncodedArguments(script), cancellationToken).ConfigureAwait(false);
        return code == 0 ? (true, "ok") : (false, "exit " + code + " " + Clip((error + " " + output).Trim()));
    }

    /// <summary>CiTool wants <c>{GUID}.cip</c> for multiple-policy files: copy to a correctly named file next to the source when needed.</summary>
    private static string EnsureNamed(Guid id, string cipPath)
    {
        string wanted = Path.Combine(Path.GetDirectoryName(cipPath)!, CipFileName(id));
        if (!string.Equals(wanted, cipPath, StringComparison.OrdinalIgnoreCase))
        {
            File.Copy(cipPath, wanted, overwrite: true);
        }

        return wanted;
    }

    private static void TryDelete(string path)
    {
        try
        {
            File.Delete(path);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Reported by the next listing.
        }
    }

    private static string Clip(string text) => text.Length <= 300 ? text : text[..300];
}
