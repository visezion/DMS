using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers;

/// <summary>How far a provider is from production use. Reported in the stub providers' details and used by documentation and dashboards.</summary>
public enum ProviderStability
{
    Production,
    Experimental,
    Research,
}

/// <summary>
/// The engine-visible behaviours that used to be hard-coded on provider ids. Every default reproduces the behaviour of a provider with no
/// special handling; <see cref="ProviderCatalog"/> holds the values of the four known providers (for <c>uwf</c> and <c>native</c> exactly what the
/// engine had hard-coded). A provider can override <see cref="IProtectionProvider.Behavior"/> instead of the engine being edited.
/// </summary>
public sealed record ProviderBehavior
{
    /// <summary>The provider being unavailable is a warning, not a failure, in the preflight (the native driver is optional).</summary>
    public bool AdvisoryInPreflight { get; init; }

    /// <summary>The write filter's documented side effects (Fast Startup, hibernation...) are probed in the preflight when this provider is present on the host.</summary>
    public bool ProbesWriteFilterSideEffects { get; init; }

    /// <summary>The unavailability reason that installing the prerequisite fixes (<c>FeatureNotInstalled</c> for UWF, <c>DriverNotInstalled</c> for native); <c>null</c> = none.</summary>
    public ProviderReason? PrerequisiteReason { get; init; }

    /// <summary>Event text naming what is installed (the <c>feature_install_requested</c> event).</summary>
    public string? PrerequisiteName { get; init; }

    /// <summary>The engine also tries the install when a mode is set (not only when a configuration is applied) and this provider is the primary one.</summary>
    public bool InstallOnModeChange { get; init; }

    /// <summary>The install is only tried when the preference names this provider; <c>false</c> also allows <c>auto</c>.</summary>
    public bool InstallRequiresExplicitSelection { get; init; }

    /// <summary>The install needs the provider's capability details to say <c>driver_package_bundled = true</c>.</summary>
    public bool InstallRequiresBundledPackage { get; init; }

    /// <summary>The install is only tried when the request would protect a volume (a thaw must never install anything).</summary>
    public bool InstallOnlyWhenProtecting { get; init; }

    /// <summary>
    /// When the provider is unavailable for exactly this reason and was explicitly requested, a request that protects nothing is served by the
    /// provider as a verified no-op (a thaw must always be possible). <c>null</c> = never.
    /// </summary>
    public ProviderReason? ThawServedWhenReason { get; init; }

    /// <summary>
    /// The provider's layout is authoritative: when it is available (Windows is running from it) the engine uses it as the active provider for reporting and safety
    /// whatever provider is configured, and a conflicting configured provider is reported and never acted on. The disk Windows runs from decides what is protected.
    /// </summary>
    public bool AuthoritativeWhenAvailable { get; init; }

    /// <summary>The behaviour of a provider with no special handling.</summary>
    public static ProviderBehavior Default { get; } = new();
}

/// <summary>One provider's catalog entry.</summary>
/// <param name="Id">Wire id: lowercase <c>[a-z0-9_]{1,32}</c> (stored in policies, reports and <c>active_provider</c>).</param>
/// <param name="DisplayName">Product name shown to people.</param>
/// <param name="Stability">Production, experimental or research.</param>
/// <param name="AutoOrder">Position among the providers <c>auto</c> considers (lowest first); <c>null</c> = never chosen by <c>auto</c>, only explicitly.</param>
/// <param name="Optional">True when the product does not need the provider (UWF; the research kernel provider).</param>
/// <param name="Behavior">The engine-visible behaviours (see <see cref="ProviderBehavior"/>).</param>
public sealed record ProviderDescriptor(string Id, string DisplayName, ProviderStability Stability, int? AutoOrder, bool Optional, ProviderBehavior Behavior)
{
    public bool AutoEligible => AutoOrder is not null;

    /// <summary>Wire form of <see cref="Stability"/>: <c>production</c>, <c>experimental</c> or <c>research</c>.</summary>
    public string StabilityWire => Stability.ToString().ToLowerInvariant();
}

/// <summary>
/// The single source of provider ids, display names, <c>auto</c> preference order and stability. The engine, the selector, the probe, the service
/// composition and the agent read provider knowledge from here; adding a provider means adding an entry (and the provider), not editing the engine.
/// </summary>
public static class ProviderCatalog
{
    public const string Auto = "auto";

    /// <summary>Microsoft Unified Write Filter (optional).</summary>
    public const string Uwf = "uwf";

    /// <summary>The DMS kernel driver provider. The wire id stays <c>native</c>: stored policies, reports and dashboards use it.</summary>
    public const string Native = "native";

    /// <summary>The certificate-free VHDX + BCD provider (implementation pending).</summary>
    public const string Vhdx = "vhdx";

    /// <summary>The offline/emergency recovery provider (implementation pending).</summary>
    public const string Recovery = "recovery";

    private static readonly ProviderDescriptor[] Descriptors =
    [
        new(Uwf, "Microsoft UWF Provider", ProviderStability.Production, AutoOrder: 0, Optional: true, new ProviderBehavior
        {
            ProbesWriteFilterSideEffects = true,
            PrerequisiteReason = ProviderReason.FeatureNotInstalled,
            PrerequisiteName = "Client-UnifiedWriteFilter",
            InstallOnModeChange = false,
            InstallRequiresExplicitSelection = false,
            InstallRequiresBundledPackage = false,
            InstallOnlyWhenProtecting = false,
        }),
        new(Native, "DMS Kernel Protection Provider", ProviderStability.Research, AutoOrder: 1, Optional: true, new ProviderBehavior
        {
            AdvisoryInPreflight = true,
            PrerequisiteReason = ProviderReason.DriverNotInstalled,
            PrerequisiteName = "DmsFreezeFlt driver",
            InstallOnModeChange = true,
            InstallRequiresExplicitSelection = true,
            InstallRequiresBundledPackage = true,
            InstallOnlyWhenProtecting = true,
            ThawServedWhenReason = ProviderReason.DriverNotInstalled,
        }),
        new(Vhdx, "DMS Native Protection Provider", ProviderStability.Experimental, AutoOrder: null, Optional: false,
            new ProviderBehavior { AdvisoryInPreflight = true, AuthoritativeWhenAvailable = true }),
        new(Recovery, "DMS Recovery Provider", ProviderStability.Experimental, AutoOrder: null, Optional: false,
            new ProviderBehavior { AdvisoryInPreflight = true }),
    ];

    /// <summary>Every known provider in catalog order (uwf, native, vhdx, recovery).</summary>
    public static IReadOnlyList<ProviderDescriptor> All => Descriptors;

    /// <summary>The provider ids <c>auto</c> considers, in preference order (<c>uwf</c>, <c>native</c>).</summary>
    public static IReadOnlyList<string> AutoOrderIds { get; } =
        Descriptors.Where(d => d.AutoEligible).OrderBy(d => d.AutoOrder).Select(d => d.Id).ToArray();

    /// <summary>Every value a configuration may name: <c>auto</c> and each catalog id.</summary>
    public static IReadOnlyList<string> PreferenceIds { get; } = new[] { Auto }.Concat(Descriptors.Select(d => d.Id)).ToArray();

    public static ProviderDescriptor? Find(string? id) =>
        id is null ? null : Descriptors.FirstOrDefault(d => string.Equals(d.Id, id, StringComparison.Ordinal));

    public static bool IsKnown(string? id) => Find(id) is not null;

    /// <summary>True for <c>auto</c> and every catalog id (exact, lowercase: callers normalise first).</summary>
    public static bool IsValidPreference(string? preference) => preference is Auto || IsKnown(preference);

    /// <summary>Behaviour of the provider with this id; a provider unknown to the catalog behaves like <see cref="ProviderBehavior.Default"/>.</summary>
    public static ProviderBehavior BehaviorFor(string? id) => Find(id)?.Behavior ?? ProviderBehavior.Default;

    /// <summary>Position of an id in <c>auto</c>'s order; ids <c>auto</c> never chooses return <c>null</c>. Ids unknown to the catalog (test fakes) are eligible and sort last.</summary>
    public static int? AutoOrderOf(string? id)
    {
        ProviderDescriptor? d = Find(id);
        return d is null ? int.MaxValue : d.AutoOrder;
    }

    /// <summary>"auto, uwf, native, vhdx or recovery" for error text.</summary>
    public static string UsageList()
    {
        string[] ids = PreferenceIds.ToArray();
        return string.Join(", ", ids.Take(ids.Length - 1)) + " or " + ids[^1];
    }
}
