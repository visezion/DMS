using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers.Stub;

/// <summary>
/// A registered but not yet implemented provider (<c>vhdx</c>, <c>recovery</c>). It reports <c>available = false</c> with
/// <see cref="ProviderReason.NotImplemented"/> (or the reason it was given), never takes part in <c>auto</c>, and refuses every mutating call with
/// <c>provider_unavailable</c>, so selecting it explicitly is safe and visible in the report. It reads nothing, so it never claims protection.
/// </summary>
public sealed class StubProtectionProvider : IProtectionProvider
{
    private readonly ProviderReason _reason;

    public StubProtectionProvider(string id, ProviderReason reason = ProviderReason.NotImplemented)
    {
        Id = id;
        _reason = reason;
    }

    public string Id { get; }

    public Task<ProviderCapability> DetectAsync(CancellationToken cancellationToken)
    {
        ProviderDescriptor? descriptor = ProviderCatalog.Find(Id);
        var details = new Dictionary<string, object?>
        {
            ["display_name"] = descriptor?.DisplayName ?? Id,
            ["stability"] = descriptor?.StabilityWire ?? "experimental",
            ["implemented"] = false,
        };
        return Task.FromResult(new ProviderCapability(Id, false, _reason, details));
    }

    public Task<ProviderState> ReadStateAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken) =>
        Task.FromResult(ProviderState.Failure(Id, $"the {Id} provider is not implemented"));

    private Task<ProviderOpResult> Refuse() =>
        Task.FromResult(ProviderOpResult.Unavailable(Id, _reason.ToWire()));

    public Task<ProviderOpResult> ConfigureNextSessionAsync(NextSessionRequest request, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> ConfigureOverlayAsync(OverlayRequest request, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> AddExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> RemoveExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> CommitFileAsync(string path, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> CommitRegistryAsync(string registryKey, string? valueName, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> SetServicingModeAsync(bool enabled, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> EnsureFeatureInstalledAsync(CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> SafeRestartAsync(CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> PreflightProtectionAsync(IReadOnlyCollection<string> protectVolumes, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> ConfigurePersistentSpacesAsync(PersistentSpacesRequest request, CancellationToken cancellationToken) => Refuse();

    public Task<ProviderOpResult> ReleaseVolumeAsync(string volume, CancellationToken cancellationToken) => Refuse();
}
