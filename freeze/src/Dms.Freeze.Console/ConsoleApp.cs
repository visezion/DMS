using System.Reflection;
using Dms.Freeze.Client;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Engine;
using Dms.Freeze.Core.Models;

namespace Dms.Freeze.Console;

/// <summary>
/// <c>dmsfreeze.exe</c>: command line administration of the DMS Freeze engine. It talks to the engine ONLY through the client SDK
/// (<see cref="IFreezeEngineClient"/>), never touches the write filter itself, and never asks for or prints the recovery key.
/// Every command that talks to the engine needs an elevated prompt: the engine pipe is closed to everybody else, so a normal prompt
/// ends with <see cref="ExitCodes.NotElevated"/>. State changing commands also need, when a local console password is configured,
/// that password (prompted for, or read from standard input with <c>--password-stdin</c>) or a console session token from a recovery code.
/// </summary>
internal sealed partial class ConsoleApp
{
    private static readonly IReadOnlySet<string> NoNames = new HashSet<string>();

    private readonly IConsoleIo _io;
    private readonly Func<FreezeClientOptions, IFreezeEngineClient> _clientFactory;
    private readonly Func<Dms.Freeze.Core.Providers.Vhdx.VhdxProvisioner> _vhdxFactory;
    private readonly Func<Dms.Freeze.Core.Providers.Recovery.RecoveryManager> _recoveryFactory;
    private readonly Func<Dms.Freeze.Core.Providers.Vhdx.VhdxOptions, Dms.Freeze.Core.Providers.Vhdx.Install.NativeInstallation> _installFactory;

    /// <param name="io">The terminal.</param>
    /// <param name="clientFactory">Creates the engine client for the given credentials. Tests substitute a fake.</param>
    /// <param name="installFactory">Creates the convert/preflight/service-op tools (<c>dmsfreeze vhdx convert</c>). Tests substitute fakes.</param>
    /// <param name="vhdxFactory">Creates the vhdx provisioning tool (<c>dmsfreeze vhdx</c> works on the machine itself, not through the engine). Tests substitute fakes.</param>
    public ConsoleApp(IConsoleIo io, Func<FreezeClientOptions, IFreezeEngineClient>? clientFactory = null, Func<Dms.Freeze.Core.Providers.Vhdx.VhdxProvisioner>? vhdxFactory = null,
        Func<Dms.Freeze.Core.Providers.Vhdx.VhdxOptions, Dms.Freeze.Core.Providers.Vhdx.Install.NativeInstallation>? installFactory = null,
        Func<Dms.Freeze.Core.Providers.Recovery.RecoveryManager>? recoveryFactory = null)
    {
        _recoveryFactory = recoveryFactory ?? (() => Dms.Freeze.Core.Providers.Recovery.RecoveryProtectionProvider.CreateConsoleManager(Version));
        _io = io;
        _vhdxFactory = vhdxFactory ?? Dms.Freeze.Core.Providers.Vhdx.VhdxProvisioning.CreateDefault;
        _installFactory = installFactory ?? (options => Dms.Freeze.Core.Providers.Vhdx.Install.NativeInstallation.CreateDefault(options));
        _clientFactory = clientFactory ?? (options => new FreezeEngineClient(options));
    }

    /// <summary>The console's own version, for example <c>0.1.0</c>.</summary>
    public static string Version { get; } = ReadVersion();

    private static string ReadVersion()
    {
        string? informational = typeof(ConsoleApp).Assembly.GetCustomAttribute<AssemblyInformationalVersionAttribute>()?.InformationalVersion;
        if (string.IsNullOrWhiteSpace(informational))
        {
            return "0.0.0";
        }

        int plus = informational.IndexOf('+', StringComparison.Ordinal);
        return plus > 0 ? informational[..plus] : informational;
    }

    /// <summary>Runs one command line and returns the process exit code (see <see cref="ExitCodes"/>).</summary>
    public async Task<int> RunAsync(string[] args, CancellationToken cancellationToken)
    {
        try
        {
            return await DispatchAsync(args, cancellationToken).ConfigureAwait(false);
        }
        catch (UsageException ex)
        {
            _io.Error.WriteLine($"Error: {ex.Message}");
            _io.Error.WriteLine();
            _io.Error.Write(Usage.For(ex.Topic));
            return ExitCodes.Usage;
        }
        catch (FreezeUnauthorizedException ex)
        {
            _io.Error.WriteLine(ex.LockedOut
                ? $"The console is locked after too many wrong passwords. Try again in {Math.Max(1, (int)Math.Ceiling((ex.RetryAfter ?? TimeSpan.FromMinutes(15)).TotalMinutes))} minute(s)."
                : ex.PasswordRequired
                    ? "The local console password is missing or wrong. Enter it when prompted, pass it with --password-stdin, or use --recovery-token."
                    : $"Not authorised: {ex.Message}");
            return ExitCodes.Unauthorized;
        }
        catch (FreezeEngineUnavailableException ex)
        {
            _io.Error.WriteLine(ex.ServiceNotRunning
                ? "The DMS Freeze engine is not running. Start the service (for example: Start-Service DmsFreeze) and try again."
                : $"The DMS Freeze engine cannot be reached: {ex.Message}");
            return ExitCodes.EngineUnavailable;
        }
        catch (FreezeNotElevatedException)
        {
            _io.Error.WriteLine("This command must run from an elevated prompt. Open a terminal with 'Run as administrator' and try again.");
            return ExitCodes.NotElevated;
        }
        catch (FreezeTimeoutException ex)
        {
            _io.Error.WriteLine($"{ex.Message} A change may still have been applied: check it with 'dmsfreeze status'.");
            return ExitCodes.Timeout;
        }
        catch (FreezeProtocolException ex)
        {
            _io.Error.WriteLine($"The engine's answer could not be understood: {ex.Message} (is the console the same version as the service?)");
            return ExitCodes.Protocol;
        }
        catch (FreezeApiException ex)
        {
            _io.Error.WriteLine($"Refused by the engine ({ex.Code}): {ex.Message}");
            return ExitCodes.Refused;
        }
        catch (FreezeClientException ex)
        {
            _io.Error.WriteLine($"Failed ({ex.Code}): {ex.Message}");
            return ExitCodes.Refused;
        }
        catch (OperationCanceledException)
        {
            _io.Error.WriteLine("Cancelled.");
            return 130;
        }
        catch (Exception ex)
        {
            _io.Error.WriteLine($"Unexpected error: {ex.GetType().Name}: {ex.Message}");
            return ExitCodes.Unexpected;
        }
    }

    private async Task<int> DispatchAsync(string[] args, CancellationToken cancellationToken)
    {
        if (args.Length == 0)
        {
            _io.Error.Write(Usage.For(null));
            return ExitCodes.Usage;
        }

        string command = args[0].ToLowerInvariant();
        string[] rest = args[1..];

        switch (command)
        {
            case "help" or "--help" or "-h" or "/?":
                _io.Out.Write(Usage.For(rest.Length > 0 ? rest[0] : null));
                return ExitCodes.Success;

            case "version" or "--version" or "-v":
                _io.Out.WriteLine($"dmsfreeze {Version}");
                return ExitCodes.Success;

            case "status":
                return await StatusAsync(rest, cancellationToken).ConfigureAwait(false);

            case "hello":
                return await HelloAsync(rest, cancellationToken).ConfigureAwait(false);

            case "freeze":
                return await SetModeAsync("freeze", RequestedMode.Frozen, rest, applyNow: true, cancellationToken).ConfigureAwait(false);

            case "thaw":
                return await SetModeAsync("thaw", RequestedMode.Thawed, rest, applyNow: true, cancellationToken).ConfigureAwait(false);

            case "freeze-next":
                return await SetModeAsync("freeze-next", RequestedMode.Frozen, rest, applyNow: false, cancellationToken).ConfigureAwait(false);

            case "thaw-next":
                return await SetModeAsync("thaw-next", RequestedMode.Thawed, rest, applyNow: false, cancellationToken).ConfigureAwait(false);

            case "thaw-restarts":
                return await ThawRestartsAsync(rest, cancellationToken).ConfigureAwait(false);

            case "maintenance":
                return await MaintenanceAsync(rest, cancellationToken).ConfigureAwait(false);

            case "restart":
                return await RestartAsync(rest, cancellationToken).ConfigureAwait(false);

            case "diagnostics":
                return await DiagnosticsAsync(rest, cancellationToken).ConfigureAwait(false);

            case "events":
                return await EventsAsync(rest, cancellationToken).ConfigureAwait(false);

            case "recovery":
                return await RecoveryAsync(rest, cancellationToken).ConfigureAwait(false);

            case "password":
                return await PasswordAsync(rest, cancellationToken).ConfigureAwait(false);

            case "vhdx":
                return await VhdxAsync(rest, cancellationToken).ConfigureAwait(false);

            default:
                throw new UsageException($"Unknown command '{args[0]}'.");
        }
    }

    // ----- helpers shared by the commands ----------------------------------------------------------------------------

    private static IReadOnlySet<string> Names(params string[] names) => new HashSet<string>(names, StringComparer.Ordinal);

    private static readonly string[] AuthFlags = ["password-stdin"];
    private static readonly string[] AuthOptions = ["recovery-token"];
    private static readonly string[] RestartOptions = ["restart", "delay", "message"];

    private FreezeClientOptions BaseOptions(string? password = null, string? recoveryToken = null) => new()
    {
        ConnectTimeout = TimeSpan.FromSeconds(3),
        Password = password,
        RecoveryToken = recoveryToken,
    };

    /// <summary>A client without credentials, for read-only commands.</summary>
    private IFreezeEngineClient ReadOnlyClient() => _clientFactory(BaseOptions());

    /// <summary>
    /// A client for a state changing command. When a local console password is configured it is read from standard input
    /// (<c>--password-stdin</c>) or prompted for; a console session token (<c>--recovery-token</c>) replaces it.
    /// </summary>
    private async Task<IFreezeEngineClient> PrivilegedClientAsync(ParsedArgs args, string topic, CancellationToken cancellationToken)
    {
        string? token = args.Option("recovery-token");
        if (!string.IsNullOrWhiteSpace(token))
        {
            return _clientFactory(BaseOptions(recoveryToken: token.Trim()));
        }

        if (args.Flag("password-stdin"))
        {
            string? line = _io.ReadLine();
            if (string.IsNullOrEmpty(line))
            {
                throw new UsageException("--password-stdin was given but standard input had no password line.", topic);
            }

            return _clientFactory(BaseOptions(password: line));
        }

        // Learn whether a password is needed at all, so nobody is prompted for nothing.
        HelloResult hello = await ReadOnlyClient().HelloAsync(cancellationToken).ConfigureAwait(false);
        if (!hello.PasswordConfigured)
        {
            return _clientFactory(BaseOptions());
        }

        if (_io.IsInputRedirected)
        {
            throw new UsageException("A local console password is configured. Run this command interactively, or pass the password with --password-stdin, or use --recovery-token.", topic);
        }

        string? password = _io.ReadSecret("Local console password: ");
        if (string.IsNullOrEmpty(password))
        {
            throw new UsageException("No password was entered.", topic);
        }

        return _clientFactory(BaseOptions(password: password));
    }

    private static RestartRequest ParseRestart(ParsedArgs args, RestartWhen defaultWhen, string topic)
    {
        RestartWhen when = args.Option("restart") switch
        {
            null => defaultWhen,
            "now" => RestartWhen.Now,
            "if-no-users" => RestartWhen.IfNoUsers,
            "none" => RestartWhen.None,
            _ => throw new UsageException("--restart must be now, if-no-users or none.", topic),
        };

        return new RestartRequest
        {
            When = when,
            DelaySeconds = args.Int("delay", 0, 3600, 60, topic),
            Message = args.Option("message"),
        };
    }

    private void WriteJson<T>(T value) => _io.Out.WriteLine(System.Text.Json.JsonSerializer.Serialize(value, FreezeJson.Indented));
}
