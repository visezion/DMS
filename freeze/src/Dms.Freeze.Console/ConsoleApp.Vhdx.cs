using Dms.Freeze.Core;
using Dms.Freeze.Core.Providers.Vhdx;

namespace Dms.Freeze.Console;

internal sealed partial class ConsoleApp
{
    /// <summary>
    /// <c>dmsfreeze vhdx provision|status</c>. Lives in the console (not a separate tool) because it ships with the engine, needs the same elevated prompt, reuses the
    /// Core interfaces (BCD store, VirtDisk wrapper, state junctions) and must run where the engine is NOT running (the service OS or a recovery environment), so it
    /// deliberately does not talk to the engine pipe.
    /// </summary>
    private async Task<int> VhdxAsync(string[] rest, CancellationToken cancellationToken)
    {
        if (rest.Length == 0)
        {
            throw new UsageException("vhdx needs a subcommand: provision, status, boot-once, preflight, convert, build-baseline or uninstall.", "vhdx");
        }

        string sub = rest[0].ToLowerInvariant();
        string[] tail = rest[1..];
        switch (sub)
        {
            case "provision":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("dry-run", "undo"), Names("base", "host-volume", "keep-versions", "source-entry", "stage"), "vhdx");
                if (args.Positionals.Count > 0)
                {
                    throw new UsageException("vhdx provision takes no positional arguments.", "vhdx");
                }

                VhdxProvisioner provisioner = _vhdxFactory();
                ProvisionResult result;
                if (args.Flag("undo"))
                {
                    string host = args.Option("host-volume") ?? throw new UsageException("--undo needs --host-volume <letter>.", "vhdx");
                    result = await provisioner.UndoAsync(host, args.Flag("dry-run"), cancellationToken).ConfigureAwait(false);
                }
                else
                {
                    string baseFile = args.Option("base") ?? throw new UsageException("--base <path to the baseline .vhdx> is required.", "vhdx");
                    result = await provisioner.ProvisionAsync(new ProvisionRequest
                    {
                        BasePath = baseFile,
                        HostVolume = args.Option("host-volume"),
                        KeepVersions = args.Int("keep-versions", 1, 5, 2, "vhdx"),
                        DryRun = args.Flag("dry-run"),
                        SourceEntry = args.Option("source-entry"),
                        StageDirectory = args.Option("stage"),
                    }, cancellationToken).ConfigureAwait(false);
                }

                _io.Out.WriteLine(result.DryRun ? "DRY RUN: nothing is changed." : args.Flag("undo") ? "Undo:" : "Provisioning:");
                foreach (ProvisionStep step in result.Steps)
                {
                    _io.Out.WriteLine($"  [{step.Status,-9}] {step.Name}: {step.Detail}");
                }

                if (!result.Ok)
                {
                    _io.Error.WriteLine($"Failed: {result.Error}");
                    return ExitCodes.Refused;
                }

                _io.Out.WriteLine(result.DryRun ? "The plan is above." : "Done.");
                return ExitCodes.Success;
            }

            case "status":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("json"), NoNames, "vhdx");
                VhdxStatus status = await _vhdxFactory().StatusAsync(cancellationToken).ConfigureAwait(false);
                if (args.Flag("json"))
                {
                    WriteJson(status);
                    return ExitCodes.Success;
                }

                _io.Out.WriteLine($"Running from : {status.Running ?? "unknown"} {status.RunningLocation}");
                _io.Out.WriteLine($"Host volume  : {status.HostLetter ?? "?"} ({status.HostRoot ?? "not found"})");
                _io.Out.WriteLine($"Control      : {status.ControlStatus ?? "n/a"}" + (status.Control is { } c ? $", mode {c.Mode}, phase {c.Phase}, current version {c.CurrentVersion}, {c.Versions.Count} version(s)" : string.Empty));
                _io.Out.WriteLine($"Boot default : {status.Default ?? "?"}  timeout {status.Timeout?.ToString() ?? "?"}  current {status.CurrentEntry ?? "?"}");
                foreach (string entry in status.Entries)
                {
                    _io.Out.WriteLine("  entry " + entry);
                }

                foreach (VhdxFileStatus file in status.Files)
                {
                    _io.Out.WriteLine($"  file  {(file.Exists ? "present" : "missing")}  {file.Path}" + (file.Parent is null ? string.Empty : $"  (parent {file.Parent})"));
                }

                foreach (var check in status.Readiness)
                {
                    _io.Out.WriteLine($"  check {(check.Ok == true ? "ok  " : check.Ok == false ? "FAIL" : "?   ")} {check.Id}: {check.Detail}");
                }

                foreach (string finding in status.Findings)
                {
                    _io.Out.WriteLine("  finding " + finding);
                }

                foreach (string note in status.Notes)
                {
                    _io.Out.WriteLine("  note " + note);
                }

                if (status.BcdError is not null)
                {
                    _io.Out.WriteLine("  bcd " + status.BcdError);
                }

                return ExitCodes.Success;
            }

            case "boot-once":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, NoNames, NoNames, "vhdx");
                if (args.Positionals.Count != 1)
                {
                    throw new UsageException("vhdx boot-once needs one target: service-os.", "vhdx");
                }

                Dms.Freeze.Core.Providers.ProviderOpResult result = await _vhdxFactory().BootOnceAsync(args.Positionals[0], cancellationToken).ConfigureAwait(false);
                if (!result.Success)
                {
                    _io.Error.WriteLine($"Failed: {result.Message}");
                    return ExitCodes.Refused;
                }

                _io.Out.WriteLine("The next restart boots the service OS once (the boot menu stays hidden for everybody else). Restart now with: dmsfreeze restart");
                return ExitCodes.Success;
            }

            case "preflight" or "convert" or "build-baseline" or "uninstall" or "service-op":
                return await VhdxInstallAsync(sub, tail, cancellationToken).ConfigureAwait(false);

            default:
                throw new UsageException($"Unknown vhdx subcommand '{rest[0]}'.", "vhdx");
        }
    }
}
