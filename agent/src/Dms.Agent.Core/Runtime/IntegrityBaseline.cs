using System.Diagnostics;
using System.Security.AccessControl;
using System.Security.Cryptography;
using System.Security.Principal;
using System.Text;
using System.Text.Json;
using System.Text.Json.Nodes;

// This file has NO dependencies besides the base class library: it is compiled into Dms.Agent.Core (startup verification) AND linked into
// Dms.Agent.Updater (update commit), so that both sides use the very same manifest, backup and update-record code (finding E-lab-1).
#if UPDATER_LINK
namespace Dms.Agent.Updater.Baseline;
#else
namespace Dms.Agent.Core.Runtime;
#endif

/// <summary>The integrity manifest: <c>files</c> (name to SHA-256, the shape that 1.6.x and 1.7.0 read) plus the agent version it belongs to.</summary>
public sealed class IntegrityManifest
{
    public const string SchemaV2 = "dms.integrity-manifest.v2";

    public Dictionary<string, string> Files { get; init; } = new(StringComparer.OrdinalIgnoreCase);

    /// <summary>Null for manifests written by 1.6.x / 1.7.0 (no version recorded).</summary>
    public Version? AgentVersion { get; init; }

    public bool IsEmpty => Files.Count == 0;
}

/// <summary>
/// What the last verified update recorded: version, per-file hashes and the SHA-256 of the package, hash-chained to the previous record
/// (<c>prev_chain</c>). Written by the updater (or the legacy install script) AFTER the package hash was verified; SYSTEM-only ACL.
/// Honest limit: this is tamper EVIDENCE for non-administrators and a consistency check between updater and agent; an attacker with
/// SYSTEM/administrator rights can write a consistent record as well.
/// </summary>
public sealed class IntegrityUpdateRecord
{
    public const string Schema = "dms.update-record.v1";

    public long Seq { get; init; }

    public string Version { get; init; } = string.Empty;

    public string PreviousVersion { get; init; } = string.Empty;

    public string PackageSha256 { get; init; } = string.Empty;

    public DateTimeOffset RecordedAt { get; init; }

    public Dictionary<string, string> Files { get; init; } = new(StringComparer.OrdinalIgnoreCase);

    public string PrevChain { get; init; } = string.Empty;

    public string Chain { get; init; } = string.Empty;

    /// <summary>The exact text that the chain hash covers (the legacy PowerShell installer builds the same text).</summary>
    public static string ChainText(long seq, string version, string packageSha256, string prevChain, IReadOnlyDictionary<string, string> files)
    {
        var text = new StringBuilder();
        text.Append(Schema).Append('\n').Append(seq.ToString(System.Globalization.CultureInfo.InvariantCulture)).Append('\n')
            .Append(version).Append('\n').Append(packageSha256.ToLowerInvariant()).Append('\n').Append(prevChain).Append('\n');
        foreach (KeyValuePair<string, string> file in files.OrderBy(f => f.Key, StringComparer.Ordinal))
        {
            text.Append(file.Key).Append('=').Append(file.Value.ToLowerInvariant()).Append('\n');
        }

        return text.ToString();
    }

    public static string ComputeChain(long seq, string version, string packageSha256, string prevChain, IReadOnlyDictionary<string, string> files) =>
        Convert.ToHexString(SHA256.HashData(Encoding.UTF8.GetBytes(ChainText(seq, version, packageSha256, prevChain, files)))).ToLowerInvariant();

    public bool ChainIsValid() =>
        !string.IsNullOrEmpty(Chain) && string.Equals(Chain, ComputeChain(Seq, Version, PackageSha256, PrevChain, Files), StringComparison.Ordinal);
}

/// <summary>Reading and writing of the integrity manifest, the backup folder and the update record.</summary>
public static class IntegrityBaseline
{
    public static readonly string[] CriticalFiles =
    [
        "Dms.Agent.Service.exe",
        "Dms.Agent.Service.dll",
        "Dms.Agent.Core.dll",
        "Dms.Freeze.Client.dll",
        "Dms.Freeze.Core.dll",
    ];

    public const string ManifestFileName = "integrity-manifest.json";
    public const string RecordFileName = "update-record.json";
    public const string BackupFolderName = "backup";

    private static readonly JsonSerializerOptions Indented = new() { WriteIndented = true };

    public static string ManifestPath(string securityRoot) => Path.Combine(securityRoot, ManifestFileName);

    public static string RecordPath(string securityRoot) => Path.Combine(securityRoot, RecordFileName);

    public static string BackupPath(string securityRoot) => Path.Combine(securityRoot, BackupFolderName);

    /// <summary>"1.7.1.0" and "1.7.1" are the same version: only major.minor.build count.</summary>
    public static Version Normalize(Version version) => new(version.Major, version.Minor, Math.Max(version.Build, 0));

    public static Version? ParseVersion(string? text)
    {
        if (string.IsNullOrWhiteSpace(text))
        {
            return null;
        }

        string core = text.Trim().TrimStart('v', 'V').Split('+', '-', ' ')[0];
        return Version.TryParse(core, out Version? parsed) ? Normalize(parsed) : null;
    }

    /// <summary>The file version of a PE file (null when it has none or the file is unreadable).</summary>
    public static Version? ReadFileVersion(string path)
    {
        try
        {
            if (!File.Exists(path))
            {
                return null;
            }

            FileVersionInfo info = FileVersionInfo.GetVersionInfo(path);
            return ParseVersion(info.ProductVersion) ?? ParseVersion(info.FileVersion);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or ArgumentException)
        {
            return null;
        }
    }

    public static string Sha256(string path)
    {
        using FileStream stream = new(path, FileMode.Open, FileAccess.Read, FileShare.ReadWrite | FileShare.Delete);
        return Convert.ToHexString(SHA256.HashData(stream)).ToLowerInvariant();
    }

    public static Dictionary<string, string> HashCriticalFiles(string directory)
    {
        var hashes = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        foreach (string name in CriticalFiles)
        {
            string path = Path.Combine(directory, name);
            if (File.Exists(path))
            {
                hashes[name] = Sha256(path);
            }
        }

        return hashes;
    }

    // ------------------------------------------------------------------ manifest

    public static IntegrityManifest LoadManifest(string securityRoot)
    {
        var empty = new IntegrityManifest();
        try
        {
            string path = ManifestPath(securityRoot);
            if (!File.Exists(path))
            {
                return empty;
            }

            // A manifest written by Windows PowerShell has a BOM; ReadAllText strips it.
            using JsonDocument doc = JsonDocument.Parse(File.ReadAllText(path));
            if (!doc.RootElement.TryGetProperty("files", out JsonElement files) || files.ValueKind != JsonValueKind.Object)
            {
                return empty;
            }

            var map = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            foreach (JsonProperty property in files.EnumerateObject())
            {
                if (property.Value.ValueKind == JsonValueKind.String)
                {
                    map[property.Name] = property.Value.GetString() ?? string.Empty;
                }
            }

            Version? version = doc.RootElement.TryGetProperty("agent_version", out JsonElement v) && v.ValueKind == JsonValueKind.String
                ? ParseVersion(v.GetString())
                : null;
            return new IntegrityManifest { Files = map, AgentVersion = version };
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException)
        {
            return empty;
        }
    }

    private static void WriteManifest(string securityRoot, IReadOnlyDictionary<string, string> files, Version version, DateTimeOffset now)
    {
        var payload = new Dictionary<string, object?>
        {
            ["schema"] = IntegrityManifest.SchemaV2,
            ["agent_version"] = version.ToString(),
            ["updated_at"] = now.ToString("O"),
            ["files"] = files.OrderBy(f => f.Key, StringComparer.Ordinal).ToDictionary(f => f.Key, f => (object?)f.Value),
        };
        WriteAtomically(ManifestPath(securityRoot), JsonSerializer.Serialize(payload, Indented));
    }

    // ------------------------------------------------------------------ update record

    public static IntegrityUpdateRecord? LoadRecord(string securityRoot)
    {
        try
        {
            string path = RecordPath(securityRoot);
            if (!File.Exists(path))
            {
                return null;
            }

            JsonNode? node = JsonNode.Parse(File.ReadAllText(path));
            if (node is not JsonObject obj || (string?)obj["schema"] != IntegrityUpdateRecord.Schema)
            {
                return null;
            }

            var files = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
            if (obj["files"] is JsonObject fileObject)
            {
                foreach (KeyValuePair<string, JsonNode?> entry in fileObject)
                {
                    if ((string?)entry.Value is { } hash)
                    {
                        files[entry.Key] = hash;
                    }
                }
            }

            return new IntegrityUpdateRecord
            {
                Seq = (long?)obj["seq"] ?? 0,
                Version = (string?)obj["version"] ?? string.Empty,
                PreviousVersion = (string?)obj["previous_version"] ?? string.Empty,
                PackageSha256 = (string?)obj["package_sha256"] ?? string.Empty,
                RecordedAt = DateTimeOffset.TryParse((string?)obj["recorded_at"], out DateTimeOffset at) ? at : default,
                Files = files,
                PrevChain = (string?)obj["prev_chain"] ?? string.Empty,
                Chain = (string?)obj["chain"] ?? string.Empty,
            };
        }
        catch (Exception ex) when (ex is JsonException or IOException or UnauthorizedAccessException or InvalidOperationException or FormatException)
        {
            return null;
        }
    }

    private static IntegrityUpdateRecord NewRecord(IntegrityUpdateRecord? previous, Version version, string? previousVersion, string packageSha256, IReadOnlyDictionary<string, string> files, DateTimeOffset now)
    {
        long seq = (previous?.Seq ?? 0) + 1;
        string prevChain = previous?.Chain ?? string.Empty;
        return new IntegrityUpdateRecord
        {
            Seq = seq,
            Version = version.ToString(),
            PreviousVersion = previousVersion ?? previous?.Version ?? string.Empty,
            PackageSha256 = packageSha256.ToLowerInvariant(),
            RecordedAt = now,
            Files = new Dictionary<string, string>(files, StringComparer.OrdinalIgnoreCase),
            PrevChain = prevChain,
            Chain = IntegrityUpdateRecord.ComputeChain(seq, version.ToString(), packageSha256, prevChain, files),
        };
    }

    private static void WriteRecord(string securityRoot, IntegrityUpdateRecord record, Action<string>? restrictFile)
    {
        var payload = new Dictionary<string, object?>
        {
            ["schema"] = IntegrityUpdateRecord.Schema,
            ["seq"] = record.Seq,
            ["version"] = record.Version,
            ["previous_version"] = record.PreviousVersion,
            ["package_sha256"] = record.PackageSha256,
            ["recorded_at"] = record.RecordedAt.ToString("O"),
            ["files"] = record.Files.OrderBy(f => f.Key, StringComparer.Ordinal).ToDictionary(f => f.Key, f => (object?)f.Value),
            ["prev_chain"] = record.PrevChain,
            ["chain"] = record.Chain,
        };
        string path = RecordPath(securityRoot);
        WriteAtomically(path, JsonSerializer.Serialize(payload, Indented));
        restrictFile?.Invoke(path);
    }

    // ------------------------------------------------------------------ baseline refresh (the "commit" of an update)

    /// <summary>
    /// Makes the files that are installed in <paramref name="installDirectory"/> the new baseline: new backup folder, then the update
    /// record, then the manifest (the manifest is last, so a crash in between leaves a record that the agent can still verify against).
    /// All writes are temp-file + move; the folder is restricted before anything is written.
    /// </summary>
    /// <param name="version">The version of the installed files (never older than the previous record unless <paramref name="allowOlder"/>).</param>
    public static IntegrityUpdateRecord Refresh(
        string installDirectory,
        string securityRoot,
        Version version,
        string packageSha256,
        DateTimeOffset now,
        Action<string>? restrictDirectory = null,
        Action<string>? restrictFile = null,
        bool allowOlder = false)
    {
        Directory.CreateDirectory(securityRoot);
        restrictDirectory?.Invoke(securityRoot);

        version = Normalize(version);
        Dictionary<string, string> files = HashCriticalFiles(installDirectory);
        if (files.Count == 0)
        {
            throw new InvalidOperationException("no critical files found in " + installDirectory);
        }

        IntegrityUpdateRecord? previous = LoadRecord(securityRoot);
        if (!allowOlder && previous is not null && ParseVersion(previous.Version) is { } last && version < last)
        {
            throw new InvalidOperationException($"refusing to record version {version}: the last verified update is {last}");
        }

        string backup = BackupPath(securityRoot);
        string staging = backup + ".new";
        if (Directory.Exists(staging))
        {
            Directory.Delete(staging, recursive: true);
        }

        Directory.CreateDirectory(staging);
        foreach (string name in files.Keys)
        {
            File.Copy(Path.Combine(installDirectory, name), Path.Combine(staging, name), overwrite: true);
        }

        IntegrityUpdateRecord record = NewRecord(previous, version, previous?.Version, packageSha256, files, now);
        WriteRecord(securityRoot, record, restrictFile);

        if (Directory.Exists(backup))
        {
            Directory.Delete(backup, recursive: true);
        }

        Directory.Move(staging, backup);
        WriteManifest(securityRoot, files, version, now);
        return record;
    }

    /// <summary>Adopts the installed files as the baseline WITHOUT touching the update record (the agent confirmed them against it, or had no record).</summary>
    public static void AdoptInstalled(string installDirectory, string securityRoot, Version version, DateTimeOffset now, Action<string>? restrictDirectory = null)
    {
        Directory.CreateDirectory(securityRoot);
        restrictDirectory?.Invoke(securityRoot);

        Dictionary<string, string> files = HashCriticalFiles(installDirectory);
        string backup = BackupPath(securityRoot);
        string staging = backup + ".new";
        if (Directory.Exists(staging))
        {
            Directory.Delete(staging, recursive: true);
        }

        Directory.CreateDirectory(staging);
        foreach (string name in files.Keys)
        {
            File.Copy(Path.Combine(installDirectory, name), Path.Combine(staging, name), overwrite: true);
        }

        if (Directory.Exists(backup))
        {
            Directory.Delete(backup, recursive: true);
        }

        Directory.Move(staging, backup);
        WriteManifest(securityRoot, files, Normalize(version), now);
    }

    /// <summary>First baseline of an installation (no manifest yet).</summary>
    public static void Initialize(string installDirectory, string securityRoot, Version? version, DateTimeOffset now, Action<string>? restrictDirectory = null) =>
        AdoptInstalled(installDirectory, securityRoot, version ?? new Version(0, 0, 0), now, restrictDirectory);

    // ------------------------------------------------------------------ helpers

    private static void WriteAtomically(string path, string contents)
    {
        string temp = path + "." + Guid.NewGuid().ToString("N")[..8] + ".tmp";
        try
        {
            File.WriteAllText(temp, contents, new UTF8Encoding(false));
            File.Move(temp, path, overwrite: true);
        }
        finally
        {
            if (File.Exists(temp))
            {
                File.Delete(temp);
            }
        }
    }

    /// <summary>
    /// Production ACL for the Security folder (SYSTEM and Administrators, no inheritance) and for the update record (SYSTEM only).
    /// Why this exists: the baseline refresh of the legacy installer failed with "Access is denied" whenever it did not run as SYSTEM/an
    /// elevated administrator, because this folder grants nobody else anything. Writers of the baseline must therefore be SYSTEM
    /// (the agent service, the C# updater it launches) and the failure is no longer swallowed (see <see cref="Refresh"/>).
    /// </summary>
    public static void RestrictAcl(string path)
    {
        if (!OperatingSystem.IsWindows())
        {
            return;
        }

        const InheritanceFlags inherit = InheritanceFlags.ContainerInherit | InheritanceFlags.ObjectInherit;
        var system = new SecurityIdentifier(WellKnownSidType.LocalSystemSid, null);
        var admins = new SecurityIdentifier(WellKnownSidType.BuiltinAdministratorsSid, null);
        if (Directory.Exists(path))
        {
            var security = new DirectorySecurity();
            security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
            foreach (SecurityIdentifier sid in new[] { system, admins })
            {
                security.AddAccessRule(new FileSystemAccessRule(sid, FileSystemRights.FullControl, inherit, PropagationFlags.None, AccessControlType.Allow));
            }

            new DirectoryInfo(path).SetAccessControl(security);
        }
        else if (File.Exists(path))
        {
            var security = new FileSecurity();
            security.SetAccessRuleProtection(isProtected: true, preserveInheritance: false);
            security.AddAccessRule(new FileSystemAccessRule(system, FileSystemRights.FullControl, AccessControlType.Allow));
            new FileInfo(path).SetAccessControl(security);
        }
    }
}

/// <summary>The outcome of <see cref="IntegrityGuard.Evaluate"/>; <see cref="Result"/> is what the agent reports.</summary>
public sealed class IntegrityOutcome
{
    /// <summary>manifest_initialized, verified, adopted_update, adopted_update_unverified, repaired, tamper_detected, downgrade_refused.</summary>
    public required string Status { get; init; }

    public Dictionary<string, object?> Result { get; init; } = [];
}

/// <summary>
/// The startup check of the program files. The one rule that matters (finding E-lab-1): a newer version than the baseline is an UPDATE,
/// never tampering, and the self-heal NEVER restores a file of another version. Restoring the 1.6.2 binaries over 1.7.0 made the old
/// agent invent a new device key and cut the device off.
/// </summary>
public sealed class IntegrityGuard
{
    private readonly string _installRoot;
    private readonly string _securityRoot;
    private readonly Version? _running;
    private readonly Action<string, string> _securityEvent;
    private readonly Func<DateTimeOffset> _clock;
    private readonly Func<string, Version?> _readVersion;
    private readonly Func<IReadOnlyList<(string File, string Backup)>, string?> _scheduleSelfHeal;
    private readonly Action<string>? _restrictDirectory;

    public IntegrityGuard(
        string installRoot,
        string securityRoot,
        Version? runningVersion,
        Action<string, string> securityEvent,
        Func<IReadOnlyList<(string File, string Backup)>, string?> scheduleSelfHeal,
        Func<DateTimeOffset>? clock = null,
        Func<string, Version?>? readVersion = null,
        Action<string>? restrictDirectory = null)
    {
        _installRoot = installRoot;
        _securityRoot = securityRoot;
        _running = runningVersion is null ? null : IntegrityBaseline.Normalize(runningVersion);
        _securityEvent = securityEvent;
        _scheduleSelfHeal = scheduleSelfHeal;
        _clock = clock ?? (() => DateTimeOffset.UtcNow);
        _readVersion = readVersion ?? IntegrityBaseline.ReadFileVersion;
        _restrictDirectory = restrictDirectory;
    }

    public IntegrityOutcome Evaluate()
    {
        List<string> critical = IntegrityBaseline.CriticalFiles.Where(n => File.Exists(Path.Combine(_installRoot, n))).ToList();
        if (critical.Count == 0)
        {
            return new IntegrityOutcome { Status = "no_critical_files_detected", Result = Ok("no_critical_files_detected") };
        }

        IntegrityManifest manifest = IntegrityBaseline.LoadManifest(_securityRoot);
        if (manifest.IsEmpty)
        {
            IntegrityBaseline.Initialize(_installRoot, _securityRoot, _running, _clock(), _restrictDirectory);
            Dictionary<string, object?> init = Ok("manifest_initialized");
            init["manifest_path"] = IntegrityBaseline.ManifestPath(_securityRoot);
            init["files"] = critical.OrderBy(x => x).ToArray();
            return new IntegrityOutcome { Status = "manifest_initialized", Result = init };
        }

        var mismatches = new List<string>();
        var hashes = new Dictionary<string, string>(StringComparer.OrdinalIgnoreCase);
        foreach (string name in critical)
        {
            if (!manifest.Files.TryGetValue(name, out string? expected) || string.IsNullOrWhiteSpace(expected))
            {
                continue;
            }

            string actual = IntegrityBaseline.Sha256(Path.Combine(_installRoot, name));
            hashes[name] = actual;
            if (!string.Equals(actual, expected, StringComparison.OrdinalIgnoreCase))
            {
                mismatches.Add(name);
            }
        }

        if (mismatches.Count == 0)
        {
            StampVersionIfMissing(manifest);
            return new IntegrityOutcome { Status = "verified", Result = Ok("verified", ("mismatch_count", 0)) };
        }

        Version? baseline = BaselineVersion(manifest);
        IntegrityUpdateRecord? record = IntegrityBaseline.LoadRecord(_securityRoot);
        if (record is not null && !record.ChainIsValid())
        {
            _securityEvent("integrity_update_record_invalid", "update-record.json failed its hash-chain check and is ignored.");
            record = null;
        }

        // A baseline NEWER than this running code: somebody (or a self-heal) put older binaries back. Never repair, never adopt.
        if (_running is not null && baseline is not null && _running < baseline)
        {
            return Refuse($"the running agent is {_running} but the baseline is {baseline}; older files are never restored or adopted", baseline);
        }

        // An UPDATE: the running code is newer than the baseline.
        if (_running is not null && baseline is not null && _running > baseline)
        {
            return HandleNewerVersion(critical, manifest, mismatches, hashes, record, baseline);
        }

        return HealSameVersion(critical, manifest, mismatches, hashes, baseline);
    }

    private IntegrityOutcome HandleNewerVersion(
        List<string> critical,
        IntegrityManifest manifest,
        List<string> mismatches,
        Dictionary<string, string> hashes,
        IntegrityUpdateRecord? record,
        Version baseline)
    {
        Version running = _running!;
        Version? recordVersion = record is null ? null : IntegrityBaseline.ParseVersion(record.Version);

        if (record is not null && recordVersion is not null && recordVersion >= running)
        {
            // The updater recorded exactly what it installed: every installed critical file has to be one of those files.
            bool matches = critical.All(name => !record.Files.TryGetValue(name, out string? recorded)
                || string.Equals(recorded, hashes.TryGetValue(name, out string? h) ? h : IntegrityBaseline.Sha256(Path.Combine(_installRoot, name)), StringComparison.OrdinalIgnoreCase));
            if (matches && recordVersion == running)
            {
                IntegrityBaseline.AdoptInstalled(_installRoot, _securityRoot, running, _clock(), _restrictDirectory);
                _securityEvent("update_baseline_adopted", $"Agent {running} was installed by a verified update (record #{record.Seq}); it is the new integrity baseline (was {baseline}).");
                return new IntegrityOutcome
                {
                    Status = "adopted_update",
                    Result = Ok("adopted_update", ("from_version", baseline.ToString()), ("to_version", running.ToString()), ("record_seq", record.Seq)),
                };
            }

            // Newer than the baseline, but the files are not what the update installed: tampering after the update. The backup is the OLD
            // version, so there is nothing legitimate to restore: report it, do not touch the files.
            return Tampered(mismatches, "files differ from the last verified update and no same-version backup exists");
        }

        // No usable record: the update was swapped in by an updater that did not record it (the legacy PowerShell updater, or its
        // baseline refresh failed). Adopt, but say so: this is weaker than a verified adoption.
        IntegrityBaseline.AdoptInstalled(_installRoot, _securityRoot, running, _clock(), _restrictDirectory);
        _securityEvent("update_baseline_adopted_unverified", $"Agent {running} replaced {baseline} without an update record; the installed files became the baseline without a verification record.");
        return new IntegrityOutcome
        {
            Status = "adopted_update_unverified",
            Result = Ok("adopted_update_unverified", ("from_version", baseline.ToString()), ("to_version", running.ToString())),
        };
    }

    private IntegrityOutcome HealSameVersion(
        List<string> critical,
        IntegrityManifest manifest,
        List<string> mismatches,
        Dictionary<string, string> hashes,
        Version? baseline)
    {
        string backupRoot = IntegrityBaseline.BackupPath(_securityRoot);
        var details = new List<Dictionary<string, object?>>();
        var reparable = new List<(string File, string Backup)>();
        var refused = new List<string>();

        // The backup set must be of the SAME version as the running code. Unknown versions are refused as well (never guess).
        Version? backupVersion = baseline ?? _readVersion(Path.Combine(backupRoot, "Dms.Agent.Service.dll"));
        bool sameVersion = _running is not null && backupVersion is not null && backupVersion == _running;

        foreach (string name in mismatches)
        {
            string file = Path.Combine(_installRoot, name);
            string backup = Path.Combine(backupRoot, name);
            string expected = manifest.Files[name];
            bool backupExists = File.Exists(backup);
            bool repaired = false;
            string? error = null;

            if (!sameVersion)
            {
                error = $"refused: backup version {backupVersion?.ToString() ?? "unknown"} is not the running version {_running?.ToString() ?? "unknown"}";
                refused.Add(name);
            }
            else if (!backupExists)
            {
                error = "backup missing";
            }
            else if (!string.Equals(IntegrityBaseline.Sha256(backup), expected, StringComparison.OrdinalIgnoreCase))
            {
                error = "backup hash mismatch";
            }
            else
            {
                try
                {
                    File.Copy(backup, file, overwrite: true);
                    repaired = true;
                }
                catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
                {
                    error = ex.Message;
                    reparable.Add((file, backup));
                }
            }

            details.Add(new Dictionary<string, object?>
            {
                ["file"] = file,
                ["expected_sha256"] = expected,
                ["actual_sha256"] = hashes.GetValueOrDefault(name),
                ["backup_exists"] = backupExists,
                ["repaired"] = repaired,
                ["repair_error"] = error,
            });
        }

        if (refused.Count > 0)
        {
            _securityEvent("integrity_downgrade_refused", $"{refused.Count} file(s) differ from the manifest but the backup is version {backupVersion?.ToString() ?? "unknown"}, not the running {_running?.ToString() ?? "unknown"}; nothing was restored.");
        }

        bool allGood = details.All(d => (bool?)d["repaired"] == true);
        string? script = null;
        if (!allGood && reparable.Count > 0)
        {
            script = _scheduleSelfHeal(reparable);
        }

        Dictionary<string, object?> result = Ok(allGood ? "repaired" : "tamper_detected", ("mismatch_count", details.Count));
        result["success"] = allGood;
        result["mismatches"] = details;
        result["self_heal_script"] = script;
        return new IntegrityOutcome { Status = allGood ? "repaired" : "tamper_detected", Result = result };
    }

    private IntegrityOutcome Tampered(List<string> mismatches, string reason)
    {
        Dictionary<string, object?> result = Ok("tamper_detected", ("mismatch_count", mismatches.Count));
        result["success"] = false;
        result["reason"] = reason;
        result["files"] = mismatches.ToArray();
        return new IntegrityOutcome { Status = "tamper_detected", Result = result };
    }

    private IntegrityOutcome Refuse(string detail, Version baseline)
    {
        _securityEvent("integrity_downgrade_refused", detail);
        Dictionary<string, object?> result = Ok("downgrade_refused", ("baseline_version", baseline.ToString()), ("running_version", _running?.ToString()));
        result["success"] = false;
        return new IntegrityOutcome { Status = "downgrade_refused", Result = result };
    }

    /// <summary>The version of the files the manifest describes: recorded, else the version of the backed-up service dll (1.6.x / 1.7.0 manifests).</summary>
    private Version? BaselineVersion(IntegrityManifest manifest) =>
        manifest.AgentVersion ?? _readVersion(Path.Combine(IntegrityBaseline.BackupPath(_securityRoot), "Dms.Agent.Service.dll"));

    private void StampVersionIfMissing(IntegrityManifest manifest)
    {
        if (manifest.AgentVersion is not null || _running is null)
        {
            return;
        }

        try
        {
            IntegrityBaseline.AdoptInstalled(_installRoot, _securityRoot, _running, _clock(), _restrictDirectory);
        }
        catch (Exception ex) when (ex is IOException or UnauthorizedAccessException)
        {
            // Stays without a version; the next start tries again.
        }
    }

    private static Dictionary<string, object?> Ok(string status, params (string Key, object? Value)[] more)
    {
        var map = new Dictionary<string, object?> { ["success"] = true, ["status"] = status };
        foreach ((string key, object? value) in more)
        {
            map[key] = value;
        }

        return map;
    }
}
