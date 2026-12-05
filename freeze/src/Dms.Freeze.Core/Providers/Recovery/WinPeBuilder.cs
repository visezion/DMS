using Dms.Freeze.Core.Abstractions;

namespace Dms.Freeze.Core.Providers.Recovery;

/// <summary>What kind of work a build step is.</summary>
public enum WinPeStepKind
{
    Directory,
    Copy,
    Write,
    Process,
}

/// <summary>One step of the customer-side WinPE build. Printable (dry run) and executable.</summary>
public sealed record WinPeBuildStep(string Name, WinPeStepKind Kind, string Detail)
{
    public string? FileName { get; init; }

    public IReadOnlyList<string> Arguments { get; init; } = Array.Empty<string>();

    public string? Source { get; init; }

    public string? Target { get; init; }

    public string? Text { get; init; }

    /// <summary>A failure of this step does not stop the build (used for clean-up only).</summary>
    public bool Optional { get; init; }
}

public sealed record WinPeBuildPlan(string AdkRoot, string WorkDirectory, IReadOnlyList<string> Packages, IReadOnlyList<WinPeBuildStep> Steps);

/// <summary>
/// Drives the customer's own, locally installed Windows ADK and WinPE add-on to build the recovery WinPE (<c>boot.wim</c> + <c>boot.sdi</c>), add the DMS runner and record the result's hash. DMS never
/// ships or downloads WinPE or the ADK (licence review: research/08-licence-verification.md). Everything runs through <see cref="IProcessRunner"/> and <see cref="IRecoveryHost"/>. UNVERIFIED on a real
/// ADK (lab experiment E6); the commands follow Microsoft's "WinPE: Create bootable media" and "Optional Components Reference" pages.
/// </summary>
public sealed class WinPeBuilder
{
    /// <summary>Optional components in install order. WinPE-PowerShell needs WinPE-WMI, then WinPE-NetFX, then WinPE-Scripting (Microsoft's dependency list); WinPE-SecureStartup (manage-bde) needs WinPE-WMI.</summary>
    public static readonly IReadOnlyList<string> Packages =
    [
        "WinPE-WMI", "WinPE-NetFX", "WinPE-Scripting", "WinPE-PowerShell", "WinPE-StorageWMI", "WinPE-DismCmdlets", "WinPE-SecureStartup",
    ];

    /// <summary>startnet.cmd: the loader runs the runner the engine staged with the request (hash-checked), falling back to the one built in here.</summary>
    public const string StartNet = "wpeinit\r\npowershell.exe -NoProfile -ExecutionPolicy Bypass -File %SystemRoot%\\System32\\DMS\\dms-recovery-loader.ps1\r\n";

    private static readonly TimeSpan StepTimeout = TimeSpan.FromMinutes(30);

    private readonly IRecoveryHost _host;
    private readonly IProcessRunner _runner;
    private readonly IPlatform _platform;
    private readonly IClock _clock;

    public WinPeBuilder(IRecoveryHost host, IProcessRunner runner, IPlatform platform, IClock clock)
    {
        _host = host;
        _runner = runner;
        _platform = platform;
        _clock = clock;
    }

    /// <summary>The ADK folder (<c>...\Windows Kits\10\Assessment and Deployment Kit</c>) or <c>null</c> when the ADK or its WinPE add-on is not installed.</summary>
    public string? LocateAdk(string? overrideRoot = null)
    {
        string pf86 = _platform.GetKnownVariable("ProgramFiles(x86)") ?? @"C:\Program Files (x86)";
        string root = overrideRoot ?? Path.Combine(pf86, "Windows Kits", "10", "Assessment and Deployment Kit");
        return _host.FileExists(Path.Combine(root, "Windows Preinstallation Environment", "amd64", "en-us", "winpe.wim")) ? root : null;
    }

    /// <summary>The missing pieces of an installed ADK (empty = the build can start).</summary>
    public IReadOnlyList<string> MissingParts(string adkRoot)
    {
        string pe = Path.Combine(adkRoot, "Windows Preinstallation Environment", "amd64");
        var missing = new List<string>();
        if (!_host.FileExists(Path.Combine(pe, "Media", "Boot", "boot.sdi")))
        {
            missing.Add("boot.sdi (Windows Preinstallation Environment\\amd64\\Media\\Boot)");
        }

        if (!_host.FileExists(Path.Combine(adkRoot, "Deployment Tools", "amd64", "DISM", "dism.exe")))
        {
            missing.Add("the ADK's dism.exe (Deployment Tools\\amd64\\DISM)");
        }

        foreach (string package in Packages)
        {
            if (!_host.FileExists(Path.Combine(pe, "WinPE_OCs", package + ".cab")))
            {
                missing.Add(package + ".cab");
            }
        }

        return missing;
    }

    public WinPeBuildPlan Plan(string adkRoot, string workDirectory, string runnerScript, RecoveryPaths target)
    {
        string pe = Path.Combine(adkRoot, "Windows Preinstallation Environment", "amd64");
        string dism = Path.Combine(adkRoot, "Deployment Tools", "amd64", "DISM", "dism.exe");
        string build = Path.Combine(workDirectory, "build");
        string mount = Path.Combine(workDirectory, "mount");
        string wim = Path.Combine(build, "boot.wim");
        var steps = new List<WinPeBuildStep>
        {
            new("work_folders", WinPeStepKind.Directory, $"create {build} and {mount}") { Target = build },
            new("mount_folder", WinPeStepKind.Directory, mount) { Target = mount },
            new("copy_winpe", WinPeStepKind.Copy, "copy the ADK's winpe.wim (en-us) to boot.wim; the ADK file is never changed") { Source = Path.Combine(pe, "en-us", "winpe.wim"), Target = wim },
            new("copy_boot_sdi", WinPeStepKind.Copy, "copy boot.sdi (needed by the ramdisk boot entry)") { Source = Path.Combine(pe, "Media", "Boot", "boot.sdi"), Target = Path.Combine(build, "boot.sdi") },
            Dism("mount", dism, $"mount boot.wim at {mount}", ["/Mount-Image", "/ImageFile:" + wim, "/Index:1", "/MountDir:" + mount]),
        };

        foreach (string package in Packages)
        {
            steps.Add(Dism("add_" + package, dism, "add " + package, ["/Image:" + mount, "/Add-Package", "/PackagePath:" + Path.Combine(pe, "WinPE_OCs", package + ".cab")]));
            steps.Add(Dism("add_" + package + "_en_us", dism, "add its en-us language package",
                ["/Image:" + mount, "/Add-Package", "/PackagePath:" + Path.Combine(pe, "WinPE_OCs", "en-us", package + "_en-us.cab")]));
        }

        steps.Add(new WinPeBuildStep("add_runner", WinPeStepKind.Copy, "copy the DMS recovery runner into the image (the fallback when a request names no staged runner)")
        {
            Source = runnerScript,
            Target = Path.Combine(mount, "Windows", "System32", "DMS", "dms-recovery-runner.ps1"),
        });
        steps.Add(new WinPeBuildStep("add_loader", WinPeStepKind.Copy, "copy the DMS recovery loader into the image (it runs the runner staged with each request when its hash matches)")
        {
            Source = Path.Combine(Path.GetDirectoryName(runnerScript) ?? string.Empty, "dms-recovery-loader.ps1"),
            Target = Path.Combine(mount, "Windows", "System32", "DMS", "dms-recovery-loader.ps1"),
        });
        steps.Add(new WinPeBuildStep("startnet", WinPeStepKind.Write, "startnet.cmd starts the loader after wpeinit") { Target = Path.Combine(mount, "Windows", "System32", "startnet.cmd"), Text = StartNet });
        steps.Add(Dism("unmount_commit", dism, "unmount and commit", ["/Unmount-Image", "/MountDir:" + mount, "/Commit"]));
        steps.Add(new WinPeBuildStep("install_boot_wim", WinPeStepKind.Copy, $"copy boot.wim to {target.WinPeWim}") { Source = wim, Target = target.WinPeWim });
        steps.Add(new WinPeBuildStep("install_boot_sdi", WinPeStepKind.Copy, $"copy boot.sdi to {target.BootSdi}") { Source = Path.Combine(build, "boot.sdi"), Target = target.BootSdi });
        steps.Add(new WinPeBuildStep("manifest", WinPeStepKind.Write, $"hash boot.wim and write {target.WinPeManifest}") { Target = target.WinPeManifest });
        return new WinPeBuildPlan(adkRoot, workDirectory, Packages, steps);
    }

    private static WinPeBuildStep Dism(string name, string dism, string detail, IReadOnlyList<string> args) =>
        new(name, WinPeStepKind.Process, detail) { FileName = dism, Arguments = args };

    /// <summary>Runs the plan. On a failure after the mount, the image is unmounted with <c>/Discard</c> so nothing stays mounted. Returns the steps with their outcome.</summary>
    public async Task<RecoveryOperationResult> RunAsync(WinPeBuildPlan plan, RecoveryPaths target, string runnerScript, string? requestedBy, CancellationToken cancellationToken)
    {
        var done = new List<RecoveryStep>();
        bool mounted = false;
        string mountDir = Path.Combine(plan.WorkDirectory, "mount");
        string dismExe = Path.Combine(plan.AdkRoot, "Deployment Tools", "amd64", "DISM", "dism.exe");

        foreach (WinPeBuildStep step in plan.Steps)
        {
            string? error = await ExecuteAsync(step, plan, target, runnerScript, requestedBy, cancellationToken).ConfigureAwait(false);
            if (step.Name == "mount" && error is null)
            {
                mounted = true;
            }

            if (step.Name == "unmount_commit" && error is null)
            {
                mounted = false;
            }

            if (error is not null)
            {
                done.Add(new RecoveryStep(step.Name, "failed", error));
                if (mounted)
                {
                    ProcessResult discard = await _runner.RunAsync(new ProcessRequest(dismExe, ["/Unmount-Image", "/MountDir:" + mountDir, "/Discard"], StepTimeout), cancellationToken).ConfigureAwait(false);
                    done.Add(new RecoveryStep("unmount_discard", discard.Succeeded ? "ok" : "failed", discard.Succeeded ? "the image was unmounted and discarded" : "could not unmount: run  dism /Cleanup-Wim  and retry"));
                }

                return new RecoveryOperationResult { Ok = false, ErrorCode = ErrorCodes.InstallFailed, Error = $"{step.Name}: {error}", Steps = done };
            }

            done.Add(new RecoveryStep(step.Name, "ok", step.Detail));
        }

        return new RecoveryOperationResult { Ok = true, Steps = done };
    }

    private async Task<string?> ExecuteAsync(WinPeBuildStep step, WinPeBuildPlan plan, RecoveryPaths target, string runnerScript, string? requestedBy, CancellationToken cancellationToken)
    {
        switch (step.Kind)
        {
            case WinPeStepKind.Directory:
                return _host.CreateDirectory(step.Target!);

            case WinPeStepKind.Copy:
                return _host.CopyFile(step.Source!, step.Target!);

            case WinPeStepKind.Write when step.Name == "manifest":
                return await WriteManifestAsync(plan, target, runnerScript, requestedBy, cancellationToken).ConfigureAwait(false);

            case WinPeStepKind.Write:
                return _host.WriteText(step.Target!, step.Text!);

            default:
            {
                ProcessResult result = await _runner.RunAsync(new ProcessRequest(step.FileName!, step.Arguments, StepTimeout), cancellationToken).ConfigureAwait(false);
                if (result.Succeeded)
                {
                    return null;
                }

                string text = (result.StandardOutput + result.StandardError).Trim();
                return result.StartError ?? (result.TimedOut ? "timed out" : $"exit {result.ExitCode}: {(text.Length > 300 ? text[^300..] : text)}");
            }
        }
    }

    private async Task<string?> WriteManifestAsync(WinPeBuildPlan plan, RecoveryPaths target, string runnerScript, string? requestedBy, CancellationToken cancellationToken)
    {
        (string? sha, string? error) = await _host.Sha256Async(target.WinPeWim, cancellationToken).ConfigureAwait(false);
        if (sha is null)
        {
            return "cannot hash the installed boot.wim: " + error;
        }

        (string? runnerSha, _) = await _host.Sha256Async(runnerScript, cancellationToken).ConfigureAwait(false);
        var manifest = new WinPeManifest
        {
            File = "boot.wim",
            Sha256 = sha,
            SizeBytes = _host.FileLength(target.WinPeWim) ?? 0,
            BuiltAt = _clock.UtcNow,
            AdkRoot = plan.AdkRoot,
            Packages = plan.Packages,
            RunnerSha256 = runnerSha,
            BuiltBy = requestedBy,
        };
        return _host.WriteText(target.WinPeManifest, FreezeJson.Serialize(manifest));
    }
}
