using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Core.Providers.Native;

/// <summary>Result of probing the (future) native driver's control device.</summary>
public sealed record NativeDriverProbe(bool Reachable, string? DriverVersion, string? Error);

/// <summary>
/// Seam for the future native driver client (control device / IOCTL). The kernel driver is only a pass-through prototype
/// (freeze/driver, Phase 4) that protects nothing, so the default implementation <see cref="UnavailableNativeDriverClient"/>
/// reports that nothing can be reached. A real client slots in here without changing the provider or the engine.
/// </summary>
public interface INativeDriverClient
{
    /// <summary>Opens the control device and returns the driver version, or an error. Never throws for expected failures.</summary>
    Task<NativeDriverProbe> ProbeAsync(CancellationToken cancellationToken);

    /// <summary>Protocol version the engine was built against; a different driver version is <c>driver_version_mismatch</c>.</summary>
    string ExpectedDriverVersion { get; }
}

/// <summary>The default client in this build: there is no driver control client, so the device is never reachable.</summary>
public sealed class UnavailableNativeDriverClient : INativeDriverClient
{
    public string ExpectedDriverVersion => "0";

    public Task<NativeDriverProbe> ProbeAsync(CancellationToken cancellationToken) =>
        Task.FromResult(new NativeDriverProbe(false, null, "this build contains no driver control client (the kernel driver is not implemented yet)"));
}

/// <summary>
/// The native (kernel driver) provider. <b>Detection only in this iteration.</b> The block-level driver does not exist (the
/// Phase 4 driver in freeze/driver only passes requests through), so this
/// provider never protects anything: it detects the driver service registry key and reports <c>driver_not_installed</c> (or,
/// if someone registered a service with that name, <c>probe_failed</c> because nothing can talk to it). Every mutating call
/// returns <c>provider_unavailable</c> and every state read is a failure, never "unprotected".
/// </summary>
public sealed class NativeProtectionProvider : IProtectionProvider
{
    public const string ProviderId = "native";

    /// <summary>Service key the future driver will register.</summary>
    public const string DriverServiceKey = @"HKLM\SYSTEM\CurrentControlSet\Services\DmsFreezeFlt";

    private readonly IRegistryAccess _registry;
    private readonly IPlatform _platform;
    private readonly INativeDriverClient _client;

    public NativeProtectionProvider(IRegistryAccess registry, IPlatform platform, INativeDriverClient? client = null)
    {
        _registry = registry;
        _platform = platform;
        _client = client ?? new UnavailableNativeDriverClient();
    }

    public string Id => ProviderId;

    public async Task<ProviderCapability> DetectAsync(CancellationToken cancellationToken)
    {
        var details = new Dictionary<string, object?>
        {
            ["driver_service_key"] = DriverServiceKey,
            ["implemented"] = false,
            ["note"] = "the DMS Freeze kernel driver is not part of this build; this provider detects only and never protects",
        };

        if (!_platform.IsWindows)
        {
            return new ProviderCapability(ProviderId, false, ProviderReason.NotWindows, details);
        }

        if (!_registry.KeyExists(DriverServiceKey))
        {
            details["driver_service_present"] = false;
            return new ProviderCapability(ProviderId, false, ProviderReason.DriverNotInstalled, details);
        }

        details["driver_service_present"] = true;
        NativeDriverProbe probe = await _client.ProbeAsync(cancellationToken).ConfigureAwait(false);
        if (!probe.Reachable)
        {
            details["error"] = probe.Error;
            return new ProviderCapability(ProviderId, false, ProviderReason.ProbeFailed, details);
        }

        details["driver_version"] = probe.DriverVersion;
        if (!string.Equals(probe.DriverVersion, _client.ExpectedDriverVersion, StringComparison.Ordinal))
        {
            details["expected_driver_version"] = _client.ExpectedDriverVersion;
            return new ProviderCapability(ProviderId, false, ProviderReason.DriverVersionMismatch, details);
        }

        // Unreachable in this build (the default client never reports a reachable device). Kept for the real client.
        return new ProviderCapability(ProviderId, true, ProviderReason.Ok, details,
            ProviderFeatures.VolumeProtection | ProviderFeatures.Overlay);
    }

    public Task<ProviderState> ReadStateAsync(IReadOnlyCollection<string> volumes, CancellationToken cancellationToken) =>
        Task.FromResult(ProviderState.Failure(ProviderId, "the native provider cannot read protection state in this build"));

    public Task<ProviderOpResult> ConfigureNextSessionAsync(NextSessionRequest request, CancellationToken cancellationToken) => Unavailable();

    public Task<ProviderOpResult> ConfigureOverlayAsync(OverlayRequest request, CancellationToken cancellationToken) => Unavailable();

    public Task<ProviderOpResult> AddExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken) => Unavailable();

    public Task<ProviderOpResult> RemoveExclusionsAsync(IReadOnlyCollection<ExclusionEntry> entries, CancellationToken cancellationToken) => Unavailable();

    public Task<ProviderOpResult> CommitFileAsync(string path, CancellationToken cancellationToken) => Unavailable();

    public Task<ProviderOpResult> CommitRegistryAsync(string registryKey, string? valueName, CancellationToken cancellationToken) => Unavailable();

    public Task<ProviderOpResult> SetServicingModeAsync(bool enabled, CancellationToken cancellationToken) => Unavailable();

    public Task<ProviderOpResult> EnsureFeatureInstalledAsync(CancellationToken cancellationToken) => Unavailable();

    public Task<ProviderOpResult> SafeRestartAsync(CancellationToken cancellationToken) => Unavailable();

    private static Task<ProviderOpResult> Unavailable() =>
        Task.FromResult(ProviderOpResult.Unavailable(ProviderId, "the native kernel driver is not implemented in this build"));
}
