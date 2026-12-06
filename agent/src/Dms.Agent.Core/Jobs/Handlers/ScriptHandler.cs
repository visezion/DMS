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

public sealed class ScriptHandler : IJobHandler
{
    private const int MaxEchoedCommandLength = 4000;
    private readonly IAgentPolicyProvider _policy;
    private readonly string? _auditPath;
    private readonly Func<string, CancellationToken, Task<(int ExitCode, string StdOut, string StdErr)>> _runner;

    public ScriptHandler()
        : this(AgentPolicyStore.Default, null)
    {
    }

    /// <param name="policy">The signed agent policy: <c>run_command</c> runs only when it enables it.</param>
    /// <param name="auditPath">The audit file (JSON lines); <c>null</c> uses the default folder.</param>
    /// <param name="runner">Runs the script (tests substitute a fake; the default is <c>cmd /c</c>).</param>
    public ScriptHandler(IAgentPolicyProvider policy, string? auditPath, Func<string, CancellationToken, Task<(int ExitCode, string StdOut, string StdErr)>>? runner = null)
    {
        _policy = policy;
        _auditPath = auditPath;
        _runner = runner ?? ProcessRunner.RunShellCommandAsync;
    }

    public string JobType => "run_command";

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        string script = envelope.Payload.TryGetValue("script", out var scriptObj) ? scriptObj?.ToString() ?? string.Empty : string.Empty;
        string computed = Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(script))).ToLowerInvariant();

        // Off unless the signed server policy enables it. DMS_RUN_COMMAND_ENABLED=false can only restrict further.
        RunCommandPolicy policy = _policy.Current.RunCommand;
        if (!policy.Enabled || string.Equals(Environment.GetEnvironmentVariable("DMS_RUN_COMMAND_ENABLED"), "false", StringComparison.OrdinalIgnoreCase))
        {
            Audit(envelope, script, computed, "refused_disabled", null, null, null);
            return ("failed", 1, new { error = "run_command is disabled (enable it with a signed agent policy)", error_code = "run_command_disabled", script_sha256 = computed });
        }

        if (string.IsNullOrWhiteSpace(script))
        {
            return ("failed", 1, new { error = "script missing" });
        }

        string scriptHash = envelope.Payload.TryGetValue("script_sha256", out var hashObj) ? hashObj?.ToString() ?? string.Empty : string.Empty;
        if (!string.IsNullOrWhiteSpace(scriptHash) && !string.Equals(computed, scriptHash, StringComparison.OrdinalIgnoreCase))
        {
            Audit(envelope, script, computed, "refused_hash_mismatch", null, null, null);
            return ("failed", 1, new { error = "script hash mismatch", expected_script_sha256 = computed });
        }
        scriptHash = computed;

        // The allowlist of the signed policy (when it has entries) and, as an additional restriction only, the legacy environment allowlist.
        if (policy.AllowlistSha256.Count > 0 && !policy.AllowlistSha256.Contains(scriptHash, StringComparer.OrdinalIgnoreCase))
        {
            Audit(envelope, script, computed, "refused_not_allowlisted", null, null, null);
            return ("failed", 1, new { error = "script hash not allowlisted", script_sha256 = scriptHash });
        }

        bool enforceAllowlist = string.Equals(Environment.GetEnvironmentVariable("DMS_RUN_COMMAND_ENFORCE_ALLOWLIST"), "true", StringComparison.OrdinalIgnoreCase);
        if (enforceAllowlist)
        {
            string allowedRaw = Environment.GetEnvironmentVariable("DMS_ALLOWED_SCRIPT_SHA256") ?? string.Empty;
            var allowed = allowedRaw.Split([',', ';', '\r', '\n'], StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries)
                .Select(x => x.ToLowerInvariant())
                .ToHashSet(StringComparer.OrdinalIgnoreCase);

            if (!allowed.Contains(scriptHash.ToLowerInvariant()))
            {
                Audit(envelope, script, computed, "refused_not_allowlisted", null, null, null);
                return ("failed", 1, new { error = "script hash not allowlisted", script_sha256 = scriptHash });
            }
        }

        bool approvalRequired = string.Equals(Environment.GetEnvironmentVariable("DMS_RUN_COMMAND_APPROVAL_REQUIRED"), "true", StringComparison.OrdinalIgnoreCase);
        if (approvalRequired)
        {
            bool approved = await IsScriptApprovedAsync(scriptHash, script, cancellationToken);
            if (!approved)
            {
                Audit(envelope, script, computed, "refused_not_approved", null, null, null);
                return ("failed", 1, new { error = "script awaiting runtime approval", script_sha256 = scriptHash });
            }
        }

        var result = await _runner(script, cancellationToken);
        string status = result.ExitCode == 0 ? "success" : "failed";
        string stdoutSha = Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(result.StdOut ?? string.Empty))).ToLowerInvariant();
        string stderrSha = Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(result.StdErr ?? string.Empty))).ToLowerInvariant();
        Audit(envelope, script, computed, status, result.ExitCode, stdoutSha, stderrSha);
        return (status, result.ExitCode, new
        {
            result.StdOut,
            result.StdErr,
            script_sha256 = scriptHash,
            command = script.Length <= MaxEchoedCommandLength ? script : script[..MaxEchoedCommandLength],
            stdout_output_sha256 = stdoutSha,
            stderr_output_sha256 = stderrSha,
        });
    }

    /// <summary>One JSON line per attempt (executed or refused) with the full command and the hashes of the output, in the SYSTEM-only folder.</summary>
    private void Audit(CommandEnvelopeDto envelope, string script, string scriptSha256, string outcome, int? exitCode, string? stdoutSha, string? stderrSha)
    {
        try
        {
            string path = _auditPath ?? Path.Combine(Environment.GetEnvironmentVariable("ProgramData") ?? @"C:\ProgramData", "DMS", "Security", "audit", "run-command.jsonl");
            string? directory = Path.GetDirectoryName(path);
            if (!string.IsNullOrEmpty(directory))
            {
                Directory.CreateDirectory(directory);
            }

            string line = JsonSerializer.Serialize(new Dictionary<string, object?>
            {
                ["at"] = DateTimeOffset.UtcNow.ToString("O"),
                ["command_id"] = envelope.CommandId,
                ["device_id"] = envelope.DeviceId,
                ["sequence"] = envelope.Sequence,
                ["outcome"] = outcome,
                ["exit_code"] = exitCode,
                ["script_sha256"] = scriptSha256,
                ["script"] = script,
                ["stdout_sha256"] = stdoutSha,
                ["stderr_sha256"] = stderrSha,
            });
            lock (AuditGate)
            {
                if (File.Exists(path) && new FileInfo(path).Length > 5 * 1024 * 1024)
                {
                    File.Move(path, path + ".1", true);
                }

                File.AppendAllText(path, line + Environment.NewLine);
            }
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // The audit file is best effort; the result carries the same facts.
        }
    }

    private static readonly object AuditGate = new();

    private static async Task<bool> IsScriptApprovedAsync(string scriptHash, string script, CancellationToken cancellationToken)
    {
        bool interactive = string.Equals(Environment.GetEnvironmentVariable("DMS_RUN_COMMAND_INTERACTIVE_APPROVAL"), "true", StringComparison.OrdinalIgnoreCase);
        if (interactive && Environment.UserInteractive)
        {
            Console.WriteLine("DMS Script Approval Required");
            Console.WriteLine($"SHA256: {scriptHash}");
            Console.WriteLine("Approve execution? [y/N]");
            string? input = await Task.Run(Console.ReadLine, cancellationToken);
            if (string.Equals(input?.Trim(), "y", StringComparison.OrdinalIgnoreCase) || string.Equals(input?.Trim(), "yes", StringComparison.OrdinalIgnoreCase))
            {
                return true;
            }
        }

        string baseDir = Environment.GetEnvironmentVariable("ProgramData")
            ?? Environment.GetFolderPath(Environment.SpecialFolder.CommonApplicationData)
            ?? @"C:\ProgramData";
        string dmsDir = Path.Combine(baseDir, "DMS");
        Directory.CreateDirectory(dmsDir);

        string approvedFile = Path.Combine(dmsDir, "script-approvals.txt");
        if (File.Exists(approvedFile))
        {
            var approved = (await File.ReadAllLinesAsync(approvedFile, cancellationToken))
                .Select(x => x.Trim().ToLowerInvariant())
                .Where(x => x.Length == 64)
                .ToHashSet(StringComparer.OrdinalIgnoreCase);
            if (approved.Contains(scriptHash.ToLowerInvariant()))
            {
                return true;
            }
        }

        string pendingFile = Path.Combine(dmsDir, "script-approval-pending.log");
        string pendingLine = $"{DateTimeOffset.UtcNow:O}\t{scriptHash}\t{script.Replace('\r', ' ').Replace('\n', ' ')}";
        await File.AppendAllTextAsync(pendingFile, pendingLine + Environment.NewLine, cancellationToken);
        return false;
    }
}
