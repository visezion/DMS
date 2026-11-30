using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers;

/// <summary>Outcome of provider selection.</summary>
public sealed class ProviderSelection
{
    public ProviderSelection(string requested, IReadOnlyList<ProviderCapability> capabilities, IProtectionProvider? active, ProviderCapability? activeCapability, ProviderCapability? primary, string? overriddenRequest = null)
    {
        Requested = requested;
        Capabilities = capabilities;
        Active = active;
        ActiveCapability = activeCapability;
        PrimaryCapability = primary ?? (capabilities.Count > 0 ? capabilities[0] : null);
        OverriddenRequest = overriddenRequest;
    }

    /// <summary><c>auto</c> or a provider id from <see cref="ProviderCatalog"/>.</summary>
    public string Requested { get; }

    /// <summary>Every provider's capability in provider list order (uwf, native, vhdx, recovery), for the report.</summary>
    public IReadOnlyList<ProviderCapability> Capabilities { get; }

    /// <summary>The capability that explains the outcome: the requested provider, or for <c>auto</c> the first (UWF).</summary>
    public ProviderCapability? PrimaryCapability { get; }

    /// <summary>The provider that will be used, or <c>null</c> when none is usable.</summary>
    public IProtectionProvider? Active { get; }

    public ProviderCapability? ActiveCapability { get; }

    public bool HasProvider => Active is not null;

    /// <summary>
    /// Set when a provider whose layout is authoritative (the vhdx provider while Windows runs from the DMS layout) was used although another provider
    /// was requested: the request that was NOT acted on. <c>null</c> otherwise.
    /// </summary>
    public string? OverriddenRequest { get; }

    /// <summary>
    /// When no provider is usable, the reason that explains it best: the requested provider's reason, or (for <c>auto</c>)
    /// the first provider's reason.
    /// </summary>
    public ProviderReason FailureReason => PrimaryCapability?.Reason ?? ProviderReason.ProbeFailed;

    /// <summary>Throws the contract error for "no usable provider".</summary>
    public IProtectionProvider RequireProvider()
    {
        if (Active is not null)
        {
            return Active;
        }

        ProviderCapability first = PrimaryCapability ?? new ProviderCapability("none", false, ProviderReason.ProbeFailed);
        throw new FreezeException(
            first.Reason.ToErrorCode(),
            $"No protection provider is available (requested '{Requested}'): {first.Id} is {first.Reason.ToWire()}.",
            new Dictionary<string, object?>
            {
                ["providers"] = Capabilities.Select(c => new { id = c.Id, reason = c.Reason.ToWire() }).ToArray(),
            });
    }
}

/// <summary>
/// Chooses the provider: <c>auto</c> picks UWF if it is available, else the native provider if it is available, else none
/// (contract section 3); the order comes from <see cref="ProviderCatalog"/> and <c>vhdx</c> and <c>recovery</c> are never chosen by <c>auto</c>.
/// Any provider id forces that one provider and fails when it is unavailable.
/// </summary>
public sealed class ProviderSelector
{
    public const string Auto = "auto";

    private readonly IReadOnlyList<IProtectionProvider> _providers;

    /// <param name="providers">The registered providers. <c>auto</c> picks by <see cref="ProviderCatalog"/> order (uwf, then native) among the providers the catalog allows <c>auto</c> to choose; list order breaks ties.</param>
    public ProviderSelector(IEnumerable<IProtectionProvider> providers)
    {
        _providers = providers.ToList();
    }

    public IReadOnlyList<IProtectionProvider> Providers => _providers;

    public static bool IsValidPreference(string? preference) => ProviderCatalog.IsValidPreference(preference);

    public async Task<ProviderSelection> SelectAsync(string? preference, CancellationToken cancellationToken)
    {
        string requested = string.IsNullOrWhiteSpace(preference) ? Auto : preference.Trim().ToLowerInvariant();
        if (!IsValidPreference(requested))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, $"Unknown provider '{preference}'. Use {ProviderCatalog.UsageList()}.");
        }

        var capabilities = new List<ProviderCapability>();
        IProtectionProvider? active = null;
        ProviderCapability? activeCapability = null;

        foreach (IProtectionProvider provider in _providers)
        {
            ProviderCapability capability = await provider.DetectAsync(cancellationToken).ConfigureAwait(false);
            capabilities.Add(capability);

            // auto: only providers the catalog lets auto choose (vhdx and recovery never), best catalog order first, list order breaks ties.
            // An explicit request considers only that provider.
            bool eligible = requested == Auto
                ? ProviderCatalog.AutoOrderOf(provider.Id) is not null
                : string.Equals(requested, provider.Id, StringComparison.Ordinal);
            if (eligible && capability.Available
                && (active is null || (requested == Auto && ProviderCatalog.AutoOrderOf(provider.Id) < ProviderCatalog.AutoOrderOf(active.Id))))
            {
                active = provider;
                activeCapability = capability;
            }
        }

        ProviderCapability? primary = requested == Auto
            ? null
            : capabilities.FirstOrDefault(c => string.Equals(c.Id, requested, StringComparison.Ordinal));

        // The layout Windows is running from is authoritative: a device booted from a DMS frozen child IS frozen at the disk level, whatever is configured.
        for (int i = 0; i < _providers.Count; i++)
        {
            if (_providers[i].Behavior.AuthoritativeWhenAvailable && capabilities[i].Available)
            {
                string? overridden = requested != Auto && !string.Equals(requested, _providers[i].Id, StringComparison.Ordinal) ? requested : null;
                return new ProviderSelection(requested, capabilities, _providers[i], capabilities[i], capabilities[i], overridden);
            }
        }

        return new ProviderSelection(requested, capabilities, active, activeCapability, primary);
    }
}
