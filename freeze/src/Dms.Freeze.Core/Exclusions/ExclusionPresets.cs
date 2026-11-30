using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Persistence;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Core.Exclusions;

/// <summary>One entry of a preset before validation.</summary>
public sealed record PresetEntry(ExclusionKind Kind, string Path, bool CreateIfMissing, string Note);

/// <summary>
/// Engine-defined exclusion presets (contract section 3). Documented in <c>LOCAL_ENGINE_API.md</c>.
/// <list type="bullet">
/// <item><c>dms_agent_state</c>: DMS data directories only (telemetry, logs, diagnostics, state) - never binaries and never
/// <c>C:\ProgramData\DMS\Security</c>.</item>
/// <item><c>domain_trust</c>: keeps the machine account secret so domain trust survives restores. Implemented through UWF's
/// <c>PersistDomainSecretKey</c>, because Microsoft says not to exclude the key path itself.</item>
/// <item><c>defender_definitions</c>: optional, Microsoft documented Defender locations that carry signature updates.</item>
/// </list>
/// </summary>
public static class ExclusionPresets
{
    public const string DmsAgentState = "dms_agent_state";
    public const string DomainTrust = "domain_trust";
    public const string DefenderDefinitions = "defender_definitions";

    public static readonly IReadOnlyList<string> Names = [DmsAgentState, DomainTrust, DefenderDefinitions];

    public static bool IsKnown(string? name) => name is not null && Names.Contains(name, StringComparer.Ordinal);

    /// <summary>Entries of one preset. Throws <c>invalid_request</c> for an unknown name.</summary>
    public static IReadOnlyList<PresetEntry> Resolve(string name, IPlatform platform)
    {
        string dms = Path.Combine(platform.ProgramDataDirectory, "DMS");
        switch (name)
        {
            case DmsAgentState:
                return
                [
                    new(ExclusionKind.File, Path.Combine(dms, "Telemetry"), true, "agent telemetry spool"),
                    new(ExclusionKind.File, Path.Combine(dms, "Logs"), true, "agent logs"),
                    new(ExclusionKind.File, Path.Combine(dms, "Diagnostics"), true, "agent diagnostics"),
                    new(ExclusionKind.File, Path.Combine(dms, "State"), true, "agent state"),
                    new(ExclusionKind.File, Path.Combine(dms, "Agent", "state"), true, "agent / maintenance orchestrator state"),
                ];

            case DomainTrust:
                return
                [
                    new(ExclusionKind.Registry, ExclusionPolicy.DomainSecretKey, false,
                        "machine account secret (persisted via UWF PersistDomainSecretKey)"),
                ];

            case DefenderDefinitions:
                // Microsoft lists more locations (Program Files\Windows Defender, log files, Wd* service keys). Only the
                // definition/scan data location and its product key are included: binaries and service registrations stay protected.
                return
                [
                    new(ExclusionKind.File, Path.Combine(platform.ProgramDataDirectory, "Microsoft", "Windows Defender"), false,
                        "Defender signature updates and scan data"),
                    new(ExclusionKind.Registry, @"HKLM\SOFTWARE\Microsoft\Windows Defender", false,
                        "Defender signature version and settings"),
                ];

            default:
                throw new FreezeException(ErrorCodes.InvalidRequest,
                    $"Unknown exclusion preset '{name}'. Known presets: {string.Join(", ", Names)}.");
        }
    }
}

/// <summary>The fully resolved, validated exclusion set the engine wants the provider to have.</summary>
public sealed class ExclusionPlan
{
    public IReadOnlyList<ExclusionEntry> Files { get; init; } = Array.Empty<ExclusionEntry>();

    public IReadOnlyList<ExclusionEntry> Registry { get; init; } = Array.Empty<ExclusionEntry>();

    /// <summary>True when the machine account secret must be persisted (<c>domain_trust</c> or an explicit entry).</summary>
    public bool PersistDomainSecret { get; init; }

    /// <summary>Directories to create before they are added (engine and DMS owned only).</summary>
    public IReadOnlyList<string> DirectoriesToCreate { get; init; } = Array.Empty<string>();

    /// <summary>Entries that were skipped (for example Defender data on a machine without Defender).</summary>
    public IReadOnlyList<string> Skipped { get; init; } = Array.Empty<string>();

    public IReadOnlyList<ExclusionEntry> All => Files.Concat(Registry).ToList();
}

/// <summary>
/// Builds the <see cref="ExclusionPlan"/> from a configuration: engine required directories first, then presets, then
/// explicit lists; every entry is normalised and checked against <see cref="ExclusionPolicy"/> BEFORE anything is applied.
/// </summary>
public sealed class ExclusionPlanner
{
    /// <summary>Upper bound on exclusions per configuration.</summary>
    public const int MaxExclusions = 512;

    private readonly ExclusionPolicy _policy;
    private readonly IPlatform _platform;
    private readonly IFileSystem _fileSystem;

    public ExclusionPlanner(ExclusionPolicy policy, IPlatform platform, IFileSystem fileSystem)
    {
        _policy = policy;
        _platform = platform;
        _fileSystem = fileSystem;
    }

    /// <summary>Default presets when the configuration does not name any: DMS state, plus domain trust on domain joined devices.</summary>
    public static IReadOnlyList<string> DefaultPresets(bool? domainJoined) =>
        domainJoined == true ? [ExclusionPresets.DmsAgentState, ExclusionPresets.DomainTrust] : [ExclusionPresets.DmsAgentState];

    /// <summary>Exclusions the engine always needs: its own state, events, logs and secrets directories.</summary>
    public IReadOnlyList<ExclusionEntry> EngineRequired(EngineLayout layout) =>
        layout.PersistentDirectories
            .Select(directory => new ExclusionEntry(ExclusionKind.File, _policy.ValidateEngineDefinedFile(directory, "engine").Path)
            {
                Source = "engine",
                EngineRequired = true,
            })
            .ToList();

    public ExclusionPlan Plan(ProtectionConfiguration? configuration, bool? domainJoined, EngineLayout layout)
    {
        var files = new List<ExclusionEntry>();
        var registry = new List<ExclusionEntry>();
        var create = new List<string>();
        var skipped = new List<string>();
        bool persistDomainSecret = false;

        void AddFile(ExclusionEntry entry)
        {
            if (!files.Any(f => string.Equals(f.Path, entry.Path, StringComparison.OrdinalIgnoreCase)))
            {
                files.Add(entry);
            }
        }

        void AddRegistry(ExclusionEntry entry)
        {
            if (!registry.Any(r => string.Equals(r.Path, entry.Path, StringComparison.OrdinalIgnoreCase)))
            {
                registry.Add(entry);
            }
        }

        foreach (ExclusionEntry entry in EngineRequired(layout))
        {
            AddFile(entry);
            create.Add(entry.Path);
        }

        IReadOnlyList<string> presets = configuration?.ExclusionPresets ?? DefaultPresets(domainJoined);
        foreach (string preset in presets.Distinct(StringComparer.Ordinal))
        {
            foreach (PresetEntry presetEntry in ExclusionPresets.Resolve(preset, _platform))
            {
                string source = $"preset:{preset}";
                if (presetEntry.Kind == ExclusionKind.File)
                {
                    ExclusionEntry entry = _policy.ValidateEngineDefinedFile(presetEntry.Path, source);
                    if (!_fileSystem.DirectoryExists(entry.Path) && !_fileSystem.FileExists(entry.Path))
                    {
                        if (!presetEntry.CreateIfMissing)
                        {
                            skipped.Add($"{entry.Path} ({presetEntry.Note}) does not exist and is not owned by DMS; skipped");
                            continue;
                        }

                        create.Add(entry.Path);
                    }

                    AddFile(entry);
                }
                else
                {
                    ExclusionEntry entry = _policy.ValidateRegistry(presetEntry.Path, source);
                    if (ExclusionPolicy.IsDomainSecretKey(_policy.NormalizeRegistry(entry.Path)))
                    {
                        persistDomainSecret = true;
                    }

                    AddRegistry(entry);
                }
            }
        }

        foreach (string raw in configuration?.FileExclusions ?? [])
        {
            AddFile(_policy.ValidateFile(raw, "config"));
        }

        foreach (string raw in configuration?.RegistryExclusions ?? [])
        {
            ExclusionEntry entry = _policy.ValidateRegistry(raw, "config");
            if (ExclusionPolicy.IsDomainSecretKey(_policy.NormalizeRegistry(entry.Path)))
            {
                persistDomainSecret = true;
            }

            AddRegistry(entry);
        }

        if (files.Count + registry.Count > MaxExclusions)
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, $"Too many exclusions (limit {MaxExclusions}).");
        }

        return new ExclusionPlan
        {
            Files = files,
            Registry = registry,
            PersistDomainSecret = persistDomainSecret,
            DirectoriesToCreate = create.Distinct(StringComparer.OrdinalIgnoreCase).ToList(),
            Skipped = skipped,
        };
    }
}
