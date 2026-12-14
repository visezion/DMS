using System.Diagnostics;
using System.Globalization;
using System.Text;
using System.Text.Json;
using System.Text.RegularExpressions;
using Dms.Agent.Core.Runtime;
using Microsoft.Win32;

namespace Dms.Agent.Core.Printing;

public sealed record PrintProcessResult(int ExitCode, string StdOut, string StdErr, bool TimedOut);

/// <summary>Runs a child process with an argument list (never one command line string) and optional stdin. Tests substitute a fake that records the arguments.</summary>
public interface IPrintProcess
{
    Task<PrintProcessResult> RunAsync(string exe, IReadOnlyList<string> args, string? stdin, TimeSpan timeout, CancellationToken ct);
}

public sealed class SystemPrintProcess : IPrintProcess
{
    /// <summary>Print capabilities of some drivers are large, and ConvertTo-Json escapes every angle bracket (6 characters each).</summary>
    public const int MaxCapturedChars = 8 * 1024 * 1024;

    public async Task<PrintProcessResult> RunAsync(string exe, IReadOnlyList<string> args, string? stdin, TimeSpan timeout, CancellationToken ct)
    {
        var psi = new ProcessStartInfo(exe)
        {
            UseShellExecute = false,
            CreateNoWindow = true,
            RedirectStandardOutput = true,
            RedirectStandardError = true,
            RedirectStandardInput = true,
            StandardOutputEncoding = Encoding.UTF8,
            StandardErrorEncoding = Encoding.UTF8,
        };
        foreach (string arg in args)
        {
            psi.ArgumentList.Add(arg);
        }

        using var process = new Process { StartInfo = psi };
        process.Start();
        Task<string> stdout = ReadCappedAsync(process.StandardOutput);
        Task<string> stderr = ReadCappedAsync(process.StandardError);
        try
        {
            if (stdin is not null)
            {
                await process.StandardInput.WriteAsync(stdin.AsMemory(), ct).ConfigureAwait(false);
            }

            process.StandardInput.Close();
        }
        catch (IOException)
        {
            // The child already exited.
        }

        using var timeoutCts = CancellationTokenSource.CreateLinkedTokenSource(ct);
        timeoutCts.CancelAfter(timeout);
        bool timedOut = false;
        try
        {
            await process.WaitForExitAsync(timeoutCts.Token).ConfigureAwait(false);
        }
        catch (OperationCanceledException)
        {
            try
            {
                process.Kill(entireProcessTree: true);
            }
            catch (Exception ex) when (ex is InvalidOperationException or System.ComponentModel.Win32Exception or NotSupportedException)
            {
            }

            if (ct.IsCancellationRequested)
            {
                throw;
            }

            timedOut = true;
        }

        await Task.WhenAny(Task.WhenAll(stdout, stderr), Task.Delay(TimeSpan.FromSeconds(5), CancellationToken.None)).ConfigureAwait(false);
        int exit = -1;
        try
        {
            exit = process.HasExited ? process.ExitCode : -1;
        }
        catch (InvalidOperationException)
        {
        }

        return new PrintProcessResult(exit, stdout.IsCompletedSuccessfully ? stdout.Result : string.Empty, stderr.IsCompletedSuccessfully ? stderr.Result : string.Empty, timedOut);
    }

    private static async Task<string> ReadCappedAsync(StreamReader reader)
    {
        var sb = new StringBuilder();
        var buffer = new char[4096];
        try
        {
            int read;
            while ((read = await reader.ReadAsync(buffer.AsMemory()).ConfigureAwait(false)) > 0)
            {
                int room = MaxCapturedChars - sb.Length;
                if (room > 0)
                {
                    sb.Append(buffer, 0, Math.Min(room, read));
                }
            }
        }
        catch (Exception ex) when (ex is IOException or ObjectDisposedException or InvalidOperationException)
        {
        }

        return sb.ToString();
    }
}

/// <summary>The shipped script <c>dms-printing.ps1</c>: cmdlets only (App Control / ConstrainedLanguage safe), request as JSON on stdin, one JSON line out. Runs with <c>-File</c>, never <c>-Command</c>.</summary>
public static class PrintingScripts
{
    public static readonly ShippedScript Script = new("dms-printing.ps1", """
$ErrorActionPreference = 'Stop'
function Write-Result($ok, $message, $data) {
    [pscustomobject]@{ ok = $ok; message = $message; data = $data } | ConvertTo-Json -Compress -Depth 6
}
try {
    $req = (@($input) -join "`n") | ConvertFrom-Json
    $action = [string]$req.action
    if ($action -eq 'list') {
        $items = @(Get-Printer | ForEach-Object { [pscustomobject]@{ name = [string]$_.Name; driver = [string]$_.DriverName; port = [string]$_.PortName; shared = [bool]$_.Shared; status = [string]$_.PrinterStatus } })
        Write-Result $true '' $items
    } elseif ($action -eq 'driver') {
        $found = @(Get-PrinterDriver -Name ([string]$req.driver) -ErrorAction SilentlyContinue)
        Write-Result $true '' ($found.Count -gt 0)
    } elseif ($action -eq 'add_ipp') {
        $name = [string]$req.name
        $url = [string]$req.ipp_url
        # Windows takes IPP printers as http/https URLs.
        $url = $url -replace '^ipps://', 'https://' -replace '^ipp://', 'http://'
        if ((Get-Command Add-Printer).Parameters.Keys -contains 'IppURL') {
            Add-Printer -Name $name -IppURL $url
            $made = @(Get-Printer -Name $name -ErrorAction SilentlyContinue)
            if ($made.Count -eq 0) { Write-Result $false 'ipp printer was not created' $null; return }
        } else {
            Write-Result $false 'ipp_not_supported: this Windows has no Add-Printer -IppURL' $null
            return
        }
        Write-Result $true '' $null
    } elseif ($action -eq 'add_tcp') {
        $drv = @(Get-PrinterDriver -Name ([string]$req.driver) -ErrorAction SilentlyContinue)
        if ($drv.Count -eq 0) {
            Write-Result $false 'driver not installed' $null
        } else {
            $portName = [string]$req.port_name
            $existing = @(Get-PrinterPort -Name $portName -ErrorAction SilentlyContinue)
            if ($existing.Count -eq 0) {
                if ([string]$req.protocol -eq 'lpr') {
                    Add-PrinterPort -Name $portName -LprHostAddress ([string]$req.host) -LprQueueName ([string]$req.lpr_queue) -LprByteCounting
                } else {
                    Add-PrinterPort -Name $portName -PrinterHostAddress ([string]$req.host) -PortNumber ([int]$req.port)
                }
            }
            Add-Printer -Name ([string]$req.name) -DriverName ([string]$req.driver) -PortName $portName
            Write-Result $true '' $null
        }
    } elseif ($action -eq 'remove') {
        Remove-Printer -Name ([string]$req.name)
        $portName = [string]$req.dms_port
        if ($portName -like 'DMS_*') {
            $users = @(Get-Printer | Where-Object { $_.PortName -eq $portName })
            if ($users.Count -eq 0) { Remove-PrinterPort -Name $portName -ErrorAction SilentlyContinue }
        }
        Write-Result $true '' $null
    } elseif ($action -eq 'get_config') {
        $cfg = Get-PrintConfiguration -PrinterName ([string]$req.name)
        Write-Result $true '' ([pscustomobject]@{ capabilities = [string]$cfg.PrintCapabilitiesXML; ticket = [string]$cfg.PrintTicketXML })
    } elseif ($action -eq 'set_config') {
        $name = [string]$req.name
        Set-PrintConfiguration -PrinterName $name -PrintTicketXml ([string]$req.ticket)
        $after = Get-PrintConfiguration -PrinterName $name
        Write-Result $true '' ([pscustomobject]@{ ticket = [string]$after.PrintTicketXML })
    } elseif ($action -eq 'default_task') {
        $taskAction = New-ScheduledTaskAction -Execute ([string]$req.exe) -Argument ([string]$req.arguments)
        $trigger = New-ScheduledTaskTrigger -AtLogOn
        $principal = New-ScheduledTaskPrincipal -GroupId 'S-1-5-32-545' -RunLevel Limited
        $settings = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 5) -MultipleInstances IgnoreNew
        Register-ScheduledTask -TaskPath '\DMS\' -TaskName 'Default printer' -Action $taskAction -Trigger $trigger -Principal $principal -Settings $settings -Description 'Sets the default printer chosen in DMS for the person who signs in.' -Force | Out-Null
        if ([bool]$req.start) { Start-ScheduledTask -TaskPath '\DMS\' -TaskName 'Default printer' -ErrorAction SilentlyContinue }
        Write-Result $true '' $null
    } elseif ($action -eq 'default_task_status') {
        $found = @(Get-ScheduledTask -TaskPath '\DMS\' -TaskName 'Default printer' -ErrorAction SilentlyContinue)
        Write-Result $true '' ($found.Count -gt 0)
    } elseif ($action -eq 'remove_default_task') {
        $found = @(Get-ScheduledTask -TaskPath '\DMS\' -TaskName 'Default printer' -ErrorAction SilentlyContinue)
        if ($found.Count -gt 0) { Unregister-ScheduledTask -TaskPath '\DMS\' -TaskName 'Default printer' -Confirm:$false }
        Write-Result $true '' $null
    } else {
        Write-Result $false 'unknown action' $null
    }
} catch {
    Write-Result $false ([string]$_.Exception.Message) $null
}
""".ReplaceLineEndings("\r\n"));

    /// <summary>
    /// <c>dms-default-printer.ps1</c>: runs as the person who signs in (task <c>\DMS\Default printer</c>, group BUILTIN\Users). Reads the file the
    /// agent wrote, waits up to 60 seconds for the printer, sets it as the default with <c>Win32_Printer.SetDefaultPrinter</c>, turns off
    /// "Let Windows manage my default printer" and records the stamp (set_once: once per stamp). No network, no other actions. Exit codes:
    /// 0 done or nothing to do, 1 error, 2 invalid file, 3 printer not found, 4 Windows refused.
    /// </summary>
    public static readonly ShippedScript UserScript = new("dms-default-printer.ps1", """
$ErrorActionPreference = 'Stop'
try {
    $path = Join-Path $env:ProgramData 'DMS\Printing\default-printer.json'
    if (-not (Test-Path -LiteralPath $path)) { exit 0 }
    $cfg = Get-Content -LiteralPath $path -Raw -Encoding UTF8 | ConvertFrom-Json
    $name = [string]$cfg.printer
    $mode = [string]$cfg.mode
    $stamp = [string]$cfg.stamp
    if ($name.Length -eq 0 -or $name.Length -gt 200 -or $stamp -notmatch '^[0-9a-f]{16}$' -or ($mode -ne 'set_once' -and $mode -ne 'always')) { exit 2 }
    $dmsKey = 'HKCU:\Software\DMS\Printing'
    if ($mode -eq 'set_once') {
        $previous = Get-ItemProperty -LiteralPath $dmsKey -Name 'DefaultPrinterStamp' -ErrorAction SilentlyContinue
        if ($null -ne $previous -and [string]$previous.DefaultPrinterStamp -eq $stamp) { exit 0 }
    }
    $escaped = $name.Replace('\', '\\').Replace("'", "\'")
    $printer = $null
    for ($i = 0; $i -lt 30; $i++) {
        $printer = Get-CimInstance -ClassName Win32_Printer -Filter "Name='$escaped'" -ErrorAction SilentlyContinue | Select-Object -First 1
        if ($null -ne $printer) { break }
        Start-Sleep -Seconds 2
    }
    if ($null -eq $printer) { exit 3 }
    $windowsKey = 'HKCU:\Software\Microsoft\Windows NT\CurrentVersion\Windows'
    if (-not (Test-Path -LiteralPath $windowsKey)) { New-Item -Path $windowsKey -Force | Out-Null }
    Set-ItemProperty -LiteralPath $windowsKey -Name 'LegacyDefaultPrinterMode' -Value 1 -Type DWord
    $result = Invoke-CimMethod -InputObject $printer -MethodName SetDefaultPrinter
    if ($null -ne $result -and [int]$result.ReturnValue -ne 0) { exit 4 }
    if (-not (Test-Path -LiteralPath $dmsKey)) { New-Item -Path $dmsKey -Force | Out-Null }
    Set-ItemProperty -LiteralPath $dmsKey -Name 'DefaultPrinterStamp' -Value $stamp -Type String
    exit 0
} catch {
    exit 1
}
""".ReplaceLineEndings("\r\n"));
}

/// <summary>
/// The real <see cref="IPrintPlatform"/>. Per-machine connections go through <c>rundll32.exe printui.dll,PrintUIEntry</c> with an
/// <see cref="ProcessStartInfo.ArgumentList"/> the agent builds from validated host and queue; everything else through the shipped script.
/// The machine connections are listed by reading the spooler's <c>Print\Connections</c> keys (read only). No registry writes.
/// </summary>
public sealed class SystemPrintPlatform : IPrintPlatform
{
    public static readonly TimeSpan PrintUiTimeout = TimeSpan.FromMinutes(2);
    public static readonly TimeSpan ScriptTimeout = TimeSpan.FromMinutes(3);

    private readonly IPrintProcess _process;
    private readonly ShippedScripts _scripts;
    private readonly string _systemDirectory;
    private readonly Func<IEnumerable<string>> _connectionKeys;

    public SystemPrintPlatform(IPrintProcess? process = null, ShippedScripts? scripts = null, string? systemDirectory = null, Func<IEnumerable<string>>? connectionKeys = null)
    {
        _process = process ?? new SystemPrintProcess();
        _scripts = scripts ?? new ShippedScripts(ShippedScripts.DefaultDirectory);
        _systemDirectory = systemDirectory ?? Environment.SystemDirectory;
        _connectionKeys = connectionKeys ?? ReadConnectionKeys;
    }

    /// <summary>The arguments of <c>rundll32</c> for a <c>printui</c> verb (<c>/ga</c> or <c>/gd</c>).</summary>
    public static IReadOnlyList<string> PrintUiArguments(string verb, string host, string queue)
    {
        if (verb is not ("/ga" or "/gd") || !PrintRules.Host.IsMatch(host) || !PrintRules.SmbShare.IsMatch(queue))
        {
            throw new ArgumentException("Invalid printui request.");
        }

        // A share name with a space is its own argument (/n, then the name): .NET quotes it, which is how printui documents /n "\\server\printer".
        // The name is data only; the allowlist has no quote, tab, slash or control character.
        if (queue.Contains(' ', StringComparison.Ordinal))
        {
            return ["printui.dll,PrintUIEntry", verb, "/n", $"\\\\{host}\\{queue}", "/q"];
        }

        return ["printui.dll,PrintUIEntry", verb, $"/n\\\\{host}\\{queue}", "/q"];
    }

    public async Task<IReadOnlyList<PlatformPrinter>> ListPrintersAsync(CancellationToken ct)
    {
        JsonElement data = await RunScriptAsync(new { action = "list" }, ct).ConfigureAwait(false) ?? throw new InvalidOperationException("The printer list could not be read.");
        var printers = new List<PlatformPrinter>();
        foreach (JsonElement item in data.ValueKind == JsonValueKind.Array ? data.EnumerateArray() : [])
        {
            string name = Str(item, "name");
            string driver = Str(item, "driver");
            string port = Str(item, "port");
            printers.Add(new PlatformPrinter(name, driver, port, item.TryGetProperty("shared", out JsonElement s) && s.ValueKind == JsonValueKind.True, Str(item, "status"), Classify(name, driver, port)));
        }

        return printers;
    }

    public Task<IReadOnlyList<string>> ListMachineConnectionsAsync(CancellationToken ct)
    {
        IReadOnlyList<string> list = _connectionKeys().Select(ConnectionFromKeyName).Where(c => c is not null).Select(c => c!).ToList();
        return Task.FromResult(list);
    }

    public Task<PlatformResult> AddMachineConnectionAsync(string host, string queue, CancellationToken ct) => RunPrintUiAsync("/ga", host, queue, ct);

    public Task<PlatformResult> RemoveMachineConnectionAsync(string host, string queue, CancellationToken ct) => RunPrintUiAsync("/gd", host, queue, ct);

    public Task<PlatformResult> AddIppPrinterAsync(string name, string ippUrl, CancellationToken ct)
    {
        Require(PrintRules.Name.IsMatch(name) && PrintRules.IsValidIppUrl(ippUrl));
        return ScriptResultAsync(new { action = "add_ipp", name, ipp_url = ippUrl }, ct);
    }

    public Task<PlatformResult> AddTcpPrinterAsync(string name, string portName, string host, int port, string protocol, string lprQueue, string driver, CancellationToken ct)
    {
        Require(PrintRules.Name.IsMatch(name) && PrintRules.Host.IsMatch(host) && PrintRules.Driver.IsMatch(driver) && port is >= 1 and <= 65535
            && portName == $"DMS_{host}_{port.ToString(CultureInfo.InvariantCulture)}" && protocol is "raw" or "lpr" && (protocol == "raw" ? lprQueue.Length == 0 : PrintRules.Queue.IsMatch(lprQueue)));
        return ScriptResultAsync(new { action = "add_tcp", name, port_name = portName, host, port, protocol, lpr_queue = lprQueue, driver }, ct);
    }

    public Task<PlatformResult> RemoveLocalPrinterAsync(string name, string? dmsPortName, CancellationToken ct)
    {
        Require(PrintRules.Name.IsMatch(name) && (dmsPortName is null || (dmsPortName.StartsWith("DMS_", StringComparison.Ordinal) && Regex.IsMatch(dmsPortName, @"^DMS_[A-Za-z0-9.-]{1,200}_[0-9]{1,5}\z", RegexOptions.CultureInvariant))));
        return ScriptResultAsync(new { action = "remove", name, dms_port = dmsPortName ?? string.Empty }, ct);
    }

    public async Task<bool> DriverPresentAsync(string driver, CancellationToken ct)
    {
        Require(PrintRules.Driver.IsMatch(driver));
        JsonElement? data = await RunScriptAsync(new { action = "driver", driver }, ct).ConfigureAwait(false);
        return data is { ValueKind: JsonValueKind.True };
    }

    public async Task<PrintConfiguration> GetPrintConfigurationAsync(string localName, CancellationToken ct)
    {
        Require(PrintRules.IsLocalName(localName));
        JsonElement data = await RunScriptAsync(new { action = "get_config", name = localName }, ct).ConfigureAwait(false) ?? throw new InvalidOperationException("The printer configuration could not be read.");
        string caps = Str(data, "capabilities");
        string ticket = Str(data, "ticket");
        if (caps.Length == 0 || ticket.Length == 0)
        {
            throw new InvalidOperationException("Windows returned no print capabilities or ticket for this printer.");
        }

        return new PrintConfiguration(caps, ticket);
    }

    public async Task<PrintTicketWrite> SetPrintTicketAsync(string name, string ticketXml, CancellationToken ct)
    {
        Require(PrintRules.Name.IsMatch(name) && ticketXml.Length > 0 && ticketXml.Length <= PrintTicketBuilder.MaxCapabilitiesChars);
        (bool ok, string message, JsonElement? data) = await RunScriptCoreAsync(new { action = "set_config", name, ticket = ticketXml }, ct).ConfigureAwait(false);
        return new PrintTicketWrite(ok, message, data is { } d ? Str(d, "ticket") : string.Empty);
    }

    public Task<PlatformResult> RegisterDefaultPrinterTaskAsync(bool start, CancellationToken ct)
    {
        string userScript = _scripts.Ensure(PrintingScripts.UserScript);
        if (userScript.Contains('"'))
        {
            throw new ArgumentException("Invalid script path.");
        }

        string exe = Path.Combine(_systemDirectory, "WindowsPowerShell", "v1.0", "powershell.exe");
        string arguments = $"-NoLogo -NoProfile -NonInteractive -ExecutionPolicy Bypass -WindowStyle Hidden -File \"{userScript}\"";
        return ScriptResultAsync(new { action = "default_task", exe, arguments, start }, ct);
    }

    public Task<PlatformResult> RemoveDefaultPrinterTaskAsync(CancellationToken ct) => ScriptResultAsync(new { action = "remove_default_task" }, ct);

    public async Task<bool> DefaultPrinterTaskPresentAsync(CancellationToken ct)
    {
        JsonElement? data = await RunScriptAsync(new { action = "default_task_status" }, ct).ConfigureAwait(false);
        return data is { ValueKind: JsonValueKind.True };
    }

    /// <summary>Classifies a printer from Windows' own fields (inventory and ownership checks).</summary>
    public static string Classify(string name, string driver, string port)
    {
        if (name.StartsWith(@"\\", StringComparison.Ordinal))
        {
            return "smb";
        }

        if (port.StartsWith("DMS_", StringComparison.Ordinal) || port.StartsWith("IP_", StringComparison.OrdinalIgnoreCase))
        {
            return "tcpip";
        }

        if (driver.Contains("IPP Class Driver", StringComparison.OrdinalIgnoreCase) || port.StartsWith("http", StringComparison.OrdinalIgnoreCase) || port.StartsWith("ipp", StringComparison.OrdinalIgnoreCase))
        {
            return "ipp";
        }

        return Regex.IsMatch(port, @"^(USB|LPT|COM|FILE|PORTPROMPT|nul|TS|DOT4|Microsoft)", RegexOptions.IgnoreCase | RegexOptions.CultureInvariant) ? "local" : "other";
    }

    /// <summary><c>,,host,queue</c> (a key under <c>Print\Connections</c>) to <c>\\host\queue</c>.</summary>
    public static string? ConnectionFromKeyName(string keyName)
    {
        string[] parts = keyName.Split(',');
        return parts.Length == 4 && parts[0].Length == 0 && parts[1].Length == 0 && parts[2].Length > 0 && parts[3].Length > 0 ? $"\\\\{parts[2]}\\{parts[3]}" : null;
    }

    private static IEnumerable<string> ReadConnectionKeys()
    {
        try
        {
            using RegistryKey? key = Registry.LocalMachine.OpenSubKey(@"SYSTEM\CurrentControlSet\Control\Print\Connections");
            return key?.GetSubKeyNames() ?? [];
        }
        catch (Exception ex) when (ex is System.Security.SecurityException or UnauthorizedAccessException or IOException)
        {
            return [];
        }
    }

    private async Task<PlatformResult> RunPrintUiAsync(string verb, string host, string queue, CancellationToken ct)
    {
        IReadOnlyList<string> args = PrintUiArguments(verb, host, queue);
        PrintProcessResult r = await _process.RunAsync(Path.Combine(_systemDirectory, "rundll32.exe"), args, null, PrintUiTimeout, ct).ConfigureAwait(false);
        if (r.TimedOut)
        {
            return PlatformResult.Fail("printui timed out");
        }

        // printui reports nothing useful on stdout; rundll32 returns 0 unless it could not start the entry point.
        return r.ExitCode == 0 ? PlatformResult.Success : PlatformResult.Fail($"printui failed (exit code {r.ExitCode})");
    }

    private async Task<PlatformResult> ScriptResultAsync(object request, CancellationToken ct)
    {
        (bool ok, string message, _) = await RunScriptCoreAsync(request, ct).ConfigureAwait(false);
        return ok ? PlatformResult.Success : PlatformResult.Fail(message);
    }

    private async Task<JsonElement?> RunScriptAsync(object request, CancellationToken ct)
    {
        (bool ok, string message, JsonElement? data) = await RunScriptCoreAsync(request, ct).ConfigureAwait(false);
        return ok ? data : throw new InvalidOperationException(message);
    }

    private async Task<(bool Ok, string Message, JsonElement? Data)> RunScriptCoreAsync(object request, CancellationToken ct)
    {
        string scriptPath = _scripts.Ensure(PrintingScripts.Script);
        string exe = Path.Combine(_systemDirectory, "WindowsPowerShell", "v1.0", "powershell.exe");
        string[] args = ["-NoLogo", "-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-File", scriptPath];
        PrintProcessResult r = await _process.RunAsync(exe, args, JsonSerializer.Serialize(request), ScriptTimeout, ct).ConfigureAwait(false);
        if (r.TimedOut)
        {
            return (false, "The printing script timed out.", null);
        }

        string line = r.StdOut.Split('\n').Select(l => l.Trim()).LastOrDefault(l => l.StartsWith('{')) ?? string.Empty;
        try
        {
            using JsonDocument doc = JsonDocument.Parse(line);
            JsonElement root = doc.RootElement;
            bool ok = root.TryGetProperty("ok", out JsonElement okElement) && okElement.ValueKind == JsonValueKind.True;
            string message = Str(root, "message");
            JsonElement? data = root.TryGetProperty("data", out JsonElement d) ? d.Clone() : null;
            return (ok, message, data);
        }
        catch (JsonException)
        {
            string detail = (r.StdErr.Length > 0 ? r.StdErr : r.StdOut).Trim();
            return (false, $"The printing script failed (exit code {r.ExitCode}). {(detail.Length > 300 ? detail[..300] : detail)}".Trim(), null);
        }
    }

    private static void Require(bool valid)
    {
        if (!valid)
        {
            throw new ArgumentException("Invalid printing request.");
        }
    }

    private static string Str(JsonElement element, string name) => element.ValueKind == JsonValueKind.Object && element.TryGetProperty(name, out JsonElement v) && v.ValueKind == JsonValueKind.String ? v.GetString() ?? string.Empty : string.Empty;
}

/// <summary>Reads the Point and Print and RPC settings. Read only.</summary>
public sealed class SystemPointAndPrintReader : IPointAndPrintReader
{
    public PointAndPrintSettings Read() => new(
        Dword(@"SOFTWARE\Policies\Microsoft\Windows NT\Printers\PointAndPrint", "RestrictDriverInstallationToAdministrators")
            ?? Dword(@"SOFTWARE\Microsoft\Windows NT\CurrentVersion\Printers\PointAndPrint", "RestrictDriverInstallationToAdministrators"),
        Dword(@"SOFTWARE\Policies\Microsoft\Windows NT\Printers\PointAndPrint", "NoWarningNoElevationOnInstall")
            ?? Dword(@"SOFTWARE\Microsoft\Windows NT\CurrentVersion\Printers\PointAndPrint", "NoWarningNoElevationOnInstall"),
        Dword(@"SOFTWARE\Policies\Microsoft\Windows NT\Printers\PointAndPrint", "UpdatePromptSettings")
            ?? Dword(@"SOFTWARE\Microsoft\Windows NT\CurrentVersion\Printers\PointAndPrint", "UpdatePromptSettings"),
        Dword(@"SOFTWARE\Policies\Microsoft\Windows NT\Printers\RPC", "RpcUseNamedPipeProtocol")
            ?? Dword(@"SYSTEM\CurrentControlSet\Control\Print", "RpcUseNamedPipeProtocol"),
        Dword(@"SOFTWARE\Policies\Microsoft\Windows NT\Printers\RPC", "RpcAuthnLevelPrivacyEnabled")
            ?? Dword(@"SYSTEM\CurrentControlSet\Control\Print", "RpcAuthnLevelPrivacyEnabled"));

    internal static int? Dword(string subKey, string name)
    {
        try
        {
            using RegistryKey? key = Registry.LocalMachine.OpenSubKey(subKey);
            return key?.GetValue(name) is int value ? value : null;
        }
        catch (Exception ex) when (ex is System.Security.SecurityException or UnauthorizedAccessException or IOException)
        {
            return null;
        }
    }
}

/// <summary>Windows protected print mode (policy or runtime state, read only).</summary>
public sealed class SystemWppState : IWppState
{
    public bool IsEnabled() =>
        SystemPointAndPrintReader.Dword(@"SOFTWARE\Policies\Microsoft\Windows NT\Printers\WPP", "WindowsProtectedPrintGroupPolicyState") == 1
        || SystemPointAndPrintReader.Dword(@"SYSTEM\CurrentControlSet\Control\Print\WPP", "WindowsProtectedPrintMode") == 1
        || SystemPointAndPrintReader.Dword(@"SYSTEM\CurrentControlSet\Control\Print", "WindowsProtectedPrintMode") == 1;
}
