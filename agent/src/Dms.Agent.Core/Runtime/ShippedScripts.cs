using System.Security.Cryptography;
using System.Text;

namespace Dms.Agent.Core.Runtime;

/// <summary>A PowerShell script that ships with the agent (the text is part of the agent binary).</summary>
public sealed record ShippedScript(string Name, string Content)
{
    public string Sha256 { get; } = ShippedScripts.HashOf(Content);
}

/// <summary>
/// The only way the agent runs a PowerShell script of its own: from a FILE in <c>Program Files\DMS Agent\scripts\</c>. That folder is admin-only
/// and covered by the path rule <c>Program Files\DMS Agent\*</c> of the DMS base App Control policy, so under an enforced policy the script runs
/// in FullLanguage like the agent itself (a script anywhere else, and every <c>-Command</c>/<c>-EncodedCommand</c>, runs in ConstrainedLanguage).
/// Before every run the file is compared with the text compiled into the agent: a changed or missing file is rewritten and re-verified; if it
/// still differs the run is refused (tamper). Scripts are written to be CLM-tolerant anyway (cmdlets, casts, no .NET method calls) unless noted.
/// </summary>
public sealed class ShippedScripts(string directory)
{
    public const string RelativeFolder = "scripts";

    /// <summary>The folder next to the running agent (<c>Program Files\DMS Agent\scripts</c> in production).</summary>
    public static string DefaultDirectory => Path.Combine(AppContext.BaseDirectory, RelativeFolder);

    public string Directory { get; } = directory;

    public static string HashOf(string content) => Convert.ToHexString(SHA256.HashData(new UTF8Encoding(true).GetPreamble().Concat(Encoding.UTF8.GetBytes(content)).ToArray())).ToLowerInvariant();

    /// <summary>Returns the path of the verified script file (writing or repairing it first).</summary>
    /// <exception cref="InvalidOperationException">The file could not be made identical to the shipped text.</exception>
    public string Ensure(ShippedScript script)
    {
        if (script.Name.Contains('\\') || script.Name.Contains('/') || script.Name.Contains('"') || !script.Name.EndsWith(".ps1", StringComparison.OrdinalIgnoreCase))
        {
            throw new InvalidOperationException("invalid script name");
        }

        string path = Path.Combine(Directory, script.Name);
        if (!Matches(path, script))
        {
            System.IO.Directory.CreateDirectory(Directory);
            File.WriteAllText(path, script.Content, new UTF8Encoding(true)); // BOM: Windows PowerShell 5.1 reads UTF-8 only with it
            if (!Matches(path, script))
            {
                throw new InvalidOperationException($"script {script.Name} does not match the shipped text (hash mismatch)");
            }
        }

        return path;
    }

    /// <summary><c>true</c> when the file exists and its SHA-256 equals the shipped text's.</summary>
    public static bool Matches(string path, ShippedScript script)
    {
        try
        {
            return File.Exists(path)
                && string.Equals(Convert.ToHexString(SHA256.HashData(File.ReadAllBytes(path))), script.Sha256, StringComparison.OrdinalIgnoreCase);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            return false;
        }
    }

    /// <summary>Arguments for <c>powershell.exe -File</c>. <c>-ExecutionPolicy Bypass</c> is only needed because the client default is Restricted; the controls are the admin-only path and the hash check.</summary>
    public static string FileArguments(string scriptPath, params (string Name, string Value)[] parameters)
    {
        var sb = new StringBuilder("-NoLogo -NoProfile -NonInteractive -ExecutionPolicy Bypass -File \"").Append(scriptPath).Append('"');
        foreach ((string name, string value) in parameters)
        {
            if (value.Contains('"') || !name.All(char.IsLetter))
            {
                throw new InvalidOperationException("invalid script parameter");
            }

            sb.Append(" -").Append(name).Append(" \"").Append(value).Append('"');
        }

        return sb.ToString();
    }
}

/// <summary>The scripts that ship with the agent. All are cmdlet-only (CLM-tolerant).</summary>
public static class DmsScripts
{
    /// <summary>Exit code 3: the ConfigCI module (ConvertFrom-CIPolicy) is not present on this edition.</summary>
    public static readonly ShippedScript CompileCiPolicy = new("Compile-CIPolicy.ps1", """
param([Parameter(Mandatory = $true)][string]$XmlPath, [Parameter(Mandatory = $true)][string]$CipPath)
$ErrorActionPreference = 'Stop'
if (-not (Get-Command ConvertFrom-CIPolicy -ErrorAction SilentlyContinue)) { Write-Error 'ConvertFrom-CIPolicy is not available (ConfigCI module missing)'; exit 3 }
ConvertFrom-CIPolicy -XmlFilePath $XmlPath -BinaryFilePath $CipPath | Out-Null
""".ReplaceLineEndings("\r\n"));

    /// <summary>Asks Windows to refresh the policy file already placed in CiPolicies\Active (Windows 10 / 11 21H2 without CiTool). Exit 4: refused.</summary>
    public static readonly ShippedScript RefreshCiPolicy = new("Refresh-CIPolicy.ps1", """
param([Parameter(Mandatory = $true)][string]$CipPath)
$ErrorActionPreference = 'Stop'
$r = Invoke-CimMethod -Namespace root\Microsoft\Windows\CI -ClassName PS_UpdateAndCompareCIPolicy -MethodName Update -Arguments @{ FilePath = $CipPath }
if ($null -ne $r -and $null -ne $r.ReturnValue -and [int]$r.ReturnValue -ne 0) { exit 4 }
""".ReplaceLineEndings("\r\n"));
}
