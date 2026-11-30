using Dms.Freeze.Core;
using Dms.Freeze.Core.Providers.Vhdx;
using Dms.Freeze.Core.Providers.Vhdx.Install;

namespace Dms.Freeze.Console;

internal sealed partial class ConsoleApp
{
    /// <summary>
    /// <c>dmsfreeze vhdx preflight|convert|build-baseline|uninstall|service-op</c> (NATIVE_INSTALL_DESIGN.md). Like <c>provision</c> these work on this machine and do not use the
    /// engine. <c>convert</c> and <c>build-baseline</c> print one line per progress step, <c>phase=&lt;name&gt; percent=&lt;n&gt;</c>, which the agent job reads.
    /// </summary>
    private async Task<int> VhdxInstallAsync(string sub, string[] tail, CancellationToken cancellationToken)
    {
        switch (sub)
        {
            case "preflight":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("json", "fixed"), Names("host-volume", "critical-free-mb", "warning-free-mb"), "vhdx");
                NoPositionals(args, "preflight");
                PreflightReport report = await _installFactory(Thresholds(args)).Installer.PreflightAsync(new InstallRequest { Fixed = args.Flag("fixed"), HostVolume = args.Option("host-volume") }, cancellationToken).ConfigureAwait(false);
                if (args.Flag("json"))
                {
                    _io.Out.WriteLine(NativePreflight.ToJson(report));
                    return report.CanConvert ? ExitCodes.Success : ExitCodes.Refused;
                }

                foreach (InstallCheck check in report.Checks)
                {
                    _io.Out.WriteLine($"  [{check.Status,-4}] {check.Id}: {check.Detail}");
                }

                InstallEstimate e = report.Estimate;
                _io.Out.WriteLine($"Estimate: used {e.UsedMb / 1024.0:F1} GB, disk {e.VhdxMb / 1024.0:F0} GB ({(e.Fixed ? "fixed" : "dynamic")}), temporary {e.TempMb / 1024.0:F1} GB, {e.RequiredFreeMb / 1024.0:F1} GB free needed ({e.FreeMb / 1024.0:F1} GB free), about {e.Minutes} min.");
                _io.Out.WriteLine(report.CanConvert ? "This PC can be converted." : "This PC cannot be converted yet: fix the failed checks above.");
                return report.CanConvert ? ExitCodes.Success : ExitCodes.Refused;
            }

            case "convert":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("fixed", "dry-run", "abort"), Names("host-volume", "keep-versions", "critical-free-mb", "warning-free-mb"), "vhdx");
                NoPositionals(args, "convert");
                NativeInstallation installation = _installFactory(Thresholds(args));
                NativeInstaller installer = installation.Installer;
                using IDisposable? convertLock = args.Flag("dry-run") ? null : installation.InstallLock?.Invoke();
                if (!args.Flag("dry-run") && installation.InstallLock is not null && convertLock is null)
                {
                    _io.Error.WriteLine("Another DMS Native Protection installation is running on this PC; wait for it to finish.");
                    return ExitCodes.Refused;
                }

                if (args.Flag("abort"))
                {
                    return WriteResult(await installer.AbortAsync(args.Option("host-volume"), cancellationToken).ConfigureAwait(false), "Abort:");
                }

                var request = new InstallRequest
                {
                    Mode = InstallState.ModeConvert,
                    Fixed = args.Flag("fixed"),
                    DryRun = args.Flag("dry-run"),
                    HostVolume = args.Option("host-volume"),
                    KeepVersions = args.Int("keep-versions", 1, 5, 2, "vhdx"),
                    ConsolePath = Environment.ProcessPath,
                };
                return WriteResult(await installer.RunAsync(request, ProgressLine, cancellationToken).ConfigureAwait(false), request.DryRun ? "DRY RUN: nothing is changed." : "Convert:");
            }

            case "build-baseline":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("fixed", "dry-run"), Names("wim", "index", "unattend", "stage", "host-volume", "keep-versions", "size-gb", "critical-free-mb", "warning-free-mb"), "vhdx");
                NoPositionals(args, "build-baseline");
                string wim = args.Option("wim") ?? throw new UsageException("--wim <path to the .wim or .esd> is required.", "vhdx");
                if (args.Option("index") is null)
                {
                    throw new UsageException("--index <image number in the WIM> is required.", "vhdx");
                }

                var request = new InstallRequest
                {
                    Mode = InstallState.ModeImage,
                    WimPath = wim,
                    WimIndex = args.Int("index", 1, 999, 1, "vhdx"),
                    UnattendPath = args.Option("unattend"),
                    StageDirectory = args.Option("stage"),
                    Fixed = args.Flag("fixed"),
                    DryRun = args.Flag("dry-run"),
                    HostVolume = args.Option("host-volume"),
                    KeepVersions = args.Int("keep-versions", 1, 5, 2, "vhdx"),
                    SizeGb = args.Int("size-gb", 20, 4096, 64, "vhdx"),
                    ConsolePath = Environment.ProcessPath,
                };
                NativeInstallation installation = _installFactory(Thresholds(args));
                using IDisposable? imageLock = request.DryRun ? null : installation.InstallLock?.Invoke();
                if (!request.DryRun && installation.InstallLock is not null && imageLock is null)
                {
                    _io.Error.WriteLine("Another DMS Native Protection installation is running on this PC; wait for it to finish.");
                    return ExitCodes.Refused;
                }

                return WriteResult(await installation.Installer.RunAsync(request, ProgressLine, cancellationToken).ConfigureAwait(false), request.DryRun ? "DRY RUN: nothing is changed." : "Build baseline:");
            }

            case "uninstall":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("request"), NoNames, "vhdx");
                NoPositionals(args, "uninstall");
                if (!args.Flag("request"))
                {
                    throw new UsageException("vhdx uninstall needs --request (it schedules the removal in the service OS).", "vhdx");
                }

                InstallResult result = await _installFactory(Thresholds(args)).Installer.RequestUninstallAsync(null, cancellationToken).ConfigureAwait(false);
                int code = WriteResult(result, "Uninstall request:");
                if (code == ExitCodes.Success)
                {
                    _io.Out.WriteLine("The removal is scheduled. Restart this PC (dmsfreeze restart): it boots the service OS once, removes the protection and restarts into the original Windows.");
                }

                return code;
            }

            case "service-op":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, NoNames, NoNames, "vhdx");
                NoPositionals(args, "service-op");
                ServiceOpOutcome outcome = await _installFactory(Thresholds(args)).Helper.RunAsync(cancellationToken).ConfigureAwait(false);
                _io.Out.WriteLine(outcome.Handled ? $"service-op: {(outcome.Ok ? "done" : "failed")}: {outcome.Message}" : $"service-op: nothing to do ({outcome.Message})");
                return outcome.Ok ? ExitCodes.Success : ExitCodes.Refused;
            }

            default:
                throw new UsageException($"Unknown vhdx subcommand '{sub}'.", "vhdx");
        }
    }

    /// <summary>The host-space thresholds the planning uses: the defaults (20480 / 10240 MB) unless the command line says otherwise (the engine's policy values are not visible to the console).</summary>
    private static VhdxOptions Thresholds(ParsedArgs args)
    {
        var options = new VhdxOptions();
        if (args.Option("critical-free-mb") is { } critical)
        {
            options.CriticalFreeMb = ParsedArgs.ParseInt(critical, 1024, 100_000_000, "--critical-free-mb", "vhdx");
        }

        if (args.Option("warning-free-mb") is { } warning)
        {
            options.WarningFreeMb = ParsedArgs.ParseInt(warning, 1025, 100_000_000, "--warning-free-mb", "vhdx");
        }

        if (options.CriticalFreeMb >= options.WarningFreeMb)
        {
            throw new UsageException("--critical-free-mb must be below --warning-free-mb.", "vhdx");
        }

        return options;
    }

    private static void NoPositionals(ParsedArgs args, string name)
    {
        if (args.Positionals.Count > 0)
        {
            throw new UsageException($"vhdx {name} takes no positional arguments.", "vhdx");
        }
    }

    private void ProgressLine(InstallProgress progress) => _io.Out.WriteLine(progress.Line());

    private int WriteResult(InstallResult result, string heading)
    {
        _io.Out.WriteLine(heading);
        foreach (ProvisionStep step in result.Steps)
        {
            _io.Out.WriteLine($"  [{step.Status,-9}] {step.Name}: {step.Detail}");
        }

        if (!result.Ok)
        {
            _io.Error.WriteLine($"Failed in phase {result.Phase}: {result.Error}");
            _io.Error.WriteLine(result.RolledBack ? "The PC is as it was (the temporary files were removed)." : result.Phase is InstallPhases.Preflight ? "Nothing was changed." : "See the steps above for what exists now.");
            return ExitCodes.Refused;
        }

        if (result.RestartNeeded)
        {
            _io.Out.WriteLine("Done. Restart this PC to boot the protected Windows (the original Windows stays as the service OS).");
        }
        else if (!result.DryRun)
        {
            _io.Out.WriteLine("Done.");
        }

        return ExitCodes.Success;
    }
}
