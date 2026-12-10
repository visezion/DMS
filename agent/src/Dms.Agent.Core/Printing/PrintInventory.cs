namespace Dms.Agent.Core.Printing;

/// <summary>The <c>printers</c> inventory section (read only; contract "Inventory section printers").</summary>
public static class PrintInventory
{
    public static async Task<Dictionary<string, object?>> CollectAsync(IPrintPlatform platform, IPointAndPrintReader pointAndPrint, IWppState wpp, PrintLedger ledger, CancellationToken ct)
    {
        IReadOnlyList<PlatformPrinter> printers = await platform.ListPrintersAsync(ct).ConfigureAwait(false);
        IReadOnlyList<string> connections = await platform.ListMachineConnectionsAsync(ct).ConfigureAwait(false);
        IReadOnlyList<LedgerPrinter> owned = ledger.Printers;
        PointAndPrintSettings settings = pointAndPrint.Read();

        bool Managed(PlatformPrinter p) => owned.Any(o => string.Equals(o.LocalName, p.Name, StringComparison.OrdinalIgnoreCase));

        return new Dictionary<string, object?>
        {
            ["printers"] = printers.Take(500).Select(p => new Dictionary<string, object?>
            {
                ["name"] = p.Name,
                ["driver"] = p.Driver,
                ["port"] = p.Port,
                ["kind"] = p.Kind,
                ["dms_managed"] = Managed(p),
                ["shared"] = p.Shared,
                ["status"] = p.Status,
            }).ToList(),
            ["machine_connections"] = connections.Take(500).ToList(),
            ["point_and_print"] = new Dictionary<string, object?>
            {
                ["restrict_driver_installation_to_administrators"] = settings.RestrictDriverInstallationToAdministrators,
                ["no_warning_no_elevation_on_install"] = settings.NoWarningNoElevationOnInstall,
                ["update_prompt_settings"] = settings.UpdatePromptSettings,
                ["rpc_use_named_pipe_protocol"] = settings.RpcUseNamedPipeProtocol,
                ["rpc_authn_level_privacy_enabled"] = settings.RpcAuthnLevelPrivacyEnabled,
            },
            ["weak_point_and_print"] = settings.IsWeak,
            ["wpp_enabled"] = wpp.IsEnabled(),
        };
    }

    /// <summary>The section for the real machine; <c>null</c> (section left out) when the spooler cannot be queried.</summary>
    public static async Task<Dictionary<string, object?>?> CollectDefaultAsync(CancellationToken ct)
    {
        try
        {
            return await CollectAsync(new SystemPrintPlatform(), new SystemPointAndPrintReader(), new SystemWppState(), new PrintLedger(PrintLedger.DefaultDirectory()), ct).ConfigureAwait(false);
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            return null;
        }
    }
}
