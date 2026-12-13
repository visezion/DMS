namespace Dms.Agent.Core.Printing;

public static class PrinterStatuses
{
    public const string Installed = "installed";
    public const string PendingLogon = "pending_logon";
    public const string RefusedWpp = "refused_wpp";
    public const string ConflictExisting = "conflict_existing";
    public const string Failed = "failed";
    public const string Removed = "removed";
    public const string PendingRemovalLogon = "pending_removal_logon";
}

public static class SettingsStatuses
{
    public const string Applied = "applied";
    public const string Unchanged = "unchanged";
    public const string Partial = "partial";
    public const string NotSupported = "not_supported";
    public const string NotInstalled = "not_installed";
    public const string Failed = "failed";
}

/// <summary>How the printer defaults of one printer went (<c>not_supported</c>: settings keys the printer does not offer or Windows did not keep).</summary>
public sealed record SettingsOutcome(string Status, string Message, IReadOnlyList<string> NotSupported)
{
    public Dictionary<string, object?> ToResult() => new() { ["status"] = Status, ["message"] = Message, ["not_supported"] = NotSupported.ToList() };
}

public sealed record PrinterOutcome(string Key, string Name, string Status, string Message, SettingsOutcome? Settings = null)
{
    public Dictionary<string, object?> ToResult()
    {
        var result = new Dictionary<string, object?> { ["key"] = Key, ["name"] = Name, ["status"] = Status, ["message"] = Message };
        if (Settings is not null)
        {
            result["settings"] = Settings.ToResult();
        }

        return result;
    }
}

public sealed record RemovedOutcome(string Name, string Status, string Message);

public sealed record PrintSyncOutcome(string DesiredHash, IReadOnlyList<PrinterOutcome> Printers, IReadOnlyList<RemovedOutcome> Removed, PaperCutOutcome PaperCut, bool Wpp, DefaultPrinterOutcome? DefaultPrinter = null)
{
    /// <summary>The job result object exactly as the printing contract shows it.</summary>
    public Dictionary<string, object?> ToResult() => new()
    {
        ["desired_hash"] = DesiredHash,
        ["printers"] = Printers.Select(p => p.ToResult()).ToList(),
        ["removed"] = Removed.Select(r => new Dictionary<string, object?> { ["name"] = r.Name, ["status"] = r.Status, ["message"] = r.Message }).ToList(),
        ["papercut"] = new Dictionary<string, object?> { ["status"] = PaperCut.Status, ["message"] = PaperCut.Message },
        ["wpp"] = Wpp,
        ["default_printer"] = DefaultPrinter is null ? null : new Dictionary<string, object?> { ["status"] = DefaultPrinter.Status, ["message"] = DefaultPrinter.Message },
    };
}

/// <summary>
/// Brings the PC to the desired printer list: adds what is missing, removes what DMS created earlier and is no longer wanted, and never touches
/// anything that is not in the ledger or no longer matches what DMS created. One run at a time (the job and the boot re-apply share the gate).
/// </summary>
public sealed class PrintReconciler(IPrintPlatform platform, PrintLedger ledger, IWppState wpp, PaperCutClientConfigurator paperCut, DefaultPrinterTask? defaultPrinter = null)
{
    private readonly SemaphoreSlim _gate = new(1, 1);
    private readonly DefaultPrinterTask _defaultPrinter = defaultPrinter ?? new DefaultPrinterTask(platform, ledger, DefaultPrinterTask.DefaultDirectory(), DefaultPrinterTask.SecureDirectory);

    /// <summary>The platform (the capture job reads printer configurations through it).</summary>
    public IPrintPlatform Platform => platform;

    public async Task<PrintSyncOutcome> ReconcileAsync(PrintPayload payload, CancellationToken ct)
    {
        return await ReconcileExclusiveAsync(() => payload, ct).ConfigureAwait(false) ?? throw new InvalidOperationException("no payload");
    }

    /// <summary>
    /// Runs <paramref name="prepare"/> (store or read the desired state) and the reconcile under one gate hold, so a boot re-apply can never
    /// apply an older stored state over a newer print_sync. A null payload from <paramref name="prepare"/> means nothing to apply.
    /// </summary>
    public async Task<PrintSyncOutcome?> ReconcileExclusiveAsync(Func<PrintPayload?> prepare, CancellationToken ct)
    {
        await _gate.WaitAsync(ct).ConfigureAwait(false);
        try
        {
            PrintPayload? payload = prepare();
            if (payload is null)
            {
                return null;
            }

            bool wppOn = wpp.IsEnabled();
            var printers = new List<PrinterOutcome>();
            var removed = new List<RemovedOutcome>();
            if (payload.ManagePrinters)
            {
                // A platform that cannot even list printers fails the whole job (the caller turns the exception into status failed).
                IReadOnlyList<PlatformPrinter> live = await platform.ListPrintersAsync(ct).ConfigureAwait(false);
                IReadOnlyList<string> connections = await platform.ListMachineConnectionsAsync(ct).ConfigureAwait(false);
                var desiredNames = payload.Printers.Select(p => p.Name).ToHashSet(StringComparer.OrdinalIgnoreCase);

                foreach (PrinterSpec spec in payload.Printers)
                {
                    PrinterOutcome outcome = await EnsureAsync(spec, wppOn, live, connections, ct).ConfigureAwait(false);
                    if (spec.HasSettings)
                    {
                        outcome = outcome with { Settings = await ApplySettingsAsync(spec, outcome, ct).ConfigureAwait(false) };
                    }

                    printers.Add(outcome);
                }

                foreach (LedgerPrinter owned in ledger.Printers.Where(p => !desiredNames.Contains(p.Name)).ToList())
                {
                    removed.Add(await RemoveOwnedAsync(owned, live, connections, ct).ConfigureAwait(false));
                }
            }

            PaperCutOutcome pc = paperCut.Apply(payload.PaperCut);
            DefaultPrinterOutcome dp = await _defaultPrinter.ApplyAsync(payload.DefaultPrinter, ct).ConfigureAwait(false);
            return new PrintSyncOutcome(payload.DesiredHash, printers, removed, pc, wppOn, dp);
        }
        finally
        {
            _gate.Release();
        }
    }

    private async Task<PrinterOutcome> EnsureAsync(PrinterSpec spec, bool wppOn, IReadOnlyList<PlatformPrinter> live, IReadOnlyList<string> connections, CancellationToken ct)
    {
        PrinterOutcome Out(string status, string message = "") => new(spec.Key, spec.Name, status, message);

        if (wppOn && spec.Kind != PrinterSpec.Ipp)
        {
            return Out(PrinterStatuses.RefusedWpp, "Windows protected print mode is on: only IPP printers can be added.");
        }

        try
        {
            LedgerPrinter? owned = ledger.Find(spec.Name);
            return spec.Kind == PrinterSpec.Smb
                ? await EnsureSmbAsync(spec, owned, live, connections, Out, ct).ConfigureAwait(false)
                : await EnsureLocalAsync(spec, owned, live, Out, ct).ConfigureAwait(false);
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            return Out(PrinterStatuses.Failed, Trim(ex.Message));
        }
    }

    private async Task<PrinterOutcome> EnsureLocalAsync(PrinterSpec spec, LedgerPrinter? owned, IReadOnlyList<PlatformPrinter> live, Func<string, string, PrinterOutcome> outcome, CancellationToken ct)
    {
        PlatformPrinter? existing = live.FirstOrDefault(p => string.Equals(p.Name, spec.Name, StringComparison.OrdinalIgnoreCase));
        if (existing is not null)
        {
            if (owned is null || owned.Kind == PrinterSpec.Smb || !StillMatches(owned, existing))
            {
                return outcome(PrinterStatuses.ConflictExisting, "A printer with this name exists that DMS did not create or that was changed; it was left alone.");
            }

            if (owned.Signature == spec.Signature)
            {
                return outcome(PrinterStatuses.Installed, string.Empty);
            }

            // The desired connection changed since DMS created it: replace it (it is still exactly what DMS created).
            PlatformResult removedOld = await platform.RemoveLocalPrinterAsync(owned.Name, owned.DmsPort, ct).ConfigureAwait(false);
            if (!removedOld.Ok)
            {
                return outcome(PrinterStatuses.Failed, Trim(removedOld.Message));
            }

            ledger.Remove(owned.Name);
        }
        else if (owned is not null && owned.Kind == PrinterSpec.Smb)
        {
            return outcome(PrinterStatuses.ConflictExisting, "This name was a machine connection of DMS; remove that first.");
        }
        else if (owned is not null && owned.Signature != spec.Signature && owned.DmsPort is not null)
        {
            ledger.Remove(owned.Name); // the user removed the printer; the new definition is added below
        }

        if (spec.Kind == PrinterSpec.TcpIp)
        {
            if (!await platform.DriverPresentAsync(spec.Driver, ct).ConfigureAwait(false))
            {
                return outcome(PrinterStatuses.Failed, "driver not installed");
            }
        }

        PlatformResult added = spec.Kind == PrinterSpec.Ipp
            ? await platform.AddIppPrinterAsync(spec.Name, spec.IppUrl!, ct).ConfigureAwait(false)
            : await platform.AddTcpPrinterAsync(spec.Name, spec.PortName, spec.Host!, spec.Port, spec.Protocol, spec.LprQueue, spec.Driver, ct).ConfigureAwait(false);
        if (!added.Ok)
        {
            return outcome(PrinterStatuses.Failed, Trim(added.Message));
        }

        // Record what Windows now reports, so "still matches" survives normalisation of the port or driver name.
        IReadOnlyList<PlatformPrinter> after = await platform.ListPrintersAsync(ct).ConfigureAwait(false);
        PlatformPrinter? created = after.FirstOrDefault(p => string.Equals(p.Name, spec.Name, StringComparison.OrdinalIgnoreCase));
        if (created is null)
        {
            return outcome(PrinterStatuses.Failed, "The printer is not present after adding it; it was not recorded as installed.");
        }

        ledger.Upsert(new LedgerPrinter
        {
            Name = spec.Name,
            Kind = spec.Kind,
            Signature = spec.Signature,
            Host = spec.Host,
            DmsPort = spec.Kind == PrinterSpec.TcpIp ? spec.PortName : null,
            LivePort = created?.Port,
            LiveDriver = created?.Driver,
        });
        return outcome(PrinterStatuses.Installed, string.Empty);
    }

    private async Task<PrinterOutcome> EnsureSmbAsync(PrinterSpec spec, LedgerPrinter? owned, IReadOnlyList<PlatformPrinter> live, IReadOnlyList<string> connections, Func<string, string, PrinterOutcome> outcome, CancellationToken ct)
    {
        string unc = spec.LocalName;
        bool connected = connections.Contains(unc, StringComparer.OrdinalIgnoreCase);
        bool visible = live.Any(p => string.Equals(p.Name, unc, StringComparison.OrdinalIgnoreCase));

        if (owned is not null && owned.Kind == PrinterSpec.Smb && owned.Signature == spec.Signature)
        {
            if (connected)
            {
                return visible ? outcome(PrinterStatuses.Installed, string.Empty) : outcome(PrinterStatuses.PendingLogon, "The printer appears at the next user logon.");
            }

            // DMS created it, somebody removed it: add it again below.
        }
        else if (connected)
        {
            bool sameConnection = owned is not null && owned.Kind == PrinterSpec.Smb && string.Equals(owned.LocalName, unc, StringComparison.OrdinalIgnoreCase);
            if (!sameConnection)
            {
                return outcome(PrinterStatuses.ConflictExisting, "This machine connection exists and DMS did not create it; it was left alone.");
            }
        }
        else if (owned is not null && owned.Kind != PrinterSpec.Smb && live.Any(p => string.Equals(p.Name, owned.Name, StringComparison.OrdinalIgnoreCase)))
        {
            return outcome(PrinterStatuses.ConflictExisting, "A printer of another kind with this name was created by DMS earlier; remove it first.");
        }

        if (owned is not null && owned.Kind == PrinterSpec.Smb && owned.Signature != spec.Signature
            && connections.Contains(owned.LocalName, StringComparer.OrdinalIgnoreCase))
        {
            // The desired connection changed: take down the old connection that DMS created.
            PlatformResult old = await platform.RemoveMachineConnectionAsync(owned.Host!, owned.Queue!, ct).ConfigureAwait(false);
            if (!old.Ok)
            {
                return outcome(PrinterStatuses.Failed, Trim(old.Message));
            }

            ledger.Remove(owned.Name);
        }

        if (spec.Driver.Length != 0 && !await platform.DriverPresentAsync(spec.Driver, ct).ConfigureAwait(false))
        {
            return outcome(PrinterStatuses.Failed, "driver not installed");
        }

        PlatformResult added = await platform.AddMachineConnectionAsync(spec.Host!, spec.Queue!, ct).ConfigureAwait(false);
        if (!added.Ok)
        {
            return outcome(PrinterStatuses.Failed, Trim(added.Message));
        }

        ledger.Upsert(new LedgerPrinter { Name = spec.Name, Kind = PrinterSpec.Smb, Signature = spec.Signature, Host = spec.Host, Queue = spec.Queue });
        return outcome(PrinterStatuses.PendingLogon, "The printer appears at the next user logon.");
    }

    private async Task<RemovedOutcome> RemoveOwnedAsync(LedgerPrinter owned, IReadOnlyList<PlatformPrinter> live, IReadOnlyList<string> connections, CancellationToken ct)
    {
        try
        {
            if (owned.Kind == PrinterSpec.Smb)
            {
                if (!connections.Contains(owned.LocalName, StringComparer.OrdinalIgnoreCase))
                {
                    ledger.Remove(owned.Name);
                    return new RemovedOutcome(owned.Name, PrinterStatuses.Removed, "The connection was already gone.");
                }

                PlatformResult r = await platform.RemoveMachineConnectionAsync(owned.Host!, owned.Queue!, ct).ConfigureAwait(false);
                if (!r.Ok)
                {
                    return new RemovedOutcome(owned.Name, PrinterStatuses.Failed, Trim(r.Message));
                }

                ledger.Remove(owned.Name);
                return new RemovedOutcome(owned.Name, PrinterStatuses.PendingRemovalLogon, "The printer disappears at the next user logon.");
            }

            PlatformPrinter? existing = live.FirstOrDefault(p => string.Equals(p.Name, owned.Name, StringComparison.OrdinalIgnoreCase));
            if (existing is null)
            {
                ledger.Remove(owned.Name);
                return new RemovedOutcome(owned.Name, PrinterStatuses.Removed, "The printer was already gone.");
            }

            if (!StillMatches(owned, existing))
            {
                ledger.Remove(owned.Name); // no longer ours: forget it, never delete it
                return new RemovedOutcome(owned.Name, PrinterStatuses.Failed, "The printer was changed since DMS created it; it was left alone.");
            }

            PlatformResult removed = await platform.RemoveLocalPrinterAsync(owned.Name, owned.DmsPort, ct).ConfigureAwait(false);
            if (!removed.Ok)
            {
                return new RemovedOutcome(owned.Name, PrinterStatuses.Failed, Trim(removed.Message));
            }

            ledger.Remove(owned.Name);
            return new RemovedOutcome(owned.Name, PrinterStatuses.Removed, string.Empty);
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            return new RemovedOutcome(owned.Name, PrinterStatuses.Failed, Trim(ex.Message));
        }
    }

    /// <summary>
    /// Applies the printer defaults of an installed DMS printer (ipp or tcpip, in the ledger): builds the ticket from the printer's own
    /// capabilities and writes it only when the settings changed since the last write or Windows' ticket no longer matches.
    /// </summary>
    private async Task<SettingsOutcome> ApplySettingsAsync(PrinterSpec spec, PrinterOutcome installed, CancellationToken ct)
    {
        LedgerPrinter? owned = ledger.Find(spec.Name);
        if (installed.Status != PrinterStatuses.Installed || spec.Kind == PrinterSpec.Smb || owned is null || owned.Kind == PrinterSpec.Smb)
        {
            return new SettingsOutcome(SettingsStatuses.NotInstalled, "The printer is not installed; its settings are applied once it is.", []);
        }

        try
        {
            PrintConfiguration config = await platform.GetPrintConfigurationAsync(spec.Name, ct).ConfigureAwait(false);
            PrintTicketBuild build;
            try
            {
                build = PrintTicketBuilder.Build(config.CapabilitiesXml, spec.PrintTicket ?? config.TicketXml, spec.Settings, verifyBaseTicket: spec.PrintTicket is not null);
            }
            catch (System.Xml.XmlException ex)
            {
                return new SettingsOutcome(SettingsStatuses.Failed, Trim("The printer's capabilities or the ticket could not be read: " + ex.Message), []);
            }

            if (build.Wanted.Count == 0 && spec.PrintTicket is null)
            {
                return new SettingsOutcome(SettingsStatuses.NotSupported, "This printer offers none of these settings.", build.NotSupported);
            }

            string hash = PrintSettingsRules.SettingsHash(spec.Settings, spec.PrintTicket);
            var unkeptBefore = new HashSet<string>(owned.SettingsUnkept ?? [], StringComparer.Ordinal);
            IReadOnlyList<string> drift = PrintTicketBuilder.Differences(config.TicketXml, build.Wanted);
            if (owned.SettingsHash == hash && drift.All(unkeptBefore.Contains))
            {
                IReadOnlyList<string> notSupported = build.NotSupported.Concat(build.SettingsOf(unkeptBefore)).Distinct(StringComparer.Ordinal).ToList();
                return new SettingsOutcome(SettingsStatuses.Unchanged, string.Empty, notSupported);
            }

            PrintTicketWrite write = await platform.SetPrintTicketAsync(spec.Name, build.TicketXml, ct).ConfigureAwait(false);
            if (!write.Ok)
            {
                return new SettingsOutcome(SettingsStatuses.Failed, Trim(write.Message), build.NotSupported);
            }

            IReadOnlyList<string> unkept = write.TicketAfter.Length == 0 ? [] : PrintTicketBuilder.Differences(write.TicketAfter, build.Wanted);
            if (build.Wanted.Count > 0 && unkept.Count == build.Wanted.Count)
            {
                return new SettingsOutcome(SettingsStatuses.Failed, "Windows did not keep any of the settings.", build.NotSupported.Concat(build.SettingsOf(unkept)).Distinct(StringComparer.Ordinal).ToList());
            }

            ledger.SetSettingsHash(spec.Name, hash, unkept);
            List<string> missing = build.NotSupported.Concat(build.SettingsOf(unkept)).Distinct(StringComparer.Ordinal).ToList();
            string message = write.TicketAfter.Length == 0 ? "Written; Windows' ticket could not be read back." : missing.Count == 0 ? string.Empty : "This printer does not offer or did not keep: " + string.Join(", ", missing) + ".";
            return new SettingsOutcome(missing.Count == 0 ? SettingsStatuses.Applied : SettingsStatuses.Partial, message, missing);
        }
        catch (Exception ex) when (ex is not OperationCanceledException)
        {
            return new SettingsOutcome(SettingsStatuses.Failed, Trim(ex.Message), []);
        }
    }

    /// <summary>The live printer still has the port and driver Windows reported when DMS created it.</summary>
    private static bool StillMatches(LedgerPrinter owned, PlatformPrinter live) =>
        (owned.LivePort is null || string.Equals(owned.LivePort, live.Port, StringComparison.OrdinalIgnoreCase))
        && (owned.LiveDriver is null || string.Equals(owned.LiveDriver, live.Driver, StringComparison.OrdinalIgnoreCase));

    private static string Trim(string message) => message.Length <= 500 ? message : message[..500];
}
