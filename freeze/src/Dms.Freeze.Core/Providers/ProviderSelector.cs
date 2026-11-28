using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers;

/// <summary>Outcome of provider selection.</summary>
public sealed class ProviderSelection
{
    public ProviderSelection(string requested, IReadOnlyList<ProviderCapability> capabilities, IProtectionProvider? active, ProviderCapability? activeCapability, ProviderCapability? primary)
    {
        Requested = requested;
        Capabilities = capabilities;
        Active = active;
        ActiveCapability = activeCapability;
        PrimaryCapability = primary ?? (capabilities.Count > 0 ? capabilities[0] : null);
    }

    /// <summary><c>auto</c>, <c>uwf</c> or <c>native</c>.</summary>
    public string Requested { get; }

    /// <summary>Every provider's capability in provider order (uwf, native), for the report.</summary>
    public IReadOnlyList<ProviderCapability> Capabilities { get; }

    /// <summary>The capability that explains the outcome: the requested provider, or for <c>auto</c> the first (UWF).</summary>
    public ProviderCapability? PrimaryCapability { get; }

    /// <summary>The provider that will be used, or <c>null</c> when none is usable.</summary>
    public IProtectionProvider? Active { get; }

    public ProviderCapability? ActiveCapability { get; }

    public bool HasProvider => Active is not null;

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
/// (contract section 3). <c>uwf</c> and <c>native</c> force one provider and fail when it is unavailable.
/// </summary>
public sealed class ProviderSelector
{
    public const string Auto = "auto";

    private readonly IReadOnlyList<IProtectionProvider> _providers;

    /// <param name="providers">Providers in preference order (UWF first, then native).</param>
    public ProviderSelector(IEnumerable<IProtectionProvider> providers)
    {
        _providers = providers.ToList();
    }

    public IReadOnlyList<IProtectionProvider> Providers => _providers;

    public static bool IsValidPreference(string? preference) => preference is Auto or "uwf" or "native";

    public async Task<ProviderSelection> SelectAsync(string? preference, CancellationToken cancellationToken)
    {
        string requested = string.IsNullOrWhiteSpace(preference) ? Auto : preference.Trim().ToLowerInvariant();
        if (!IsValidPreference(requested))
        {
            throw new FreezeException(ErrorCodes.InvalidRequest, $"Unknown provider '{preference}'. Use auto, uwf or native.");
        }

        var capabilities = new List<ProviderCapability>();
        IProtectionProvider? active = null;
        ProviderCapability? activeCapability = null;

        foreach (IProtectionProvider provider in _providers)
        {
            ProviderCapability capability = await provider.DetectAsync(cancellationToken).ConfigureAwait(false);
            capabilities.Add(capability);

            bool eligible = requested == Auto || string.Equals(requested, provider.Id, StringComparison.Ordinal);
            if (active is null && eligible && capability.Available)
            {
                active = provider;
                activeCapability = capability;
            }
        }

        ProviderCapability? primary = requested == Auto
            ? null
            : capabilities.FirstOrDefault(c => string.Equals(c.Id, requested, StringComparison.Ordinal));

        return new ProviderSelection(requested, capabilities, active, activeCapability, primary);
    }
}
