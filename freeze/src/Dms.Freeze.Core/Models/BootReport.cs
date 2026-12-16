using System.Text.Json.Serialization;

namespace Dms.Freeze.Core.Models;

/// <summary>
/// The report's additive <c>boot</c> object (<c>vhdx</c> provider only; <c>null</c>/absent for every other provider). Contract:
/// <c>freeze/docs/native-protection/VHDX_PROVIDER_CONTRACT.md</c>. Every member is <c>null</c> when it could not be read.
/// </summary>
public sealed class BootReport
{
    [JsonPropertyName("provider")] public string Provider { get; set; } = "vhdx";

    /// <summary><c>child_a</c>, <c>child_b</c>, <c>thaw</c>, <c>transition</c>, <c>base</c>, <c>other</c> or <c>unknown</c>.</summary>
    [JsonPropertyName("booted_from")] public string BootedFrom { get; set; } = "unknown";

    /// <summary><c>frozen</c>, <c>thawed</c>, <c>transition</c> or <c>unknown</c>.</summary>
    [JsonPropertyName("session")] public string Session { get; set; } = "unknown";

    /// <summary>Where the boot manager's default entry leads: <c>child_a</c>, <c>child_b</c>, <c>thaw</c>, <c>transition</c>, <c>other</c> or <c>unknown</c>.</summary>
    [JsonPropertyName("next_boot")] public string NextBoot { get; set; } = "unknown";

    [JsonPropertyName("next_child_ready")] public bool? NextChildReady { get; set; }

    /// <summary>
    /// Additive. <c>true</c> when this frozen session runs from a child that an earlier session had already used: that session's rotation (the fresh next child) did not
    /// happen, so its changes may still be present. <c>false</c> = fresh child; absent = not known (the engine has not started in this boot, or not a frozen session).
    /// </summary>
    [JsonPropertyName("child_reused")] [JsonIgnore(Condition = JsonIgnoreCondition.WhenWritingNull)] public bool? ChildReused { get; set; }

    /// <summary><c>idle</c>, <c>thaw_pending</c>, <c>thawed</c> or <c>refreeze_pending</c>.</summary>
    [JsonPropertyName("phase")] public string? Phase { get; set; }

    [JsonPropertyName("baseline")] public BootBaselineReport? Baseline { get; set; }

    [JsonPropertyName("baselines")] public List<BootBaselineReport> Baselines { get; set; } = new();

    [JsonPropertyName("chain_depth")] public int? ChainDepth { get; set; }

    [JsonPropertyName("consolidation_recommended")] public bool? ConsolidationRecommended { get; set; }

    [JsonPropertyName("host_free_mb")] public double? HostFreeMb { get; set; }

    [JsonPropertyName("child_used_mb")] public double? ChildUsedMb { get; set; }

    [JsonPropertyName("boot_entries")] public BootEntriesReport BootEntries { get; set; } = new();

    [JsonPropertyName("rotation")] public BootRotationReport Rotation { get; set; } = new();

    [JsonPropertyName("integrity")] public BootIntegrityReport Integrity { get; set; } = new();

    [JsonPropertyName("create_method")] public string? CreateMethod { get; set; }

    [JsonPropertyName("readiness")] public List<BootReadinessCheck> Readiness { get; set; } = new();
}

public sealed class BootBaselineReport
{
    [JsonPropertyName("version")] public int Version { get; set; }

    [JsonPropertyName("parent")] public int? Parent { get; set; }

    [JsonPropertyName("created_at")] public DateTimeOffset? CreatedAt { get; set; }

    [JsonPropertyName("size_mb")] public double? SizeMb { get; set; }

    [JsonPropertyName("identifier")] public string? Identifier { get; set; }

    [JsonPropertyName("current")] public bool Current { get; set; }

    /// <summary>True when a rollback to this version is allowed (within <c>keep_versions</c> and its file is present).</summary>
    [JsonPropertyName("rollback_target")] public bool RollbackTarget { get; set; }
}

public sealed class BootEntriesReport
{
    [JsonPropertyName("frozen")] public string? Frozen { get; set; }

    [JsonPropertyName("thaw")] public string? Thaw { get; set; }

    [JsonPropertyName("transition")] public string? Transition { get; set; }

    [JsonPropertyName("default")] public string Default { get; set; } = "unknown";

    /// <summary>The BCD matches control: devices and default. <c>null</c> = could not be read.</summary>
    [JsonPropertyName("consistent")] public bool? Consistent { get; set; }
}

public sealed class BootRotationReport
{
    [JsonPropertyName("last_at")] public DateTimeOffset? LastAt { get; set; }

    [JsonPropertyName("duration_ms")] public long? DurationMs { get; set; }

    [JsonPropertyName("error")] public string? Error { get; set; }
}

public sealed class BootIntegrityReport
{
    /// <summary>No baseline version file changed since it was sealed. <c>null</c> = could not be checked.</summary>
    [JsonPropertyName("baseline_unchanged_since_freeze")] public bool? BaselineUnchangedSinceFreeze { get; set; }

    [JsonPropertyName("boot_configuration_expected")] public bool? BootConfigurationExpected { get; set; }
}

public sealed class BootReadinessCheck
{
    [JsonPropertyName("id")] public string Id { get; set; } = string.Empty;

    /// <summary><c>true</c> passes, <c>false</c> blocks freezing, <c>null</c> could not be determined (warning).</summary>
    [JsonPropertyName("ok")] public bool? Ok { get; set; }

    [JsonPropertyName("detail")] public string? Detail { get; set; }
}
