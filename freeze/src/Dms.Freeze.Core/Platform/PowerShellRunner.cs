using System.Text;
using System.Text.Json;
using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Platform;

/// <summary>Outcome of a PowerShell script run. Data comes back as one JSON document.</summary>
public sealed class PowerShellResult
{
    public bool Started { get; init; }

    public bool TimedOut { get; init; }

    public int ExitCode { get; init; }

    public string StandardError { get; init; } = string.Empty;

    /// <summary>The JSON the script returned; <c>null</c> when it produced none.</summary>
    public JsonElement? Json { get; init; }

    /// <summary>Set when the wrapper caught an unhandled exception inside the script body.</summary>
    public string? FatalMessage { get; init; }

    public string? FatalType { get; init; }

    public string? StartError { get; init; }

    /// <summary>True when the script ran to completion and returned data.</summary>
    public bool Ok => Started && !TimedOut && Json is not null && FatalMessage is null;

    public string Describe()
    {
        if (!Started)
        {
            return $"powershell did not start: {StartError}";
        }

        if (TimedOut)
        {
            return "powershell timed out";
        }

        if (FatalMessage is not null)
        {
            return $"powershell script failed ({FatalType}): {FatalMessage}";
        }

        if (Json is null)
        {
            string err = StandardError.Trim();
            return $"powershell returned no data (exit {ExitCode}){(err.Length > 0 ? ": " + Truncate(err, 300) : string.Empty)}";
        }

        return "ok";
    }

    private static string Truncate(string text, int max) => text.Length <= max ? text : text[..max] + "...";
}

/// <summary>
/// Runs PowerShell scripts through <see cref="IProcessRunner"/> without any quoting hazards: the script is passed as
/// <c>-EncodedCommand</c>, input data travels in an environment variable as base64 JSON (never interpolated into code)
/// and the result comes back as base64 JSON on a marker line (so console code pages cannot corrupt it).
/// </summary>
public sealed class PowerShellRunner
{
    internal const string Marker = "DMSFREEZE_JSON:";
    internal const string InputVariable = "DMSFREEZE_INPUT";

    private const string Prelude = """
        $ErrorActionPreference = 'Stop'
        $ProgressPreference = 'SilentlyContinue'
        $WarningPreference = 'SilentlyContinue'
        $InformationPreference = 'SilentlyContinue'
        function ConvertTo-DmsBase64([string]$text) { [Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($text)) }
        $in = $null
        if ($env:DMSFREEZE_INPUT) {
          $in = [Text.Encoding]::UTF8.GetString([Convert]::FromBase64String($env:DMSFREEZE_INPUT)) | ConvertFrom-Json
        }
        try {
          $__result = & {
        """;

    private const string Epilogue = """
          }
        } catch {
          $e = $_.Exception
          $native = ''
          try { $native = [string]$e.NativeErrorCode } catch { }
          $__result = [ordered]@{ __fatal = [ordered]@{ type = $e.GetType().Name; message = $e.Message; native = $native } }
        }
        $__json = $__result | ConvertTo-Json -Depth 8 -Compress
        Write-Output ('DMSFREEZE_JSON:' + (ConvertTo-DmsBase64 $__json))
        """;

    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;

    public PowerShellRunner(IProcessRunner runner, IPlatform platform)
    {
        _runner = runner;
        _platform = platform;
    }

    /// <summary>Absolute path of Windows PowerShell 5.1 (never resolved through PATH).</summary>
    public string PowerShellPath => Path.Combine(_platform.SystemDirectory, "WindowsPowerShell", "v1.0", "powershell.exe");

    public async Task<PowerShellResult> RunAsync(string scriptBody, object? input, TimeSpan timeout, CancellationToken cancellationToken)
    {
        string script = Prelude + Environment.NewLine + scriptBody + Environment.NewLine + Epilogue;
        string encoded = Convert.ToBase64String(Encoding.Unicode.GetBytes(script));

        Dictionary<string, string>? environment = null;
        if (input is not null)
        {
            environment = new Dictionary<string, string>
            {
                [InputVariable] = Convert.ToBase64String(Encoding.UTF8.GetBytes(FreezeJson.Serialize(input))),
            };
        }

        var request = new ProcessRequest(
            PowerShellPath,
            ["-NoProfile", "-NonInteractive", "-ExecutionPolicy", "Bypass", "-EncodedCommand", encoded],
            timeout)
        {
            Environment = environment,
        };

        ProcessResult result = await _runner.RunAsync(request, cancellationToken).ConfigureAwait(false);
        return Parse(result);
    }

    internal static PowerShellResult Parse(ProcessResult result)
    {
        if (!result.Started)
        {
            return new PowerShellResult { Started = false, StartError = result.StartError, ExitCode = result.ExitCode };
        }

        if (result.TimedOut)
        {
            return new PowerShellResult { Started = true, TimedOut = true, ExitCode = result.ExitCode, StandardError = result.StandardError };
        }

        string? line = result.StandardOutput
            .Split('\n')
            .Select(l => l.Trim())
            .LastOrDefault(l => l.StartsWith(Marker, StringComparison.Ordinal));

        if (line is null)
        {
            return new PowerShellResult { Started = true, ExitCode = result.ExitCode, StandardError = result.StandardError };
        }

        try
        {
            byte[] bytes = Convert.FromBase64String(line[Marker.Length..]);
            using var document = JsonDocument.Parse(bytes);
            JsonElement root = document.RootElement.Clone();
            if (root.ValueKind == JsonValueKind.Object && root.TryGetProperty("__fatal", out JsonElement fatal))
            {
                return new PowerShellResult
                {
                    Started = true,
                    ExitCode = result.ExitCode,
                    StandardError = result.StandardError,
                    FatalType = GetString(fatal, "type"),
                    FatalMessage = GetString(fatal, "message") ?? "unknown error",
                };
            }

            return new PowerShellResult { Started = true, ExitCode = result.ExitCode, StandardError = result.StandardError, Json = root };
        }
        catch (Exception ex) when (ex is FormatException or JsonException)
        {
            return new PowerShellResult
            {
                Started = true,
                ExitCode = result.ExitCode,
                StandardError = result.StandardError,
                FatalType = ex.GetType().Name,
                FatalMessage = "script output was not valid JSON",
            };
        }
    }

    private static string? GetString(JsonElement element, string name) =>
        element.ValueKind == JsonValueKind.Object && element.TryGetProperty(name, out JsonElement value) && value.ValueKind == JsonValueKind.String
            ? value.GetString()
            : null;
}
