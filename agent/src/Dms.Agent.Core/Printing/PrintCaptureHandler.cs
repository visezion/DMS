using System.Text;
using System.Xml;
using Dms.Agent.Core.Jobs;
using Dms.Agent.Core.Protection;
using Dms.Agent.Core.Protocol;

namespace Dms.Agent.Core.Printing;

/// <summary>
/// <c>print_capture</c> (read only): the features and options a printer offers, its current settings and its PrintTicket, so the dashboard can
/// offer exactly what that printer supports (docs/strategy/PRINTING.md, "Agent job print_capture"). Nothing on the PC changes.
/// </summary>
public sealed class PrintCaptureHandler(IPrintPlatform platform) : ISignedCommandJobHandler
{
    public const string Type = "print_capture";

    public string JobType => Type;

    public Task<(string Status, int ExitCode, object? Result)> ExecuteAsync(CommandEnvelopeDto envelope, CancellationToken cancellationToken) =>
        Task.FromResult<(string, int, object?)>(("failed", 1, new Dictionary<string, object?>
        {
            ["error_code"] = "unsigned",
            ["message"] = "print_capture can only run from a signed command.",
        }));

    public async Task<(string Status, int ExitCode, object? Result)> ExecuteSignedAsync(SignedCommandDto command, CancellationToken cancellationToken)
    {
        string name;
        try
        {
            PayloadReader payload = PayloadReader.From(command.Envelope);
            name = payload.RequireString("printer_name");
            if (!PrintRules.IsLocalName(name))
            {
                throw new PayloadException("Invalid 'printer_name'.");
            }
        }
        catch (PayloadException ex)
        {
            return Failed("invalid_payload", ex.Message);
        }

        try
        {
            IReadOnlyList<PlatformPrinter> printers = await platform.ListPrintersAsync(cancellationToken).ConfigureAwait(false);
            PlatformPrinter? printer = printers.FirstOrDefault(p => string.Equals(p.Name, name, StringComparison.OrdinalIgnoreCase));
            if (printer is null)
            {
                return Failed("printer_not_found", "This PC has no printer with that name (printers a person added only for themselves are not visible to the agent).");
            }

            PrintConfiguration config = await platform.GetPrintConfigurationAsync(printer.Name, cancellationToken).ConfigureAwait(false);
            return ("success", 0, Describe(printer, config));
        }
        catch (XmlException ex)
        {
            return Failed("invalid_capabilities", "Windows returned print capabilities that could not be read: " + Trim(ex.Message));
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            return Failed("platform_failed", Trim(ex.Message));
        }
    }

    /// <summary>The capture result, bounded as the contract says.</summary>
    public static Dictionary<string, object?> Describe(PlatformPrinter printer, PrintConfiguration config)
    {
        bool fits = Encoding.UTF8.GetByteCount(config.TicketXml) <= PrintSettingsRules.MaxTicketBytes;
        Dictionary<string, object?> current;
        try
        {
            current = PrintTicketBuilder.Decode(config.TicketXml);
        }
        catch (XmlException)
        {
            current = [];
        }

        return new Dictionary<string, object?>
        {
            ["printer_name"] = printer.Name,
            ["driver"] = printer.Driver.Length <= PrintTicketBuilder.MaxText ? printer.Driver : printer.Driver[..PrintTicketBuilder.MaxText],
            ["features"] = PrintTicketBuilder.DescribeCapabilities(config.CapabilitiesXml),
            ["current"] = current,
            ["print_ticket"] = fits ? config.TicketXml : string.Empty,
            ["print_ticket_truncated"] = !fits,
        };
    }

    private static (string, int, object?) Failed(string code, string message) =>
        ("failed", 1, new Dictionary<string, object?> { ["error_code"] = code, ["message"] = message });

    private static string Trim(string message) => message.Length <= 500 ? message : message[..500];
}
