namespace Dms.Freeze.Console;

/// <summary>The help texts of <c>dmsfreeze</c>.</summary>
internal static class Usage
{
    private const string Credentials =
        """
          Credentials (state changing commands only, and only when a local console password is configured):
            --password-stdin          read the password from the first line of standard input (default: prompt)
            --recovery-token <token>  use a console session token from 'recovery redeem' instead of the password
        """;

    private const string RestartHelp =
        """
          --restart <now|if-no-users|none>   when to restart (default: now)
            --delay <seconds>                  seconds before the restart, 0-3600 (default: 60)
            --message <text>                   message shown to signed-in users
        """;

    public static string For(string? topic) => (topic?.ToLowerInvariant()) switch
    {
        "status" => Block("dmsfreeze status [--json]", "Shows what is requested, what is in force right now, and anything that needs attention.", "  --json   print the full protection report as JSON"),
        "hello" => Block("dmsfreeze hello [--json]", "Shows the engine's version, API version, install id and the operations it offers.", "  --json   print the raw answer as JSON"),
        "freeze" => Block("dmsfreeze freeze [options]", "Requests the frozen mode and restarts to enter it. Protection starts after the restart.",
            "  --reason <text>   why (kept in the engine's events)\n  " + RestartHelp + "\n" + Credentials),
        "thaw" => Block("dmsfreeze thaw [options]", "Turns protection off from the next session and restarts to enter it. Changes made while thawed are permanent.",
            "  --reason <text>   why (kept in the engine's events)\n  " + RestartHelp + "\n" + Credentials),
        "thaw-restarts" => Block("dmsfreeze thaw-restarts <n> [options]", "Stays thawed for the next n restarts (1-50), then freezes again by itself.",
            "  --reason <text>   why (kept in the engine's events)\n  " + RestartHelp + "\n" + Credentials),
        "freeze-next" => Block("dmsfreeze freeze-next [options]", "Requests the frozen mode for the NEXT restart. Nothing is restarted.",
            "  --reason <text>   why (kept in the engine's events)\n" + Credentials),
        "thaw-next" => Block("dmsfreeze thaw-next [options]", "Requests the thawed mode for the NEXT restart. Nothing is restarted.",
            "  --reason <text>   why (kept in the engine's events)\n" + Credentials),
        "maintenance" => Block("dmsfreeze maintenance begin|end [options]", "Starts or ends a maintenance window: the engine thaws, and re-freezes by itself when the window ends or its deadline passes.",
            "  begin:  --minutes <1-1440> (default 120)  --require-no-users  --id <uuid>\n"
            + "          --lock-users (this build refuses it: signing users out is not supported)\n"
            + "  end:    --id <uuid>  --outcome <completed|failed|cancelled>  --error <text>\n  " + RestartHelp + "\n" + Credentials),
        "restart" => Block("dmsfreeze restart [--delay <seconds>] [--if-no-users] [--message <text>] [--force]\n       dmsfreeze restart cancel",
            "Schedules a restart (default delay 60 seconds), or aborts a pending one. --force skips the restart loop guard.", Credentials),
        "diagnostics" => Block("dmsfreeze diagnostics [--lines <n>] [--json]", "Preflight checks (what would stop protection from working), recent events and the end of the engine log.",
            "  --lines <n>   log lines to show, 1-500 (default 40)\n  --json        print everything as JSON"),
        "events" => Block("dmsfreeze events [--all] [--limit <n>] [--json]", "Recent engine events. A * marks events the DMS server has not received yet.",
            "  --all         include events the server already acknowledged\n  --limit <n>   at most n events, 1-1000 (default 50)\n  --json        print as JSON"),
        "recovery" => Block("dmsfreeze recovery challenge <purpose>\n       dmsfreeze recovery redeem <challenge> <code> [options]\n       dmsfreeze recovery preflight [--json]\n       dmsfreeze recovery build-winpe [--adk <folder>] [--dry-run]\n       dmsfreeze recovery capture <baseline-id> [--note <text>] [--dry-run]\n       dmsfreeze recovery reimage [--baseline <id>] [--keep <folder>] [--bitlocker-unlock suspend|recovery_key] [--key-escrow-confirmed] [--dry-run]\n                [--unattend <file> --bootstrap <folder> [--drivers <folder>] [--bootex] [--no-bcdboot] [--marker k=v;k=v]] [--require-bitlocker-off] [--json]\n       dmsfreeze recovery import-image --file <wim> --id <id> --sha256 <hex> [--index <n>] [--name <text>] [--build <text>] [--generalized] [--json]\n       dmsfreeze recovery import-winpe --wim <boot.wim> --wim-sha256 <hex> --sdi <boot.sdi> --sdi-sha256 <hex> [--arch amd64] [--json]\n       dmsfreeze recovery boot-once [--dry-run]\n       dmsfreeze recovery cancel\n       dmsfreeze recovery status [--json]",
            "Offline recovery. 'challenge' shows 9 digits to read to a DMS administrator, who answers with a 10 digit code for 'redeem'.\n"
            + "Purposes: thaw_next_restart (thaw for one restart), unlock_console_60m (administer without the password for 60 minutes), emergency_recovery.",
            "  redeem:  --restart <now|if-no-users|none> (default: none)  --delay <seconds>  --message <text>\n"
            + "EXPERIMENTAL re-image recovery (lab only, unverified; works on this machine, not through the engine, elevated):\n"
            + "  preflight    read only: WinPE/ADK, baseline image and hashes, free space, BitLocker\n"
            + "  build-winpe  build the recovery WinPE from the Windows ADK + WinPE add-on YOU installed (DMS never ships them)\n"
            + "  capture      capture this Windows (VSS + DISM) into a baseline image under \\DMSRecovery\\images\n"
            + "  reimage      verify hashes, arm ONE one-time boot into the WinPE that re-applies the baseline (BitLocker: protectors are suspended for one reboot); restart afterwards\n"
            + "  boot-once    one-time boot into the WinPE shell for emergency recovery (no image applied)\n"
            + "  cancel       undo an armed request\n"
            + "  status       pending request, last result, images (--json for JSON)\n"
            + "  --dry-run    print the plan, change nothing\n"
            + "Golden images (the DMS agent runs these as SYSTEM; files come from the DMS image library):\n"
            + "  import-image   move a downloaded WIM into \\DMSRecovery\\images, verify it against --sha256 and pin the hash (--generalized for a sysprep image)\n"
            + "  import-winpe   the same for a WinPE built with your ADK (boot.wim + boot.sdi)\n"
            + "  reimage --unattend/--bootstrap  put a generalized image on this PC and personalize it: drivers, answer file (name, offline domain join),\n"
            + "                 first-boot bootstrap that re-installs the DMS agent, boot files (bcdboot; --bootex for the Windows UEFI CA 2023 files), image marker\n"
            + "  --json         one JSON object instead of text (same exit codes)"),
        "password" => Block("dmsfreeze password set [--password-stdin] [--new-password-stdin] [--recovery-token <token>]",
            "Sets the local console password that interactive administrators need for state changing commands (at least 8 characters).",
            "  --new-password-stdin   read the NEW password from standard input (after the current one, when both are given)"),
        "vhdx" => Block("dmsfreeze vhdx provision --base <path.vhdx> [--host-volume <letter>] [--keep-versions N] [--source-entry <guid>] [--stage <folder>] [--dry-run] [--undo]\n       dmsfreeze vhdx status [--json]\n       dmsfreeze vhdx boot-once service-os\n       dmsfreeze vhdx preflight [--json] [--fixed]\n       dmsfreeze vhdx convert [--fixed] [--dry-run] [--abort]\n       dmsfreeze vhdx build-baseline --wim <file> --index <n> [--unattend <xml>] [--stage <folder>] [--size-gb N] [--fixed] [--dry-run]\n       dmsfreeze vhdx uninstall --request",
            "Experimental, certificate-free DMS Native Protection. 'provision' builds the \\DMSNative layout around an existing baseline VHDX (move it to base-v1.vhdx, prepare it offline, create the first frozen child, the three boot entries, control) and makes the frozen entry the default. Run it from a Windows that is NOT booted from that baseline (the service OS or a recovery environment), elevated. It works on this machine only: it does not use the engine.",
            "  --base <path>          the existing baseline .vhdx (detached, not in use, not a differencing disk)\n  --host-volume <letter> the NTFS volume that holds \\DMSNative (default: the base file's volume)\n  --keep-versions <n>    baseline versions that can be rolled back to, 1-5 (default 2)\n  --source-entry <guid>  the BCD loader entry of the service OS to copy (default: the entry running now)\n  --stage <folder>       copy engine/agent install files into the baseline (ProgramData\\DMS\\Setup)\n  --dry-run              print the plan, change nothing\n  --undo                 restore the previous boot default and menu timeout, remove the DMS entries, child disks and control (never the base files); needs --host-volume\n  status                 read only: control, boot entries, files, chain, readiness\n  --json                 status as JSON\n  preflight              read only: can this PC be converted? checks (pass/warn/fail), space estimate\n  convert                capture this Windows (VSS + DISM) into a new baseline VHDX, provision it, install the service-OS helper, disable the DMS agent and engine in this Windows; resumable, prints phase=<name> percent=<n>; any failure before the provisioning leaves the PC unchanged; --abort cleans up an interrupted run\n  build-baseline         the same from a WIM image (apply index n, optional unattend file and DMS install folder)\n  uninstall --request    from the protected Windows: schedule the removal (the service-OS helper undoes it after a one-time boot into the service OS)\n  --critical-free-mb/--warning-free-mb  host-space thresholds for the planning (default 10240/20480)\n  boot-once service-os   the next restart boots the remembered service OS loader once (the boot menu is hidden: it shows only the entry that boots next, with no timeout); recovery without a menu"),
        _ => General,
    };

    private static string Block(string synopsis, string summary, string details) =>
        $"Usage: {synopsis}\n\n{summary}\n\n{details}\n";

    private const string General =
        """
        dmsfreeze - administer the DMS Freeze engine on this computer

        Usage: dmsfreeze <command> [options]

        Commands:
          status [--json]                      show the protection state
          freeze                               freeze (protect) and restart to apply it
          thaw                                 thaw (unprotect) and restart to apply it
          thaw-restarts <n>                    stay thawed for n restarts, then freeze again
          freeze-next                          freeze at the next restart (starts no restart)
          thaw-next                            thaw at the next restart (starts no restart)
          maintenance begin|end                start or end a maintenance window
          restart [cancel]                     schedule or cancel a restart
          diagnostics [--json]                 preflight checks, events and the engine log
          events [--all] [--json]              recent engine events
          recovery challenge <purpose>         start an offline recovery
          recovery redeem <challenge> <code>   complete it with the response code
          recovery preflight|build-winpe|capture|reimage|boot-once|cancel|status|import-image|import-winpe   WinPE re-image and golden images (pilot; works on this machine, not via the engine)
          password set                         set the local console password
          hello [--json]                       engine version and capabilities
          vhdx provision|status|boot-once|preflight|convert|build-baseline|uninstall   experimental DMS Native Protection: build the VHDX layout, diagnostics (works on this machine, not via the engine)
          help [command]                       this text, or the help of one command

        Every command that talks to the engine needs an elevated administrator prompt ('Run as administrator'). The engine's pipe is closed
        to everybody else, so from a normal prompt even status, hello, diagnostics, events and 'recovery challenge' fail with exit code 5.
        Only help and version work without one.
        freeze, thaw, thaw-restarts, freeze-next, thaw-next, maintenance, restart and password set change the machine. When a local console
        password is configured they ask for it. 'recovery redeem' changes the machine too, but its response code is its own proof, so it
        never asks for the password. The other commands only read.

        Exit codes: 0 done, 1 refused by the engine, 2 wrong command line, 3 password needed or wrong, 4 engine not reachable,
                    5 not elevated, 6 timed out, 7 answer not understood, 70 unexpected failure.

        """;
}
