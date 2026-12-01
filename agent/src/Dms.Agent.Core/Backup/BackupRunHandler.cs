using System.Security.Cryptography;
using System.Text.Json;
using System.Text.RegularExpressions;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Backup;

/// <summary>
/// <c>backup_run</c>: optional endpoint file backup with restic (BSD-2-Clause). DMS does not install restic: the policy names its path and SHA-256 and this handler
/// refuses to start any file that does not match, so the job can never be turned into "run this program". Actions (payload <c>action</c>):
/// <list type="bullet">
/// <item><c>init</c>: create this PC's key pair (once) and return its public key; the server then seals repository credentials to it.</item>
/// <item><c>run</c>: open <c>sealed_credentials</c> with this PC's key, create the repository when it is new, back up <c>paths</c> (user data only), apply <c>keep_last</c>.</item>
/// <item><c>snapshots</c>: list the snapshots of the repository.</item>
/// <item><c>restore</c>: restore one snapshot (optionally one path) into a NEW folder below <c>restore_root</c>; never over the original files.</item>
/// </list>
/// Credentials exist in memory and in the environment of the one restic process only; every message that leaves this handler is scrubbed of them. On a DMS Freeze PC the
/// data to protect must live in persistent folders or on a data drive, and a restore folder on the frozen volume is discarded at the next restart.
/// </summary>
public sealed class BackupRunHandler(IBackupKeyStore keys, IResticRunner restic, Func<DateTimeOffset>? clock = null) : IJobHandler
{
    public const string Type = "backup_run";
    public static readonly TimeSpan Deadline = TimeSpan.FromHours(6);
    private static readonly Regex Hex = new("^[0-9a-f]{8,64}$", RegexOptions.Compiled);
    private static readonly Regex EnvName = new("^[A-Z][A-Z0-9_]{1,40}$", RegexOptions.Compiled);
    private readonly Func<DateTimeOffset> _clock = clock ?? (() => DateTimeOffset.UtcNow);

    public string JobType => Type;

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken)
    {
        PayloadReader payload = PayloadReader.From(envelope);
        string action;
        try
        {
            action = payload.RequireString("action");
        }
        catch (PayloadException ex)
        {
            return Failed("E_PAYLOAD", ex.Message);
        }

        try
        {
            using var deadline = CancellationTokenSource.CreateLinkedTokenSource(cancellationToken);
            deadline.CancelAfter(Deadline);

            return action switch
            {
                "init" => Init(),
                "run" or "snapshots" or "restore" => await WithRepositoryAsync(envelope, payload, action, deadline.Token).ConfigureAwait(false),
                _ => Failed("E_ACTION", "Unknown backup action."),
            };
        }
        catch (OperationCanceledException) when (cancellationToken.IsCancellationRequested)
        {
            throw;
        }
        catch (OperationCanceledException)
        {
            return Failed("E_TIMEOUT", "The backup did not finish in time and was stopped.");
        }
        catch (Exception ex) when (ex is not OutOfMemoryException)
        {
            return Failed("E_FAILED", ex.GetType().Name + ": " + ex.Message);
        }
    }

    private (string, int, object?) Init()
    {
        BackupKeyInfo key = keys.EnsureKey();

        return ("success", 0, new Dictionary<string, object?> { ["public_key"] = key.PublicKeySpkiBase64, ["key_id"] = key.KeyId });
    }

    private async Task<(string, int, object?)> WithRepositoryAsync(CommandEnvelopeDto envelope, PayloadReader payload, string action, CancellationToken ct)
    {
        string repository, exe, exeSha, sealedCreds, keyId;
        try
        {
            repository = payload.RequireString("repository");
            exe = payload.RequireString("restic_path");
            exeSha = payload.RequireString("restic_sha256").ToLowerInvariant();
            sealedCreds = payload.RequireString("sealed_credentials");
            keyId = payload.RequireString("key_id");
        }
        catch (PayloadException ex)
        {
            return Failed("E_PAYLOAD", ex.Message);
        }

        if (repository.IndexOfAny(['\r', '\n', '\0', '"']) >= 0)
        {
            return Failed("E_PAYLOAD", "The repository is not valid.");
        }

        // 1. Only the restic binary the administrator named by hash.
        string? exeProblem = CheckExecutable(exe, exeSha);
        if (exeProblem is not null)
        {
            return Failed("E_RESTIC", exeProblem);
        }

        // 2. Credentials: only this PC's key opens them.
        using ECDiffieHellman? priv = keys.LoadPrivate();
        if (priv is null)
        {
            return Failed("E_NO_KEY", "This computer has no backup key yet (run the key exchange first).");
        }

        Dictionary<string, string> env;
        string password;
        try
        {
            string json = BackupSealedCredentials.Open(sealedCreds, priv, envelope.DeviceId);
            using JsonDocument doc = JsonDocument.Parse(json);
            password = doc.RootElement.GetProperty("repository_password").GetString() ?? string.Empty;
            env = new Dictionary<string, string>(StringComparer.Ordinal);
            if (doc.RootElement.TryGetProperty("env", out JsonElement e) && e.ValueKind == JsonValueKind.Object)
            {
                foreach (JsonProperty p in e.EnumerateObject())
                {
                    if (!EnvName.IsMatch(p.Name) || p.Name.StartsWith("RESTIC_", StringComparison.Ordinal))
                    {
                        return Failed("E_CREDENTIALS", "A credential name is not allowed.");
                    }

                    env[p.Name] = p.Value.GetString() ?? string.Empty;
                }
            }
        }
        catch (Exception ex) when (ex is CryptographicException or FormatException or JsonException or KeyNotFoundException or InvalidOperationException)
        {
            return Failed("E_CREDENTIALS", "The repository credentials could not be opened with this computer's key.");
        }

        if (password.Length < 16)
        {
            return Failed("E_CREDENTIALS", "The repository password is missing or too short.");
        }

        env["RESTIC_PASSWORD"] = password;
        env["RESTIC_REPOSITORY"] = repository;
        env["RESTIC_CACHE_DIR"] = Path.Combine(Path.GetTempPath(), "dms-restic-cache");
        string[] secrets = [password, .. env.Where(kv => kv.Key != "RESTIC_REPOSITORY" && kv.Key != "RESTIC_CACHE_DIR").Select(kv => kv.Value)];

        return action switch
        {
            "snapshots" => await SnapshotsAsync(exe, env, secrets, ct).ConfigureAwait(false),
            "restore" => await RestoreAsync(payload, exe, env, secrets, ct).ConfigureAwait(false),
            _ => await RunBackupAsync(payload, exe, env, secrets, ct).ConfigureAwait(false),
        };
    }

    private static string? CheckExecutable(string path, string expectedSha256)
    {
        if (!Regex.IsMatch(expectedSha256, "^[0-9a-f]{64}$"))
        {
            return "The restic SHA-256 in the policy is not valid.";
        }

        string normal = path.Replace('/', '\\');
        if (normal.Length < 8 || !char.IsAsciiLetter(normal[0]) || normal[1] != ':' || normal[2] != '\\' || normal.Contains("..", StringComparison.Ordinal)
            || !normal.EndsWith("\\restic.exe", StringComparison.OrdinalIgnoreCase))
        {
            return "The restic path must be an absolute path ending in restic.exe.";
        }

        if (!File.Exists(path))
        {
            return "restic is not installed at the path in the policy. DMS does not install it: place restic.exe there first.";
        }

        using FileStream fs = File.OpenRead(path);
        string actual = Convert.ToHexString(SHA256.HashData(fs)).ToLowerInvariant();

        return CryptographicOperations.FixedTimeEquals(System.Text.Encoding.ASCII.GetBytes(actual), System.Text.Encoding.ASCII.GetBytes(expectedSha256))
            ? null
            : "The restic.exe on this computer does not match the SHA-256 in the policy and was not started.";
    }

    private async Task<(string, int, object?)> RunBackupAsync(PayloadReader payload, string exe, Dictionary<string, string> env, string[] secrets, CancellationToken ct)
    {
        List<string> paths = Strings(payload, "paths");
        List<string> excludes = Strings(payload, "excludes");
        int keep = Math.Clamp(payload.GetInt("keep_last") ?? 14, 1, 365);
        if (paths.Count == 0)
        {
            return Failed("E_PAYLOAD", "No folders to back up.");
        }

        foreach (string p in paths)
        {
            string? problem = BackupPathGuard.Problem(p);
            if (problem is not null)
            {
                return Failed("E_PATH", $"Folder '{p}' {problem}.");
            }

            if (!Directory.Exists(p))
            {
                return Failed("E_PATH", $"Folder '{p}' does not exist on this computer.");
            }
        }

        DateTimeOffset started = _clock();
        ResticResult check = await restic.RunAsync(exe, ["cat", "config"], env, ct).ConfigureAwait(false);
        if (check.ExitCode != 0)
        {
            ResticResult init = await restic.RunAsync(exe, ["init"], env, ct).ConfigureAwait(false);
            if (init.ExitCode != 0)
            {
                return Failed("E_REPOSITORY", "The repository could not be reached or created: " + Scrubber.Scrub(init.StdErr, secrets));
            }
        }

        var args = new List<string> { "backup", "--json", "--tag", "dms", "--one-file-system" };
        foreach (string x in excludes.Where(x => x.Length is > 0 and < 300 && x.IndexOfAny(['\r', '\n', '\0']) < 0))
        {
            args.Add("--exclude");
            args.Add(x);
        }

        args.Add("--");
        args.AddRange(paths);
        ResticResult backup = await restic.RunAsync(exe, args, env, ct).ConfigureAwait(false);
        // restic exits 3 when some files could not be read: the snapshot exists, report it as a partial success.
        if (backup.ExitCode != 0 && backup.ExitCode != 3)
        {
            return Failed("E_BACKUP", "restic backup failed: " + Scrubber.Scrub(backup.StdErr, secrets));
        }

        Dictionary<string, object?> result = ParseSummary(backup.StdOut);
        result["partial"] = backup.ExitCode == 3;
        result["duration_seconds"] = (int)(_clock() - started).TotalSeconds;
        ResticResult forget = await restic.RunAsync(exe, ["forget", "--tag", "dms", "--keep-last", keep.ToString(), "--prune"], env, ct).ConfigureAwait(false);
        result["retention_ok"] = forget.ExitCode == 0;
        if (forget.ExitCode != 0)
        {
            result["retention_message"] = Scrubber.Scrub(forget.StdErr, secrets);
        }

        return ("success", 0, result);
    }

    private async Task<(string, int, object?)> SnapshotsAsync(string exe, Dictionary<string, string> env, string[] secrets, CancellationToken ct)
    {
        ResticResult r = await restic.RunAsync(exe, ["snapshots", "--json"], env, ct).ConfigureAwait(false);
        if (r.ExitCode != 0)
        {
            return Failed("E_REPOSITORY", "Could not list snapshots: " + Scrubber.Scrub(r.StdErr, secrets));
        }

        var list = new List<Dictionary<string, object?>>();
        using JsonDocument doc = JsonDocument.Parse(string.IsNullOrWhiteSpace(r.StdOut) ? "[]" : r.StdOut);
        foreach (JsonElement s in doc.RootElement.EnumerateArray().TakeLast(100))
        {
            list.Add(new Dictionary<string, object?>
            {
                ["id"] = s.TryGetProperty("short_id", out JsonElement sid) ? sid.GetString() : s.GetProperty("id").GetString()?[..8],
                ["time"] = s.TryGetProperty("time", out JsonElement t) ? t.GetString() : null,
                ["hostname"] = s.TryGetProperty("hostname", out JsonElement h) ? h.GetString() : null,
                ["paths"] = s.TryGetProperty("paths", out JsonElement p) ? p.EnumerateArray().Select(x => x.GetString()).ToList() : [],
            });
        }

        return ("success", 0, new Dictionary<string, object?> { ["snapshots"] = list });
    }

    private async Task<(string, int, object?)> RestoreAsync(PayloadReader payload, string exe, Dictionary<string, string> env, string[] secrets, CancellationToken ct)
    {
        string snapshot = payload.GetString("snapshot_id") ?? string.Empty;
        string root = payload.GetString("restore_root") ?? string.Empty;
        string? include = payload.GetString("include");
        if (!Hex.IsMatch(snapshot))
        {
            return Failed("E_PAYLOAD", "The snapshot id is not valid.");
        }

        string? problem = BackupPathGuard.Problem(root);
        if (problem is not null)
        {
            return Failed("E_PATH", $"The restore folder '{root}' {problem}.");
        }

        if (!string.IsNullOrWhiteSpace(include) && (include.Contains("..", StringComparison.Ordinal) || include.IndexOfAny(['\0', '"']) >= 0))
        {
            return Failed("E_PAYLOAD", "The path to restore is not valid.");
        }

        // Always a new, empty folder: a restore can never overwrite the files that are on the PC now.
        string target = Path.Combine(root.TrimEnd('\\', '/'), $"{snapshot[..Math.Min(8, snapshot.Length)]}-{_clock():yyyyMMddHHmmss}");
        if (Directory.Exists(target) || File.Exists(target))
        {
            return Failed("E_PATH", "The restore folder already exists.");
        }

        Directory.CreateDirectory(target);
        var args = new List<string> { "restore", snapshot, "--target", target };
        if (!string.IsNullOrWhiteSpace(include))
        {
            args.Add("--include");
            args.Add(include);
        }

        ResticResult r = await restic.RunAsync(exe, args, env, ct).ConfigureAwait(false);
        if (r.ExitCode != 0)
        {
            return Failed("E_RESTORE", "restic restore failed: " + Scrubber.Scrub(r.StdErr, secrets));
        }

        return ("success", 0, new Dictionary<string, object?> { ["restored_to"] = target, ["snapshot_id"] = snapshot, ["include"] = include });
    }

    private static Dictionary<string, object?> ParseSummary(string stdout)
    {
        var result = new Dictionary<string, object?>();
        foreach (string line in stdout.Split('\n', StringSplitOptions.RemoveEmptyEntries))
        {
            try
            {
                using JsonDocument doc = JsonDocument.Parse(line);
                JsonElement r = doc.RootElement;
                if (r.TryGetProperty("message_type", out JsonElement mt) && mt.GetString() == "summary")
                {
                    result["snapshot_id"] = r.TryGetProperty("snapshot_id", out JsonElement id) ? id.GetString() : null;
                    result["files_new"] = r.TryGetProperty("files_new", out JsonElement fn) ? fn.GetInt64() : null;
                    result["files_changed"] = r.TryGetProperty("files_changed", out JsonElement fc) ? fc.GetInt64() : null;
                    result["bytes_added"] = r.TryGetProperty("data_added", out JsonElement da) ? da.GetInt64() : null;
                    result["total_bytes"] = r.TryGetProperty("total_bytes_processed", out JsonElement tb) ? tb.GetInt64() : null;
                }
            }
            catch (JsonException)
            {
                // a non-JSON line (a warning): ignore
            }
        }

        return result;
    }

    private static List<string> Strings(PayloadReader payload, string name)
    {
        var list = new List<string>();
        if (payload.Raw.TryGetProperty(name, out JsonElement arr) && arr.ValueKind == JsonValueKind.Array)
        {
            foreach (JsonElement e in arr.EnumerateArray())
            {
                if (e.ValueKind == JsonValueKind.String && !string.IsNullOrWhiteSpace(e.GetString()))
                {
                    list.Add(e.GetString()!);
                }
            }
        }

        return list;
    }

    private static (string, int, object?) Failed(string code, string message) =>
        ("failed", 1, new Dictionary<string, object?> { ["error"] = code, ["message"] = message });
}

/// <summary>Registers the backup handler in the job processor.</summary>
public static class BackupHandlers
{
    public static IEnumerable<IJobHandler> Create(string stateDirectory, Action<string>? harden = null, IResticRunner? runner = null)
    {
        yield return new BackupRunHandler(new FileBackupKeyStore(Path.Combine(stateDirectory, "backup"), harden), runner ?? new ProcessResticRunner());
    }
}
