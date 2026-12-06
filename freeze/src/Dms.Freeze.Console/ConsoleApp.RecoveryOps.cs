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
                ParsedArgs args = ParsedArgs.Parse(tail, Names("dry-run", "key-escrow-confirmed", "bootex", "no-bcdboot", "require-bitlocker-off", "json"),
                    Names("baseline", "keep", "bitlocker-unlock", "volume", "unattend", "bootstrap", "drivers", "marker"), "recovery");
                NoPositionals(args, "recovery reimage");
                string unlock = args.Option("bitlocker-unlock") ?? "suspend";
                PersonalizeRequest? personalize = null;
                if (args.Option("unattend") is { } unattend)
                {
                    personalize = new PersonalizeRequest
                    {
                        UnattendPath = unattend,
                        BootstrapDirectory = args.Option("bootstrap") ?? throw new UsageException("--unattend needs --bootstrap <folder> (the first-boot bootstrap).", "recovery"),
                        DriversDirectory = args.Option("drivers"),
                        BootEx = args.Flag("bootex"),
                        Bcdboot = !args.Flag("no-bcdboot"),
                        Marker = ParseMarker(args.Option("marker")),
                    };
                }

                return Print(await _recoveryFactory().ReimageAsync(new ReimageRequest
                {
                    BaselineId = args.Option("baseline"),
                    Volume = args.Option("volume"),
                    BitLockerUnlock = unlock,
                    KeepPaths = args.Option("keep") is { } keep ? [keep] : [],
                    KeyEscrowConfirmed = args.Flag("key-escrow-confirmed"),
                    DryRun = args.Flag("dry-run"),
                    RequestedBy = identity,
                    Personalize = personalize,
                    RequireBitLockerOff = args.Flag("require-bitlocker-off"),
                }, cancellationToken).ConfigureAwait(false), "Re-image request",
                "ARMED. The next restart boots the recovery WinPE once, which replaces Windows with the baseline image. Restart with: dmsfreeze restart. Undo before restarting with: dmsfreeze recovery cancel",
                args.Flag("json"));
            }

            case "import-image":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("generalized", "json"), Names("file", "id", "sha256", "index", "name", "build"), "recovery");
                NoPositionals(args, "recovery import-image");
                return Print(await _recoveryFactory().ImportImageAsync(new ImportImageRequest
                {
                    Id = Required(args, "id", "recovery import-image"),
                    SourcePath = Required(args, "file", "recovery import-image"),
                    Sha256 = Required(args, "sha256", "recovery import-image"),
                    ImageIndex = int.TryParse(args.Option("index"), out int index) ? index : 1,
                    ImageName = args.Option("name"),
                    OsBuild = args.Option("build"),
                    Generalized = args.Flag("generalized"),
                    RequestedBy = identity,
                }, cancellationToken).ConfigureAwait(false), "Image import", "The image is in \\DMSRecovery\\images, verified against the given hash and pinned.", args.Flag("json"));
            }

            case "arm-capture":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("json"), Names("id", "name", "unattend", "bootstrap"), "recovery");
                NoPositionals(args, "recovery arm-capture");
                PersonalizeRequest? personalize = args.Option("unattend") is { } unattendFile
                    ? new PersonalizeRequest { UnattendPath = unattendFile, BootstrapDirectory = Required(args, "bootstrap", "recovery arm-capture") }
                    : null;
                return Print(await _recoveryFactory().ArmCaptureAsync(Required(args, "id", "recovery arm-capture"), args.Option("name"), personalize, identity, cancellationToken).ConfigureAwait(false),
                    "Capture request", "ARMED. The next restart boots the recovery WinPE once, which captures this volume. Restart now.", args.Flag("json"));
            }

            case "import-winpe":
            {
                ParsedArgs args = ParsedArgs.Parse(tail, Names("json"), Names("wim", "wim-sha256", "sdi", "sdi-sha256", "arch", "signer"), "recovery");
                NoPositionals(args, "recovery import-winpe");
                return Print(await _recoveryFactory().ImportWinPeAsync(new ImportWinPeRequest
                {
                    WimPath = Required(args, "wim", "recovery import-winpe"),
                    WimSha256 = Required(args, "wim-sha256", "recovery import-winpe"),
                    SdiPath = Required(args, "sdi", "recovery import-winpe"),
                    SdiSha256 = Required(args, "sdi-sha256", "recovery import-winpe"),
                    Architecture = args.Option("arch") ?? "amd64",
                    BootSigner = args.Option("signer"),
                    RequestedBy = identity,
                }, cancellationToken).ConfigureAwait(false), "WinPE import", "The WinPE is in \\DMSRecovery\\winpe, verified and pinned.", args.Flag("json"));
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

    private static string Required(ParsedArgs args, string name, string command) =>
        args.Option(name) is { Length: > 0 } value ? value : throw new UsageException($"{command} needs --{name}.", "recovery");

    /// <summary><c>image_id=img-1;version=4</c> -> marker values written to <c>HKLM\SOFTWARE\DMS\Image</c> of the applied Windows.</summary>
    private static IReadOnlyDictionary<string, string> ParseMarker(string? text)
    {
        var marker = new Dictionary<string, string>(StringComparer.Ordinal);
        foreach (string pair in (text ?? string.Empty).Split(';', StringSplitOptions.RemoveEmptyEntries | StringSplitOptions.TrimEntries))
        {
            int eq = pair.IndexOf('=');
            if (eq > 0)
            {
                marker[pair[..eq].Trim()] = pair[(eq + 1)..].Trim();
            }
        }

        return marker;
    }

    private int Print(RecoveryOperationResult result, string title, string success, bool json = false)
    {
        if (json)
        {
            // For the DMS agent: one JSON object, the same exit codes.
            WriteJson(new
            {
                ok = result.Ok,
                dry_run = result.DryRun,
                error_code = result.ErrorCode,
                error = result.Error,
                restart_required = result.RestartRequired,
                steps = result.Steps.Select(s => new { name = s.Name, status = s.Status, detail = s.Detail }),
                details = result.Details,
            });
            return result.Ok ? ExitCodes.Success : ExitCodes.Refused;
        }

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
