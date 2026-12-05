using Dms.Freeze.Core;
using Dms.Freeze.Core.Abstractions;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Providers;
using Dms.Freeze.Core.Providers.Native;

namespace Dms.Freeze.Tests.Support;

/// <summary>
/// The engine over the REAL native provider with every Windows collaborator replaced by a fake: driver control device, Device Manager, the
/// persistent area files, virtual disks, directory junctions, registry and process runner. The "system volume" is the drive the engine's data
/// lives on in the test (so the durability rules apply to it). A fresh rig is an unprepared Windows machine: paging file, hibernation, fast
/// startup, System Restore and the defragmentation task are all on.
/// </summary>
public sealed class Phase6Rig : IDisposable
{
    public const string SecondVolume = "E:";

    public required TestEngineHost Host { get; init; }

    public required FakeNativeDriverClient Client { get; init; }

    public required FakeVolumeDeviceAccess Devices { get; init; }

    public required FakePersistentAreaFiles Files { get; init; }

    public required FakeVirtualDiskService Disks { get; init; }

    public required FakeStateDirectoryOps Dirs { get; init; }

    public required NativeProtectionProvider Provider { get; init; }

    public bool DefragEnabled { get; set; } = true;

    /// <summary>The volume the engine's data lives on; the system volume of the test.</summary>
    public string System => Host.LayoutDrive;

    public string SystemId => Devices.Letters[System];

    public string PersistFolder => Provider.StateSpace!.MountPath;

    public FakeRegistry Registry => Host.Registry;

    public static async Task<Phase6Rig> CreateAsync(bool protocol3 = true, uint capabilities = 0x7E, bool capabilitiesKnown = true, Action<Phase6Rig>? tweak = null)
    {
        FakeNativeDriverClient? client = null;
        FakeVolumeDeviceAccess? devices = null;
        FakePersistentAreaFiles? files = null;
        FakeVirtualDiskService? disks = null;
        FakeStateDirectoryOps? dirs = null;
        NativeProtectionProvider? provider = null;

        TestEngineHost host = await TestEngineHost.CreateAsync(h =>
        {
            h.Uwf.Capability = new ProviderCapability("uwf", false, ProviderReason.EditionUnsupported);
            string system = h.LayoutDrive;
            h.Platform.SystemDrive = system;

            devices = new FakeVolumeDeviceAccess();
            devices.Letters.Remove("C:");
            devices.Letters[system] = FakeVolumeDeviceAccess.SystemId;
            files = new FakePersistentAreaFiles();
            if (!string.Equals(system, "C:", StringComparison.OrdinalIgnoreCase))
            {
                files.Geometries.Remove("C:"); // the test's system volume is the drive its data lives on
            }

            files.Geometries[system] = new VolumeGeometry(system, 4096, 512, 100UL << 30, 50UL << 30, "NTFS");
            disks = new FakeVirtualDiskService(files);
            dirs = new FakeStateDirectoryOps();
            client = new FakeNativeDriverClient { Protocol3 = protocol3, DriverCapabilities = capabilities }.InWorld(h.Registry, devices, files);

            h.FileSystem.WithFile(@"C:\Windows\System32\drivers\DmsFreezeFlt.sys");
            if (capabilitiesKnown)
            {
                h.Registry.Set(NativeProtectionProvider.EngineSettingsKey, NativeProtectionProvider.DriverProtocolValue, protocol3 ? 3 : 2);
                h.Registry.Set(NativeProtectionProvider.EngineSettingsKey, NativeProtectionProvider.DriverCapabilitiesValue, unchecked((int)capabilities));
            }

            // An unprepared Windows installation.
            h.Registry.Set(SystemVolumePreparer.MemoryManagementKey, "PagingFiles", new[] { @"?:\pagefile.sys" });
            h.Registry.Set(SystemVolumePreparer.MemoryManagementKey, "ExistingPageFiles", new[] { @"\??\" + system + @"\pagefile.sys" });
            h.Registry.Set(SystemVolumePreparer.PowerControlKey, "HibernateEnabled", 1);
            h.Registry.Set(SystemVolumePreparer.FastStartupKey, "HiberbootEnabled", 1);
            h.Registry.Set(SystemVolumePreparer.SppClientsKey, SystemVolumePreparer.SppSystemRestoreClient,
                new[] { @"\\?\Volume{11111111-1111-1111-1111-111111111111}\:(" + Uri.EscapeDataString(system) + ")" });
            h.Registry.AddKey(SystemVolumePreparer.CrashControlKey);
            h.Registry.Set(SystemVolumePreparer.DriverServiceKey, "Start", 3);
            h.Registry.AddKey(SystemVolumePreparer.AgentServiceKey);
            files.Add(system + @"\pagefile.sys", 1024);
            files.Add(system + @"\hiberfil.sys", 1024);

            // The state directories of the engine and the agent as they are before the migration.
            dirs.WithDirectory(h.Layout.StateDirectory, ("state-a.json", "{}"))
                .WithDirectory(h.Layout.EventsDirectory, ("events.jsonl", "e"))
                .WithDirectory(h.Layout.LogsDirectory, ("engine.log", "l"))
                .WithDirectory(h.Layout.SecretsDirectory, ("secret.bin", "s"))
                .WithDirectory(@"C:\ProgramData\DMS\Agent\state", ("agent.json", "a"))
                .WithDirectory(@"C:\ProgramData\DMS\Agent");

            // The state space volume appears, with its marker, when it is mounted (a real mount makes the volume's content visible).
            disks.OnMounted = (path, mount) =>
            {
                if (mount.FolderPath is { } folder)
                {
                    files.WriteAll(folder + @"\" + StateSpaceManager.MarkerFile, [1]);
                }

                if (mount.DriveLetter is { } letter)
                {
                    dirs.CreateDirectory(letter.TrimEnd('\\') + "\\"); // the drive letter now leads to a volume
                }
            };

            provider = new NativeProtectionProvider(
                h.Registry, h.Platform, client, devices, h.Runner, h.FileSystem, @"C:\Program Files\DMS\Freeze\driver",
                new NativePersistenceServices(files, disks, dirs, h.Layout.Root) { MountWait = TimeSpan.FromMilliseconds(60), MountPoll = TimeSpan.FromMilliseconds(5) });
            h.NativeOverride = provider;
        });

        var rig = new Phase6Rig { Host = host, Client = client!, Devices = devices!, Files = files!, Disks = disks!, Dirs = dirs!, Provider = provider! };
        rig.ScriptRunner();
        tweak?.Invoke(rig);
        return rig;
    }

    private void ScriptRunner()
    {
        FakeProcessRunner runner = Host.Runner;
        bool Is(ProcessRequest r, string exe) => r.FileName.EndsWith(exe, StringComparison.OrdinalIgnoreCase);

        runner.When(r => Is(r, "schtasks.exe") && r.Arguments.Contains("/Query"),
            _ => new ProcessResult(0, $"\"{SystemVolumePreparer.DefragTask}\",\"N/A\",\"{(DefragEnabled ? "Ready" : "Disabled")}\"\r\n", string.Empty));
        runner.When(r => Is(r, "schtasks.exe") && r.Arguments.Contains("/Change"), _ =>
        {
            DefragEnabled = false;
            return ProcessResult.Ok();
        });
        runner.When(r => Is(r, "powercfg.exe"), _ =>
        {
            Registry.Set(SystemVolumePreparer.PowerControlKey, "HibernateEnabled", 0);
            Files.Delete(System + @"\hiberfil.sys");
            return ProcessResult.Ok();
        });
        runner.When(r => FakeProcessRunner.IsPowerShell(r) && FakeProcessRunner.ScriptOf(r).Contains("AutomaticManagedPagefile"),
            _ => FakeProcessRunner.PowerShellOutput(new { ok = true }));
        runner.When(r => FakeProcessRunner.IsPowerShell(r) && FakeProcessRunner.ScriptOf(r).Contains("Disable-ComputerRestore"), _ =>
        {
            Registry.Set(SystemVolumePreparer.SppClientsKey, SystemVolumePreparer.SppSystemRestoreClient, Array.Empty<string>());
            return FakeProcessRunner.PowerShellOutput(new { ok = true });
        });
    }

    /// <summary>The machine restarts: the memory manager opens the configured paging files, the driver loads, the service attaches the state space and the engine starts.</summary>
    public async Task RebootAsync()
    {
        // What Windows does at boot: ExistingPageFiles = the configured paging files; a paging file that is no longer configured is gone.
        string[] configured = Registry.GetValue(SystemVolumePreparer.MemoryManagementKey, "PagingFiles") as string[] ?? [];
        var existing = new List<string>();
        foreach (string entry in configured)
        {
            string path = entry.Replace("?:", System, StringComparison.Ordinal).Split(' ')[0];
            existing.Add(@"\??\" + path);
        }

        Registry.Set(SystemVolumePreparer.MemoryManagementKey, "ExistingPageFiles", existing.ToArray());
        if (existing.All(e => !e.StartsWith(@"\??\" + System, StringComparison.OrdinalIgnoreCase)))
        {
            Files.Delete(System + @"\pagefile.sys");
        }

        Client.Reboot(Registry, Devices);

        // The service: attach the state space first, then the engine starts.
        StateSpaceManager state = Provider.StateSpace!;
        bool frozen = await Provider.IsSystemVolumeProtectedNowAsync(CancellationToken.None);
        StateSpaceInfo info = await state.BootstrapAsync(CancellationToken.None, allowMigration: !frozen);
        Provider.SetStateSpaceInfo(info);
        Host.StateSpace = info;
        await Host.RebootAsync();
    }

    public ConfigureRequest SystemConfig(RequestedMode? initial = RequestedMode.Frozen, Action<ConfigureRequest>? adjust = null)
    {
        var request = new ConfigureRequest
        {
            Provider = "native",
            Volumes = [new VolumeConfig { Volume = System, Protect = true }],
            ExclusionPresets = [],
            InitialMode = initial,
        };
        adjust?.Invoke(request);
        return request;
    }

    /// <summary>Applies the system volume configuration and returns the exception it was refused with (or null).</summary>
    public async Task<FreezeException?> TryConfigureAsync(ConfigureRequest request)
    {
        try
        {
            await Host.Engine.ConfigureAsync(request, CancellationToken.None);
            return null;
        }
        catch (FreezeException ex)
        {
            return ex;
        }
    }

    public void Dispose() => Host.Dispose();
}
