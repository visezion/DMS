using Dms.Freeze.Client;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Security;

namespace Dms.Freeze.Console;

internal sealed partial class ConsoleApp
{
    // ----- read-only commands ----------------------------------------------------------------------------------------

    private async Task<int> StatusAsync(string[] rest, CancellationToken cancellationToken)
    {
        ParsedArgs args = ParsedArgs.Parse(rest, Names("json"), NoNames, "status");
        if (args.Positionals.Count > 0)
        {
            throw new UsageException("status takes no arguments.", "status");
        }

        IFreezeEngineClient client = ReadOnlyClient();

        // The console never asks for the recovery key: it is for the DMS server only.
        ProtectionReport report = await client.GetStatusAsync(
            new StatusRequest { Refresh = true, IncludeEvents = true, MaxEvents = 20, IncludeRecoveryKey = false }, cancellationToken).ConfigureAwait(false);

        // Defence in depth: even if an engine returned it unasked, the key is never printed or put in a log.
        report.RecoveryKey = null;

        if (args.Flag("json"))
        {
            WriteJson(report);
            return ExitCodes.Success;
        }

        HelloResult? hello = null;
        try
        {
            hello = await client.HelloAsync(cancellationToken).ConfigureAwait(false);
        }
        catch (FreezeClientException)
        {
            // The status above is what matters; the password note is a courtesy.
        }

        Rendering.Status(_io.Out, report, hello);
        return ExitCodes.Success;
    }

    private async Task<int> HelloAsync(string[] rest, CancellationToken cancellationToken)
    {
        ParsedArgs args = ParsedArgs.Parse(rest, Names("json"), NoNames, "hello");
        HelloResult hello = await ReadOnlyClient().HelloAsync(cancellationToken).ConfigureAwait(false);
        if (args.Flag("json"))
        {
            WriteJson(hello);
            return ExitCodes.Success;
        }

        _io.Out.WriteLine($"{hello.Name} {hello.Version}, API version {hello.ApiVersion}, install {hello.InstallId}, operating mode {hello.OperatingMode}");
        _io.Out.WriteLine($"Modes this build can enforce: {string.Join(", ", hello.SupportedModes)}");
        _io.Out.WriteLine($"Operations: {string.Join(", ", hello.Operations)}");
        _io.Out.WriteLine($"Largest request: {hello.MaxRequestBytes} bytes. Local console password: {(hello.PasswordConfigured ? "set" : "not set")}.");
        return ExitCodes.Success;
    }

    private async Task<int> DiagnosticsAsync(string[] rest, CancellationToken cancellationToken)
    {
        ParsedArgs args = ParsedArgs.Parse(rest, Names("json"), Names("lines"), "diagnostics");
        int lines = args.Int("lines", 1, 500, 40, "diagnostics");
        DiagnosticsResult result = await ReadOnlyClient().DiagnosticsAsync(
            new DiagnosticsRequest { IncludeEvents = true, MaxEvents = 50, IncludeLogTail = true, LogTailLines = lines }, cancellationToken).ConfigureAwait(false);

        if (args.Flag("json"))
        {
            WriteJson(result);
            return ExitCodes.Success;
        }

        _io.Out.WriteLine("Preflight:");
        Rendering.Preflight(_io.Out, result.Preflight);
        _io.Out.WriteLine();
        _io.Out.WriteLine("Recent events:");
        Rendering.Events(_io.Out, result.Events.Select(e => new EventListItem { Event = e }));
        if (result.EngineLogTail.Count > 0)
        {
            _io.Out.WriteLine();
            _io.Out.WriteLine("Engine log (newest last):");
            foreach (string line in result.EngineLogTail.TakeLast(lines))
            {
                _io.Out.WriteLine("  " + line);
            }
        }

        return ExitCodes.Success;
    }

    private async Task<int> EventsAsync(string[] rest, CancellationToken cancellationToken)
    {
        ParsedArgs args = ParsedArgs.Parse(rest, Names("json", "all"), Names("limit"), "events");
        int limit = args.Int("limit", 1, 1000, 50, "events");
        GetEventsResult result = await ReadOnlyClient().GetEventsAsync(
            new GetEventsRequest { Limit = limit, IncludeAcked = args.Flag("all") }, cancellationToken).ConfigureAwait(false);

        if (args.Flag("json"))
        {
            WriteJson(result);
            return ExitCodes.Success;
        }

        Rendering.Events(_io.Out, result.Events);
        return ExitCodes.Success;
    }

    // ----- mode changes ----------------------------------------------------------------------------------------------

    private async Task<int> SetModeAsync(string command, RequestedMode mode, string[] rest, bool applyNow, CancellationToken cancellationToken)
    {
        string[] options = applyNow ? [.. AuthOptions, .. RestartOptions, "reason"] : [.. AuthOptions, "reason"];
        ParsedArgs args = ParsedArgs.Parse(rest, Names(AuthFlags), Names(options), command);
        if (args.Positionals.Count > 0)
        {
            throw new UsageException($"{command} takes no arguments.", command);
        }

        RestartRequest restart = applyNow ? ParseRestart(args, RestartWhen.Now, command) : RestartRequest.None;
        IFreezeEngineClient client = await PrivilegedClientAsync(args, command, cancellationToken).ConfigureAwait(false);

        SetModeResult result = await client.SetModeAsync(
            new SetModeRequest { Mode = mode, Restart = restart, Reason = args.Option("reason") ?? $"dmsfreeze {command}" }, cancellationToken).ConfigureAwait(false);

        PrintModeResult(result);
        return ExitCodes.Success;
    }

    private async Task<int> ThawRestartsAsync(string[] rest, CancellationToken cancellationToken)
    {
        ParsedArgs args = ParsedArgs.Parse(rest, Names(AuthFlags), Names([.. AuthOptions, .. RestartOptions, "reason"]), "thaw-restarts");
        if (args.Positionals.Count != 1)
        {
            throw new UsageException("thaw-restarts needs the number of restarts.", "thaw-restarts");
        }

        int count = ParsedArgs.ParseInt(args.Positionals[0], 1, 50, "The number of restarts", "thaw-restarts");
        RestartRequest restart = ParseRestart(args, RestartWhen.Now, "thaw-restarts");
        IFreezeEngineClient client = await PrivilegedClientAsync(args, "thaw-restarts", cancellationToken).ConfigureAwait(false);

        SetModeResult result = await client.SetModeAsync(
            new SetModeRequest { Mode = RequestedMode.ThawedRestarts, Restarts = count, Restart = restart, Reason = args.Option("reason") ?? $"dmsfreeze thaw-restarts {count}" },
            cancellationToken).ConfigureAwait(false);

        PrintModeResult(result);
        return ExitCodes.Success;
    }

    private void PrintModeResult(SetModeResult result)
    {
        string restarts = result.ThawRestartsRemaining is { } n ? $" for {n} restart(s)" : string.Empty;
        _io.Out.WriteLine($"Requested mode: {Rendering.Wire(result.RequestedMode)}{restarts}.{(result.Replayed == true ? " (this request had already been handled)" : string.Empty)}");
        _io.Out.WriteLine(result.NextSessionVerified
            ? "The configuration for the next session was read back and matches."
            : "Warning: the configuration for the next session could NOT be confirmed. Check 'dmsfreeze status'.");
        _io.Out.WriteLine(Rendering.Restart(result.Restart, result.RestartRequired));
    }

    // ----- maintenance -----------------------------------------------------------------------------------------------

    private async Task<int> MaintenanceAsync(string[] rest, CancellationToken cancellationToken)
    {
        if (rest.Length == 0 || rest[0] is not ("begin" or "end"))
        {
            throw new UsageException("maintenance needs 'begin' or 'end'.", "maintenance");
        }

        string action = rest[0];
        string[] more = rest[1..];

        if (action == "begin")
        {
            ParsedArgs args = ParsedArgs.Parse(more, Names("password-stdin", "lock-users", "require-no-users"), Names([.. AuthOptions, .. RestartOptions, "minutes", "id"]), "maintenance");
            if (args.Positionals.Count > 0)
            {
                throw new UsageException("maintenance begin takes no arguments.", "maintenance");
            }

            int minutes = args.Int("minutes", 1, 1440, 120, "maintenance");
            RestartRequest restart = ParseRestart(args, RestartWhen.Now, "maintenance");
            IFreezeEngineClient client = await PrivilegedClientAsync(args, "maintenance", cancellationToken).ConfigureAwait(false);

            BeginMaintenanceResult result = await client.BeginMaintenanceAsync(
                new BeginMaintenanceRequest
                {
                    MaintenanceId = args.Option("id"),
                    DurationMinutes = minutes,
                    LockUsers = args.Flag("lock-users"),
                    RequireNoUsers = args.Flag("require-no-users"),
                    Restart = restart,
                },
                cancellationToken).ConfigureAwait(false);

            MaintenanceReport window = result.Maintenance;
            _io.Out.WriteLine($"Maintenance {window.Id} started. The engine re-freezes by itself at {Rendering.Timestamp(window.DeadlineAt)} at the latest.");
            _io.Out.WriteLine(result.AlreadyThawed
                ? "This session is already thawed, so changes are permanent from now on."
                : "Changes become permanent once the computer is back up in the thawed session.");
            _io.Out.WriteLine(Rendering.Restart(result.Restart, result.RestartRequired));
            return ExitCodes.Success;
        }
        else
        {
            ParsedArgs args = ParsedArgs.Parse(more, Names(AuthFlags), Names([.. AuthOptions, .. RestartOptions, "id", "outcome", "error"]), "maintenance");
            if (args.Positionals.Count > 0)
            {
                throw new UsageException("maintenance end takes no arguments.", "maintenance");
            }

            string outcome = args.Option("outcome") ?? "completed";
            if (outcome is not ("completed" or "failed" or "cancelled"))
            {
                throw new UsageException("--outcome must be completed, failed or cancelled.", "maintenance");
            }

            RestartRequest restart = ParseRestart(args, RestartWhen.Now, "maintenance");
            IFreezeEngineClient client = await PrivilegedClientAsync(args, "maintenance", cancellationToken).ConfigureAwait(false);

            EndMaintenanceResult result = await client.EndMaintenanceAsync(
                new EndMaintenanceRequest { MaintenanceId = args.Option("id"), Outcome = outcome, Error = args.Option("error"), Restart = restart },
                cancellationToken).ConfigureAwait(false);

            _io.Out.WriteLine($"Maintenance {result.MaintenanceId} ended ({outcome}). The engine requested {Rendering.Wire(result.RequestedMode)} for the next session.");
            _io.Out.WriteLine(Rendering.Restart(result.Restart, result.RestartRequired));
            return ExitCodes.Success;
        }
    }

    // ----- restart ---------------------------------------------------------------------------------------------------

    private async Task<int> RestartAsync(string[] rest, CancellationToken cancellationToken)
    {
        ParsedArgs args = ParsedArgs.Parse(rest, Names("password-stdin", "if-no-users", "force"), Names([.. AuthOptions, "delay", "message"]), "restart");
        if (args.Positionals.Count > 1 || (args.Positionals.Count == 1 && args.Positionals[0] != "cancel"))
        {
            throw new UsageException("restart takes no arguments, or the word 'cancel'.", "restart");
        }

        bool cancel = args.Positionals.Count == 1;
        if (cancel && (args.Flag("if-no-users") || args.Flag("force") || args.Option("delay") is not null || args.Option("message") is not null))
        {
            throw new UsageException("restart cancel takes no other options.", "restart");
        }

        int delay = args.Int("delay", 0, 3600, 60, "restart");
        IFreezeEngineClient client = await PrivilegedClientAsync(args, "restart", cancellationToken).ConfigureAwait(false);

        if (cancel)
        {
            CancelRestartResult cancelled = await client.CancelRestartAsync(cancellationToken).ConfigureAwait(false);
            _io.Out.WriteLine(cancelled.Cancelled || cancelled.DeferredIntentCleared
                ? "The pending restart was cancelled."
                : "No restart was pending.");
            return ExitCodes.Success;
        }

        ScheduleRestartResult result = await client.ScheduleRestartAsync(
            new ScheduleRestartRequest
            {
                When = args.Flag("if-no-users") ? RestartWhen.IfNoUsers : RestartWhen.Now,
                DelaySeconds = delay,
                Message = args.Option("message"),
                Force = args.Flag("force"),
            },
            cancellationToken).ConfigureAwait(false);

        _io.Out.WriteLine(Rendering.Restart(result.Restart, restartRequired: true));
        return result.Restart.Scheduled || result.Restart.DeferredReason == "users_signed_in" ? ExitCodes.Success : ExitCodes.Refused;
    }

    // ----- recovery ----------------------------------------------------------------------------------------------------

    private async Task<int> RecoveryAsync(string[] rest, CancellationToken cancellationToken)
    {
        if (rest.Length > 0 && rest[0] is "preflight" or "build-winpe" or "capture" or "reimage" or "boot-once" or "cancel" or "status" or "import-image" or "import-winpe" or "arm-capture")
        {
            return await RecoveryOpsAsync(rest[0], rest[1..], cancellationToken).ConfigureAwait(false);
        }

        if (rest.Length == 0 || rest[0] is not ("challenge" or "redeem"))
        {
            throw new UsageException("recovery needs 'challenge', 'redeem', 'preflight', 'build-winpe', 'capture', 'reimage', 'boot-once', 'cancel', 'status', 'import-image' or 'import-winpe'.", "recovery");
        }

        if (rest[0] == "challenge")
        {
            ParsedArgs args = ParsedArgs.Parse(rest[1..], NoNames, NoNames, "recovery");
            if (args.Positionals.Count != 1)
            {
                throw new UsageException("recovery challenge needs a purpose: thaw_next_restart, unlock_console_60m or emergency_recovery.", "recovery");
            }

            RecoveryChallengeResult challenge = await ReadOnlyClient().RecoveryChallengeAsync(args.Positionals[0], cancellationToken).ConfigureAwait(false);
            _io.Out.WriteLine($"Challenge: {challenge.Challenge}");
            _io.Out.WriteLine($"Purpose  : {challenge.Purpose}");
            _io.Out.WriteLine($"Expires  : {Rendering.Timestamp(challenge.ExpiresAt)}");
            _io.Out.WriteLine();
            _io.Out.WriteLine("Read the challenge to a DMS administrator. They give you a 10 digit response, which you enter with:");
            _io.Out.WriteLine($"  dmsfreeze recovery redeem {challenge.Challenge} <response>");
            return ExitCodes.Success;
        }

        ParsedArgs redeem = ParsedArgs.Parse(rest[1..], NoNames, Names(RestartOptions), "recovery");
        if (redeem.Positionals.Count != 2)
        {
            throw new UsageException("recovery redeem needs the challenge and the response code.", "recovery");
        }

        RestartRequest restart = ParseRestart(redeem, RestartWhen.None, "recovery");

        // A recovery code is its own proof: no password, no session token.
        RecoveryRedeemResult result = await ReadOnlyClient().RecoveryRedeemAsync(
            new RecoveryRedeemRequest { Challenge = redeem.Positionals[0], Code = redeem.Positionals[1], Restart = restart }, cancellationToken).ConfigureAwait(false);

        _io.Out.WriteLine($"Recovery accepted ({result.Purpose}): {result.Effect.Replace('_', ' ')}.");
        if (!string.IsNullOrEmpty(result.SessionToken))
        {
            _io.Out.WriteLine($"Console session token (valid until {(result.SessionExpiresAt is { } expires ? Rendering.Timestamp(expires) : "60 minutes from now")}):");
            _io.Out.WriteLine($"  {result.SessionToken}");
            _io.Out.WriteLine("Use it instead of the password: dmsfreeze <command> --recovery-token <token>");
        }

        if (result.RequestedMode is { } mode)
        {
            _io.Out.WriteLine($"Requested mode is now {Rendering.Wire(mode)}.");
        }

        _io.Out.WriteLine(Rendering.Restart(result.Restart, result.RestartRequired));
        return ExitCodes.Success;
    }

    // ----- local console password --------------------------------------------------------------------------------------

    private async Task<int> PasswordAsync(string[] rest, CancellationToken cancellationToken)
    {
        if (rest.Length == 0 || rest[0] != "set")
        {
            throw new UsageException("password needs 'set'.", "password");
        }

        ParsedArgs args = ParsedArgs.Parse(rest[1..], Names("password-stdin", "new-password-stdin"), Names(AuthOptions), "password");
        if (args.Positionals.Count > 0)
        {
            throw new UsageException("password set takes no arguments.", "password");
        }

        // The current password (if any) is read first, then the new one.
        IFreezeEngineClient client = await PrivilegedClientAsync(args, "password", cancellationToken).ConfigureAwait(false);

        string? password;
        if (args.Flag("new-password-stdin"))
        {
            password = _io.ReadLine();
        }
        else
        {
            if (_io.IsInputRedirected)
            {
                throw new UsageException("Run this interactively, or pass the new password with --new-password-stdin.", "password");
            }

            password = _io.ReadSecret("New local console password: ");
            string? repeat = _io.ReadSecret("Repeat the new password: ");
            if (password != repeat)
            {
                throw new UsageException("The two passwords are not the same. Nothing was changed.", "password");
            }
        }

        if (string.IsNullOrEmpty(password) || password.Length < 8)
        {
            throw new UsageException("The password must be at least 8 characters. Nothing was changed.", "password");
        }

        await client.SetLocalPasswordAsync(LocalPasswordHasher.CreateHash(password), cancellationToken: cancellationToken).ConfigureAwait(false);
        _io.Out.WriteLine("The local console password was set.");
        return ExitCodes.Success;
    }
}
