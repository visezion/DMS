using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Persistence;
using Dms.Freeze.Core.Providers;

namespace Dms.Freeze.Tests.Support;

/// <summary>
/// A complete engine wired to fakes and a temp data root. <see cref="RestartServiceAsync"/> builds a NEW engine on the same files
/// (a service restart); <see cref="RebootAsync"/> additionally simulates a machine reboot (provider current := next, new boot time).
/// </summary>
public sealed class TestEngineHost : IDisposable
{
    private TestEngineHost()
    {
    }

    public TempDirectory Temp { get; } = new();

    public FakeClock Clock { get; } = new();

    public FakeProvider Uwf { get; } = new("uwf");

    public FakeProvider Native { get; } = new("native", available: false);

    /// <summary>When set, this provider (for example the real native provider over fakes) is used as the native one instead of <see cref="Native"/>.</summary>
    public IProtectionProvider? NativeOverride { get; set; }

    /// <summary>What the service found when it attached the state space before this engine started (null: none).</summary>
    public Dms.Freeze.Core.Providers.Native.StateSpaceInfo? StateSpace { get; set; }

    public FakeSystemInfo SystemInfo { get; private set; } = null!;

    public FakeRegistry Registry { get; } = FakeRegistry.ForEdition("Enterprise");

    public FakeFileSystem FileSystem { get; } = new();

    public FakePlatform Platform { get; } = new();

    public FakeRestartExecutor Restart { get; } = new();

    public FakeSessionEnumerator Sessions { get; } = new();

    public FakeProcessRunner Runner { get; } = new();

    public FreezeEngineOptions Options { get; set; } = new();

    public ISessionRestrictor? Restrictor { get; set; }

    public IChangeAuditor? Auditor { get; set; }

    public FreezeEngine Engine { get; private set; } = null!;

    /// <summary>The drive the engine's own data directory lives on (where state writes land).</summary>
    public string LayoutDrive => System.IO.Path.GetPathRoot(Layout.Root)![..2].ToUpperInvariant();

    public EngineLayout Layout { get; private set; } = null!;

    public static async Task<TestEngineHost> CreateAsync(Action<TestEngineHost>? configure = null)
    {
        var host = new TestEngineHost();
        host.SystemInfo = new FakeSystemInfo(host.Clock);
        host.Layout = new EngineLayout(host.Temp.Combine("Freeze"));
        host.FileSystem.RealRoot = host.Temp.Path;
        configure?.Invoke(host);
        host.Engine = host.BuildEngine();
        await host.Engine.InitializeAsync(CancellationToken.None);

        // The service reconciles right after it starts; doing the same records the current boot.
        await host.Engine.ReconcileBootAsync(CancellationToken.None);
        return host;
    }

    private FreezeEngine BuildEngine() => new(new EngineDependencies
    {
        Clock = Clock,
        ProcessRunner = Runner,
        Registry = Registry,
        FileSystem = FileSystem,
        Platform = Platform,
        SystemInfo = SystemInfo,
        Providers = [Uwf, NativeOverride ?? Native],
        Layout = Layout,
        SecretProtector = new FakeSecretProtector(),
        RestartExecutor = Restart,
        Sessions = Sessions,
        SessionRestrictor = Restrictor,
        ChangeAuditor = Auditor,
        Version = "0.1.0-test",
        Options = Options,
        StateSpace = StateSpace,
    });

    /// <summary>A new engine instance on the same files and the same boot (the service restarted).</summary>
    public async Task<FreezeEngine> RestartServiceAsync()
    {
        Engine = BuildEngine();
        await Engine.InitializeAsync(CancellationToken.None);
        await Engine.ReconcileBootAsync(CancellationToken.None);
        return Engine;
    }

    /// <summary>The machine rebooted: provider current := next, a new boot, the service starts and reconciles.</summary>
    public async Task<ReconcileResult> RebootAsync(TimeSpan? downtime = null)
    {
        Clock.Advance(downtime ?? TimeSpan.FromMinutes(2));
        Uwf.SimulateReboot();
        SystemInfo.NewBoot();
        Engine = BuildEngine();
        await Engine.InitializeAsync(CancellationToken.None);
        return await Engine.ReconcileBootAsync(CancellationToken.None);
    }

    public Task<ProtectionReport> StatusAsync(bool refresh = true, bool includeKey = false) =>
        Engine.GetStatusAsync(new StatusRequest { Refresh = refresh, IncludeRecoveryKey = includeKey }, CancellationToken.None);

    public ProtectionConfiguration FrozenConfiguration(string volume = "C:") => new()
    {
        Provider = "auto",
        Volumes = [new VolumeConfig { Volume = volume, Protect = true }],
        ExclusionPresets = [],
        InitialMode = RequestedMode.Frozen,
    };

    /// <summary>Configures the engine with the standard test configuration (no presets) and requests the given mode.</summary>
    public async Task ConfigureAsync(RequestedMode? initial = null, Action<ConfigureRequest>? adjust = null)
    {
        var request = new ConfigureRequest
        {
            Provider = "auto",
            Volumes = [new VolumeConfig { Volume = "C:", Protect = true }],
            ExclusionPresets = [],
            InitialMode = initial,
        };
        adjust?.Invoke(request);
        await Engine.ConfigureAsync(request, CancellationToken.None);
    }

    public void Dispose()
    {
        Temp.Dispose();
    }
}
