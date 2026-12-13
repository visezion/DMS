namespace Dms.Agent.Core.Printing;

/// <summary>A printer as Windows lists it (<c>Get-Printer</c>). <see cref="Kind"/> is ipp, smb, tcpip, local or other.</summary>
public sealed record PlatformPrinter(string Name, string Driver, string Port, bool Shared, string Status, string Kind);

/// <summary>The outcome of one platform call. <see cref="Message"/> never carries secrets (the printing module has none).</summary>
public sealed record PlatformResult(bool Ok, string Message = "")
{
    public static PlatformResult Success { get; } = new(true);

    public static PlatformResult Fail(string message) => new(false, message);
}

/// <summary>
/// Everything the printing module does to the machine, behind one interface so the reconciler is tested with a fake. The real
/// implementation is <see cref="SystemPrintPlatform"/>. Nothing here writes a Point and Print setting.
/// </summary>
public interface IPrintPlatform
{
    /// <summary>Printers Windows has now (local queues and the connections of signed-in users that the spooler lists).</summary>
    Task<IReadOnlyList<PlatformPrinter>> ListPrintersAsync(CancellationToken ct);

    /// <summary>Per-machine printer connections (<c>printui /ge</c>), as <c>\\host\queue</c>.</summary>
    Task<IReadOnlyList<string>> ListMachineConnectionsAsync(CancellationToken ct);

    /// <summary><c>printui /ga</c>: a per-machine connection that appears at the next user logon.</summary>
    Task<PlatformResult> AddMachineConnectionAsync(string host, string queue, CancellationToken ct);

    /// <summary><c>printui /gd</c>: removes a per-machine connection (gone at the next logon).</summary>
    Task<PlatformResult> RemoveMachineConnectionAsync(string host, string queue, CancellationToken ct);

    Task<PlatformResult> AddIppPrinterAsync(string name, string ippUrl, CancellationToken ct);

    /// <summary>Adds the TCP/IP port <paramref name="portName"/> and the printer on it with an installed driver.</summary>
    Task<PlatformResult> AddTcpPrinterAsync(string name, string portName, string host, int port, string protocol, string lprQueue, string driver, CancellationToken ct);

    /// <summary>Removes a local printer and, when it is a DMS port nobody else uses, the port.</summary>
    Task<PlatformResult> RemoveLocalPrinterAsync(string name, string? dmsPortName, CancellationToken ct);

    Task<bool> DriverPresentAsync(string driver, CancellationToken ct);

    /// <summary><c>Get-PrintConfiguration</c>: the printer's PrintCapabilities and current PrintTicket (XML). Read only.</summary>
    Task<PrintConfiguration> GetPrintConfigurationAsync(string localName, CancellationToken ct);

    /// <summary><c>Set-PrintConfiguration -PrintTicketXml</c>; the result carries the ticket Windows kept (read back).</summary>
    Task<PrintTicketWrite> SetPrintTicketAsync(string name, string ticketXml, CancellationToken ct);

    /// <summary>Registers (or replaces) the at-logon task <c>\DMS\Default printer</c> for BUILTIN\Users; <paramref name="start"/> also runs it now.</summary>
    Task<PlatformResult> RegisterDefaultPrinterTaskAsync(bool start, CancellationToken ct);

    Task<PlatformResult> RemoveDefaultPrinterTaskAsync(CancellationToken ct);

    Task<bool> DefaultPrinterTaskPresentAsync(CancellationToken ct);
}

/// <summary>What <c>Get-PrintConfiguration</c> returned for one printer.</summary>
public sealed record PrintConfiguration(string CapabilitiesXml, string TicketXml);

/// <summary>The outcome of <c>Set-PrintConfiguration</c> and the ticket read back afterwards (empty when it could not be read).</summary>
public sealed record PrintTicketWrite(bool Ok, string Message, string TicketAfter);

/// <summary>The Point and Print / RPC settings (read only). A <c>null</c> value is "not configured".</summary>
public sealed record PointAndPrintSettings(
    int? RestrictDriverInstallationToAdministrators,
    int? NoWarningNoElevationOnInstall,
    int? UpdatePromptSettings,
    int? RpcUseNamedPipeProtocol,
    int? RpcAuthnLevelPrivacyEnabled)
{
    /// <summary>Contract: any value that weakens Point and Print (the same set the backend guard refuses).</summary>
    public bool IsWeak =>
        NoWarningNoElevationOnInstall is { } a && a != 0
        || UpdatePromptSettings is { } b && b != 0
        || RestrictDriverInstallationToAdministrators is 0
        || RpcUseNamedPipeProtocol is { } c && c != 0
        || RpcAuthnLevelPrivacyEnabled is 0;
}

public interface IPointAndPrintReader
{
    PointAndPrintSettings Read();
}

/// <summary>Whether Windows protected print mode is on (it blocks third-party drivers: smb and tcpip are then refused).</summary>
public interface IWppState
{
    bool IsEnabled();
}
