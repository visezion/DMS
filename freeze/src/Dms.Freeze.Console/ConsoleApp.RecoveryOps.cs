using Dms.Freeze.Core.Providers.Recovery;

namespace Dms.Freeze.Console;

internal sealed partial class ConsoleApp
{
    /// <summary>
    /// <c>dmsfreeze recovery preflight|build-winpe|capture|reimage|boot-once|cancel|status</c> (EXPERIMENTAL, lab only). Like <c>dmsfreeze vhdx</c> it works on this machine and does not use the engine pipe,
    /// because it has to run from the physical Windows (or a service OS) and drives bcdedit, manage-bde and DISM directly.
    /// </summary>
    private async Task<int> RecoveryOpsAsync(string sub, string[] tail, CancellationToken cancellationToken)
    {
        string identity = Environment.UserName;
        switch (sub)
        {
            case "preflight":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("json"), NoNames, "recovery");
                NoPositionals(args, "recovery preflight");
                RecoveryPreflight pre = await _recoveryFactory().PreflightAsync(cancellationToken).ConfigureAwait(false);
                if (args.Flag("json"))
                {
                    WriteJson(pre);
                    return ExitCodes.Success;
                }

                foreach (RecoveryCheck check in pre.Checks)
                {
                    _io.Out.WriteLine($"  [{check.Status,-7}] {check.Id}: {check.Detail}");
                }

                _io.Out.WriteLine($"Build WinPE: {(pre.CanBuildWinPe ? "possible" : "blocked")}   Capture: {(pre.CanCapture ? "possible" : "blocked")}   Re-image: {(pre.CanReimage ? "possible" : "blocked")}");
                _io.Out.WriteLine("Experimental, lab only: nothing here has been verified on real hardware.");
                return ExitCodes.Success;
            }

            case "build-winpe":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("dry-run"), Names("adk"), "recovery");
                NoPositionals(args, "recovery build-winpe");
                return Print(await _recoveryFactory().BuildWinPeAsync(args.Flag("dry-run"), identity, args.Option("adk"), cancellationToken).ConfigureAwait(false),
                    "WinPE build", "The recovery WinPE is built and its hash recorded. Check it with: dmsfreeze recovery preflight");
            }

            case "capture":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("dry-run"), Names("note", "volume"), "recovery");
                if (args.Positionals.Count != 1)
                {
                    throw new UsageException("recovery capture needs a baseline id (letters, digits, '-' or '_').", "recovery");
                }

                return Print(await _recoveryFactory().CaptureAsync(new CaptureRequest
                {
                    BaselineId = args.Positionals[0],
                    Volume = args.Option("volume"),
                    Note = args.Option("note"),
                    DryRun = args.Flag("dry-run"),
                    RequestedBy = identity,
                }, cancellationToken).ConfigureAwait(false), "Baseline capture", "The baseline image is captured, hashed and recorded.");
            }

            case "reimage":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("dry-run", "key-escrow-confirmed"), Names("baseline", "keep", "bitlocker-unlock", "volume"), "recovery");
                NoPositionals(args, "recovery reimage");
                string unlock = args.Option("bitlocker-unlock") ?? "suspend";
                return Print(await _recoveryFactory().ReimageAsync(new ReimageRequest
                {
                    BaselineId = args.Option("baseline"),
                    Volume = args.Option("volume"),
                    BitLockerUnlock = unlock,
                    KeepPaths = args.Option("keep") is { } keep ? [keep] : [],
                    KeyEscrowConfirmed = args.Flag("key-escrow-confirmed"),
                    DryRun = args.Flag("dry-run"),
                    RequestedBy = identity,
                }, cancellationToken).ConfigureAwait(false), "Re-image request",
                "ARMED. The next restart boots the recovery WinPE once, which replaces Windows with the baseline image. Restart with: dmsfreeze restart. Undo before restarting with: dmsfreeze recovery cancel");
            }

            case "boot-once":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("dry-run"), NoNames, "recovery");
                NoPositionals(args, "recovery boot-once");
                return Print(await _recoveryFactory().BootOnceAsync(new RecoveryBootOnceRequest { DryRun = args.Flag("dry-run"), RequestedBy = identity }, cancellationToken).ConfigureAwait(false),
                    "Recovery boot", "ARMED. The next restart boots the recovery WinPE once (shell, no image applied). Undo with: dmsfreeze recovery cancel");
            }

            case "cancel":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, NoNames, NoNames, "recovery");
                NoPositionals(args, "recovery cancel");
                return Print(await _recoveryFactory().CancelAsync(cancellationToken).ConfigureAwait(false), "Cancel", "Nothing is armed any more.");
            }

            case "status":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("json"), NoNames, "recovery");
                NoPositionals(args, "recovery status");
                RecoveryStatus status = await _recoveryFactory().StatusAsync(cancellationToken).ConfigureAwait(false);
                if (args.Flag("json"))
                {
                    WriteJson(status);
                    return ExitCodes.Success;
                }

                _io.Out.WriteLine($"Host volume : {status.HostVolume}   BitLocker: {status.BitLocker}");
                _io.Out.WriteLine($"WinPE       : {(status.WinPePresent ? "present" : "not built")}" + (status.WinPe is { } w ? $" (built {w.BuiltAt:u}, sha256 {Short(w.Sha256)})" : string.Empty));
                foreach (BaselineManifest b in status.Baselines)
                {
                    _io.Out.WriteLine($"Baseline    : {b.Id}  {b.SizeBytes / (1024 * 1024)} MB  {b.CreatedAt:u}  sha256 {Short(b.Sha256)}");
                }

                _io.Out.WriteLine(status.Pending is { } p
                    ? $"Pending     : {p.Op} (baseline {p.BaselineId ?? "-"}) requested {p.RequestedAt:u}, one-time boot {(status.BootSequenceArmed ? "ARMED" : "not armed")}"
                    : "Pending     : none");
                if (status.LastResult is { } r)
                {
                    _io.Out.WriteLine($"Last result : {r.Op} {(r.Ok ? "ok" : "FAILED")} {r.FinishedAt:u} {r.Message}");
                }

                foreach (string problem in status.Problems)
                {
                    _io.Out.WriteLine("  problem " + problem);
                }

                return ExitCodes.Success;
            }

            default:
                throw new UsageException($"Unknown recovery subcommand '{sub}'.", "recovery");
        }
    }

    private static string Short(string sha) => sha.Length > 12 ? sha[..12] + "..." : sha;

    private int Print(RecoveryOperationResult result, string title, string success)
    {
        _io.Out.WriteLine(result.DryRun ? "DRY RUN: nothing is changed." : title + ":");
        foreach (RecoveryStep step in result.Steps)
        {
            _io.Out.WriteLine($"  [{step.Status,-8}] {step.Name}: {step.Detail}");
        }

        if (!result.Ok)
        {
            _io.Error.WriteLine($"Failed: {result.Error}");
            return ExitCodes.Refused;
        }

        _io.Out.WriteLine(result.DryRun ? "The plan is above." : success);
        return ExitCodes.Success;
    }
}
