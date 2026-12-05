using System.Diagnostics;
using System.IO.Compression;
using System.Net;
using System.Net.Http;
using System.Net.Sockets;
using System.Security.Cryptography;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;
using System.Text.RegularExpressions;
using System.Runtime.InteropServices;
using System.Security.Principal;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protection.Handlers;
using Dms.Agent.Core.Protection.Platform;
using Dms.Agent.Core.Protocol;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Security;
using Dms.Agent.Core.Transport;
using Microsoft.Win32;

namespace Dms.Agent.Core.Jobs.Handlers;

internal static class SnapshotJobSupport
{
    public static JsonElement ToPayloadElement(Dictionary<string, object?> payload)
        => JsonSerializer.Deserialize<JsonElement>(JsonSerializer.Serialize(payload));

    public static string ReadString(JsonElement payload, string key, string fallback = "")
    {
        if (payload.ValueKind == JsonValueKind.Object
            && payload.TryGetProperty(key, out var node)
            && node.ValueKind == JsonValueKind.String)
        {
            return node.GetString() ?? fallback;
        }

        return fallback;
    }

    public static bool ReadBool(JsonElement payload, string key, bool fallback = false)
    {
        if (payload.ValueKind == JsonValueKind.Object && payload.TryGetProperty(key, out var node))
        {
            if (node.ValueKind is JsonValueKind.True or JsonValueKind.False)
            {
                return node.GetBoolean();
            }

            if (node.ValueKind == JsonValueKind.String && bool.TryParse(node.GetString(), out bool parsed))
            {
                return parsed;
            }
        }

        return fallback;
    }

    public static int? ReadInt(JsonElement payload, params string[] keys)
    {
        if (payload.ValueKind != JsonValueKind.Object)
        {
            return null;
        }

        foreach (string key in keys)
        {
            if (!payload.TryGetProperty(key, out var node))
            {
                continue;
            }

            if (node.ValueKind == JsonValueKind.Number && node.TryGetInt32(out int value))
            {
                return value;
            }

            if (node.ValueKind == JsonValueKind.String && int.TryParse(node.GetString(), out value))
            {
                return value;
            }
        }

        return null;
    }

    public static List<string> ReadStringList(JsonElement payload, string key)
    {
        var result = new List<string>();
        if (payload.ValueKind != JsonValueKind.Object || !payload.TryGetProperty(key, out var node))
        {
            return result;
        }

        if (node.ValueKind == JsonValueKind.Array)
        {
            foreach (var item in node.EnumerateArray())
            {
                if (item.ValueKind == JsonValueKind.String)
                {
                    string value = (item.GetString() ?? string.Empty).Trim();
                    if (value.Length > 0)
                    {
                        result.Add(value);
                    }
                }
            }

            return result;
        }

        if (node.ValueKind == JsonValueKind.String)
        {
            string value = (node.GetString() ?? string.Empty).Trim();
            if (value.Length > 0)
            {
                result.Add(value);
            }
        }

        return result;
    }

    public static string EscapePowerShellSingleQuotedString(string input)
        => (input ?? string.Empty).Replace("'", "''");

    public static async Task<(int ExitCode, string StdOut, string StdErr)> RunPowerShellScriptAsync(string script, CancellationToken cancellationToken)
    {
        string tempPath = Path.Combine(Path.GetTempPath(), $"dms-snapshot-{Guid.NewGuid():N}.ps1");
        await File.WriteAllTextAsync(tempPath, script, cancellationToken);
        try
        {
            return await ProcessRunner.RunAsync("powershell.exe", $"-NoProfile -ExecutionPolicy Bypass -File \"{tempPath}\"", cancellationToken);
        }
        finally
        {
            try
            {
                if (File.Exists(tempPath))
                {
                    File.Delete(tempPath);
                }
            }
            catch
            {
                // Ignore cleanup failures for temp script.
            }
        }
    }

    public static string Truncate(string? value, int maxLength = 4096)
    {
        string text = value ?? string.Empty;
        return text.Length <= maxLength ? text : text[..maxLength];
    }

    public static bool IsWindows()
        => RuntimeInformation.IsOSPlatform(OSPlatform.Windows);

    public static HttpClient CreateHookHttpClient()
    {
        int timeoutSeconds = 120;
        string? raw = Environment.GetEnvironmentVariable("DMS_SNAPSHOT_HOOK_TIMEOUT_SECONDS");
        if (!string.IsNullOrWhiteSpace(raw) && int.TryParse(raw, out int parsed))
        {
            timeoutSeconds = Math.Clamp(parsed, 5, 600);
        }

        return new HttpClient
        {
            Timeout = TimeSpan.FromSeconds(timeoutSeconds),
        };
    }
}

public sealed class SnapshotCreateHandler : IJobHandler
{
    public string JobType => "create_snapshot";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        JsonElement payload = SnapshotJobSupport.ToPayloadElement(envelope.Payload);
        string provider = SnapshotJobSupport.ReadString(payload, "provider", "windows_restore_point").Trim().ToLowerInvariant();
        if (string.IsNullOrWhiteSpace(provider))
        {
            provider = "windows_restore_point";
        }

        bool dryRun = SnapshotJobSupport.ReadBool(payload, "dry_run", false);
        if (provider == "external_hook")
        {
            return await ExecuteExternalHookAsync(envelope, payload, dryRun, cancellationToken);
        }

        if (!SnapshotJobSupport.IsWindows())
        {
            return ("failed", 1, new { error = "create_snapshot currently supports Windows endpoints or provider=external_hook" });
        }

        string label = SnapshotJobSupport.ReadString(payload, "label", $"DMS-{DateTime.UtcNow:yyyyMMddHHmmss}").Trim();
        if (string.IsNullOrWhiteSpace(label))
        {
            label = $"DMS-{DateTime.UtcNow:yyyyMMddHHmmss}";
        }
        if (label.Length > 250)
        {
            label = label[..250];
        }

        string restorePointType = SnapshotJobSupport.ReadString(payload, "restore_point_type", "MODIFY_SETTINGS").Trim().ToUpperInvariant();
        if (string.IsNullOrWhiteSpace(restorePointType))
        {
            restorePointType = "MODIFY_SETTINGS";
        }
        string restoreDrive = NormalizeRestorePointDrive(
            SnapshotJobSupport.ReadString(payload, "restore_drive", string.Empty),
            Environment.GetEnvironmentVariable("SystemDrive") ?? "C:"
        );

        bool includeVss = SnapshotJobSupport.ReadBool(payload, "include_vss", false);
        bool failOnVssError = SnapshotJobSupport.ReadBool(payload, "fail_on_vss_error", false);
        var vssVolumes = SnapshotJobSupport.ReadStringList(payload, "vss_volumes");
        if (includeVss && vssVolumes.Count == 0)
        {
            vssVolumes.Add("C:");
        }

        if (dryRun)
        {
            return ("success", 0, new
            {
                dry_run = true,
                provider,
                label,
                restore_point_type = restorePointType,
                include_vss = includeVss,
                vss_volumes = vssVolumes,
                fail_on_vss_error = failOnVssError,
            });
        }

        string escapedLabel = SnapshotJobSupport.EscapePowerShellSingleQuotedString(label);
        string escapedType = SnapshotJobSupport.EscapePowerShellSingleQuotedString(restorePointType);
        string escapedDrive = SnapshotJobSupport.EscapePowerShellSingleQuotedString(restoreDrive);
        string ps = string.Join(Environment.NewLine, new[]
        {
            "$ErrorActionPreference='Stop'",
            $"$label='{escapedLabel}'",
            $"$rtype='{escapedType}'",
            $"$drive='{escapedDrive}'",
            "if ($drive -notmatch '^[A-Za-z]:\\\\$') { throw \"restore_drive must be like C:\\\\\" }",
            "$svcList = @('VSS','swprv')",
            "foreach ($svc in $svcList) {",
            "  try { Set-Service -Name $svc -StartupType Manual -ErrorAction SilentlyContinue } catch {}",
            "  try { Start-Service -Name $svc -ErrorAction SilentlyContinue } catch {}",
            "}",
            "try { Enable-ComputerRestore -Drive $drive -ErrorAction SilentlyContinue } catch {}",
            "Checkpoint-Computer -Description $label -RestorePointType $rtype | Out-Null",
            "$rp = Get-ComputerRestorePoint | Sort-Object SequenceNumber -Descending | Select-Object -First 1",
            "if ($null -eq $rp) { throw 'Restore point created but not found in Get-ComputerRestorePoint output.' }",
            "$result = [ordered]@{",
            "  sequence_number = [int]$rp.SequenceNumber",
            "  description = [string]$rp.Description",
            "  creation_time = [string]$rp.CreationTime",
            "  event_type = [int]$rp.EventType",
            "  restore_point_type = [int]$rp.RestorePointType",
            "}",
            "$result | ConvertTo-Json -Compress",
        });

        var createResult = await SnapshotJobSupport.RunPowerShellScriptAsync(ps, cancellationToken);
        if (createResult.ExitCode != 0)
        {
            return ("failed", createResult.ExitCode, new
            {
                error = "restore point creation failed",
                provider,
                label,
                restore_point_type = restorePointType,
                restore_drive = restoreDrive,
                stdout = SnapshotJobSupport.Truncate(createResult.StdOut),
                stderr = SnapshotJobSupport.Truncate(createResult.StdErr),
            });
        }

        JsonElement? restorePointInfo = null;
        try
        {
            string output = (createResult.StdOut ?? string.Empty).Trim();
            if (!string.IsNullOrWhiteSpace(output))
            {
                restorePointInfo = JsonSerializer.Deserialize<JsonElement>(output);
            }
        }
        catch
        {
            // Keep operation successful even if parser fails.
        }

        var vssResults = new List<object>();
        int vssFailures = 0;
        if (includeVss)
        {
            foreach (string rawVolume in vssVolumes)
            {
                string volume = NormalizeVssVolume(rawVolume);
                if (string.IsNullOrWhiteSpace(volume))
                {
                    vssResults.Add(new { volume = rawVolume, success = false, error = "invalid volume" });
                    vssFailures++;
                    continue;
                }

                var vssResult = await ProcessRunner.RunAsync("vssadmin.exe", $"create shadow /for={volume}", cancellationToken);
                bool success = vssResult.ExitCode == 0;
                if (!success)
                {
                    vssFailures++;
                }

                vssResults.Add(new
                {
                    volume,
                    success,
                    exit_code = vssResult.ExitCode,
                    stdout = SnapshotJobSupport.Truncate(vssResult.StdOut),
                    stderr = SnapshotJobSupport.Truncate(vssResult.StdErr),
                });
            }
        }

        if (includeVss && failOnVssError && vssFailures > 0)
        {
            return ("failed", 1, new
            {
                error = "restore point created, but one or more VSS shadow-copy steps failed",
                provider,
                label,
                restore_point = restorePointInfo,
                vss_results = vssResults,
                vss_failures = vssFailures,
            });
        }

        return ("success", 0, new
        {
            provider,
            label,
            restore_point_type = restorePointType,
            restore_drive = restoreDrive,
            restore_point = restorePointInfo,
            include_vss = includeVss,
            vss_results = vssResults,
            vss_failures = vssFailures,
        });
    }

    private static string NormalizeRestorePointDrive(string rawDrive, string fallbackDrive)
    {
        static string normalize(string value)
        {
            string trimmed = (value ?? string.Empty).Trim();
            if (trimmed.Length >= 2 && char.IsLetter(trimmed[0]) && trimmed[1] == ':')
            {
                return $"{char.ToUpperInvariant(trimmed[0])}:\\";
            }
            return string.Empty;
        }

        string normalized = normalize(rawDrive);
        if (!string.IsNullOrWhiteSpace(normalized))
        {
            return normalized;
        }

        normalized = normalize(fallbackDrive);
        return string.IsNullOrWhiteSpace(normalized) ? "C:\\" : normalized;
    }

    private static string NormalizeVssVolume(string raw)
    {
        string value = (raw ?? string.Empty).Trim();
        if (value.Length == 0)
        {
            return string.Empty;
        }

        if (value.Length >= 2 && char.IsLetter(value[0]) && value[1] == ':')
        {
            return value[..2].ToUpperInvariant();
        }

        return string.Empty;
    }

    private static async Task<(string Status, int ExitCode, object? Result)> ExecuteExternalHookAsync(
        CommandEnvelopeDto envelope,
        JsonElement payload,
        bool dryRun,
        CancellationToken cancellationToken)
    {
        string hookUrl = SnapshotJobSupport.ReadString(payload, "hook_url", string.Empty).Trim();
        if (string.IsNullOrWhiteSpace(hookUrl))
        {
            return ("failed", 1, new { error = "provider=external_hook requires payload.hook_url" });
        }

        string methodRaw = SnapshotJobSupport.ReadString(payload, "hook_method", "POST").Trim().ToUpperInvariant();
        HttpMethod method = methodRaw switch
        {
            "GET" => HttpMethod.Get,
            "PUT" => HttpMethod.Put,
            "PATCH" => HttpMethod.Patch,
            _ => HttpMethod.Post,
        };

        if (dryRun)
        {
            return ("success", 0, new
            {
                dry_run = true,
                provider = "external_hook",
                hook_url = hookUrl,
                hook_method = method.Method,
                action = "create_snapshot",
            });
        }

        using var client = SnapshotJobSupport.CreateHookHttpClient();
        using var request = new HttpRequestMessage(method, hookUrl);
        var body = new Dictionary<string, object?>
        {
            ["action"] = "create_snapshot",
            ["command_id"] = envelope.CommandId,
            ["device_id"] = envelope.DeviceId,
            ["requested_at"] = DateTimeOffset.UtcNow.ToString("O"),
        };
        if (payload.ValueKind == JsonValueKind.Object && payload.TryGetProperty("hook_body", out var hookBody))
        {
            body["hook_body"] = JsonSerializer.Deserialize<object?>(hookBody.GetRawText());
        }
        else
        {
            body["payload"] = JsonSerializer.Deserialize<object?>(payload.GetRawText());
        }

        if (method != HttpMethod.Get)
        {
            request.Content = new StringContent(JsonSerializer.Serialize(body), Encoding.UTF8, "application/json");
        }

        if (payload.ValueKind == JsonValueKind.Object
            && payload.TryGetProperty("hook_headers", out var headersNode)
            && headersNode.ValueKind == JsonValueKind.Object)
        {
            foreach (var property in headersNode.EnumerateObject())
            {
                string headerValue = property.Value.ValueKind == JsonValueKind.String
                    ? (property.Value.GetString() ?? string.Empty)
                    : property.Value.GetRawText();
                if (!string.IsNullOrWhiteSpace(property.Name) && !string.IsNullOrWhiteSpace(headerValue))
                {
                    request.Headers.TryAddWithoutValidation(property.Name, headerValue);
                }
            }
        }

        using var response = await client.SendAsync(request, cancellationToken);
        string responseBody = await response.Content.ReadAsStringAsync(cancellationToken);
        if (!response.IsSuccessStatusCode)
        {
            return ("failed", 1, new
            {
                error = "external_hook request failed",
                status_code = (int)response.StatusCode,
                hook_url = hookUrl,
                response = SnapshotJobSupport.Truncate(responseBody),
            });
        }

        return ("success", 0, new
        {
            provider = "external_hook",
            hook_url = hookUrl,
            hook_method = method.Method,
            status_code = (int)response.StatusCode,
            response = SnapshotJobSupport.Truncate(responseBody),
        });
    }
}

public sealed class SnapshotRestoreHandler : IJobHandler
{
    public string JobType => "restore_snapshot";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        JsonElement payload = SnapshotJobSupport.ToPayloadElement(envelope.Payload);
        string provider = SnapshotJobSupport.ReadString(payload, "provider", "windows_restore_point").Trim().ToLowerInvariant();
        if (string.IsNullOrWhiteSpace(provider))
        {
            provider = "windows_restore_point";
        }
        bool dryRun = SnapshotJobSupport.ReadBool(payload, "dry_run", false);

        if (provider == "external_hook")
        {
            return await ExecuteExternalHookAsync(envelope, payload, dryRun, cancellationToken);
        }

        if (!SnapshotJobSupport.IsWindows())
        {
            return ("failed", 1, new { error = "restore_snapshot currently supports Windows endpoints or provider=external_hook" });
        }

        int? sequence = SnapshotJobSupport.ReadInt(payload, "restore_point_sequence", "sequence_number", "sequence");
        string description = SnapshotJobSupport.ReadString(payload, "restore_point_description", SnapshotJobSupport.ReadString(payload, "label", string.Empty)).Trim();
        bool rebootNow = SnapshotJobSupport.ReadBool(payload, "reboot_now", true);
        string rebootCommand = SnapshotJobSupport.ReadString(payload, "reboot_command", "shutdown.exe /r /t 0").Trim();
        if (string.IsNullOrWhiteSpace(rebootCommand))
        {
            rebootCommand = "shutdown.exe /r /t 0";
        }

        if (!sequence.HasValue && string.IsNullOrWhiteSpace(description))
        {
            return ("failed", 1, new { error = "restore_snapshot requires payload.restore_point_sequence or payload.restore_point_description" });
        }

        if (dryRun)
        {
            return ("success", 0, new
            {
                dry_run = true,
                provider,
                restore_point_sequence = sequence,
                restore_point_description = description,
                reboot_now = rebootNow,
                reboot_command = rebootCommand,
            });
        }

        string restoreScript;
        if (sequence.HasValue)
        {
            restoreScript = string.Join(Environment.NewLine, new[]
            {
                "$ErrorActionPreference='Stop'",
                $"$seq = {sequence.Value}",
                "Restore-Computer -RestorePoint $seq -Confirm:$false",
                "$result = [ordered]@{ restored_sequence = $seq }",
                "$result | ConvertTo-Json -Compress",
            });
        }
        else
        {
            string escapedDescription = SnapshotJobSupport.EscapePowerShellSingleQuotedString(description);
            restoreScript = string.Join(Environment.NewLine, new[]
            {
                "$ErrorActionPreference='Stop'",
                $"$desc = '{escapedDescription}'",
                "$rp = Get-ComputerRestorePoint | Where-Object { $_.Description -eq $desc } | Sort-Object SequenceNumber -Descending | Select-Object -First 1",
                "if ($null -eq $rp) { throw \"No restore point found with description: $desc\" }",
                "Restore-Computer -RestorePoint $rp.SequenceNumber -Confirm:$false",
                "$result = [ordered]@{ restored_sequence = [int]$rp.SequenceNumber; description = [string]$rp.Description }",
                "$result | ConvertTo-Json -Compress",
            });
        }

        var restoreResult = await SnapshotJobSupport.RunPowerShellScriptAsync(restoreScript, cancellationToken);
        if (restoreResult.ExitCode != 0)
        {
            return ("failed", restoreResult.ExitCode, new
            {
                error = "restore snapshot command failed",
                provider,
                restore_point_sequence = sequence,
                restore_point_description = description,
                stdout = SnapshotJobSupport.Truncate(restoreResult.StdOut),
                stderr = SnapshotJobSupport.Truncate(restoreResult.StdErr),
            });
        }

        JsonElement? restoreInfo = null;
        try
        {
            string output = (restoreResult.StdOut ?? string.Empty).Trim();
            if (!string.IsNullOrWhiteSpace(output))
            {
                restoreInfo = JsonSerializer.Deserialize<JsonElement>(output);
            }
        }
        catch
        {
            // Keep operation successful even if output parsing fails.
        }

        if (!rebootNow)
        {
            return ("success", 0, new
            {
                provider,
                restored = restoreInfo,
                reboot_queued = false,
                message = "snapshot restore executed; reboot deferred by payload",
            });
        }

        var rebootResult = await ProcessRunner.RunAsync("cmd.exe", $"/c {rebootCommand}", cancellationToken);
        if (rebootResult.ExitCode != 0)
        {
            return ("failed", rebootResult.ExitCode, new
            {
                error = "snapshot restore executed but reboot command failed",
                provider,
                restored = restoreInfo,
                reboot_command = rebootCommand,
                reboot_stdout = SnapshotJobSupport.Truncate(rebootResult.StdOut),
                reboot_stderr = SnapshotJobSupport.Truncate(rebootResult.StdErr),
            });
        }

        return ("success", 0, new
        {
            provider,
            restored = restoreInfo,
            reboot_queued = true,
            reboot_command = rebootCommand,
        });
    }

    private static async Task<(string Status, int ExitCode, object? Result)> ExecuteExternalHookAsync(
        CommandEnvelopeDto envelope,
        JsonElement payload,
        bool dryRun,
        CancellationToken cancellationToken)
    {
        string hookUrl = SnapshotJobSupport.ReadString(payload, "hook_url", string.Empty).Trim();
        if (string.IsNullOrWhiteSpace(hookUrl))
        {
            return ("failed", 1, new { error = "provider=external_hook requires payload.hook_url" });
        }

        string methodRaw = SnapshotJobSupport.ReadString(payload, "hook_method", "POST").Trim().ToUpperInvariant();
        HttpMethod method = methodRaw switch
        {
            "GET" => HttpMethod.Get,
            "PUT" => HttpMethod.Put,
            "PATCH" => HttpMethod.Patch,
            _ => HttpMethod.Post,
        };

        if (dryRun)
        {
            return ("success", 0, new
            {
                dry_run = true,
                provider = "external_hook",
                hook_url = hookUrl,
                hook_method = method.Method,
                action = "restore_snapshot",
            });
        }

        using var client = SnapshotJobSupport.CreateHookHttpClient();
        using var request = new HttpRequestMessage(method, hookUrl);
        var body = new Dictionary<string, object?>
        {
            ["action"] = "restore_snapshot",
            ["command_id"] = envelope.CommandId,
            ["device_id"] = envelope.DeviceId,
            ["requested_at"] = DateTimeOffset.UtcNow.ToString("O"),
        };
        if (payload.ValueKind == JsonValueKind.Object && payload.TryGetProperty("hook_body", out var hookBody))
        {
            body["hook_body"] = JsonSerializer.Deserialize<object?>(hookBody.GetRawText());
        }
        else
        {
            body["payload"] = JsonSerializer.Deserialize<object?>(payload.GetRawText());
        }

        if (method != HttpMethod.Get)
        {
            request.Content = new StringContent(JsonSerializer.Serialize(body), Encoding.UTF8, "application/json");
        }

        if (payload.ValueKind == JsonValueKind.Object
            && payload.TryGetProperty("hook_headers", out var headersNode)
            && headersNode.ValueKind == JsonValueKind.Object)
        {
            foreach (var property in headersNode.EnumerateObject())
            {
                string headerValue = property.Value.ValueKind == JsonValueKind.String
                    ? (property.Value.GetString() ?? string.Empty)
                    : property.Value.GetRawText();
                if (!string.IsNullOrWhiteSpace(property.Name) && !string.IsNullOrWhiteSpace(headerValue))
                {
                    request.Headers.TryAddWithoutValidation(property.Name, headerValue);
                }
            }
        }

        using var response = await client.SendAsync(request, cancellationToken);
        string responseBody = await response.Content.ReadAsStringAsync(cancellationToken);
        if (!response.IsSuccessStatusCode)
        {
            return ("failed", 1, new
            {
                error = "external_hook request failed",
                status_code = (int)response.StatusCode,
                hook_url = hookUrl,
                response = SnapshotJobSupport.Truncate(responseBody),
            });
        }

        return ("success", 0, new
        {
            provider = "external_hook",
            hook_url = hookUrl,
            hook_method = method.Method,
            status_code = (int)response.StatusCode,
            response = SnapshotJobSupport.Truncate(responseBody),
        });
    }
}
