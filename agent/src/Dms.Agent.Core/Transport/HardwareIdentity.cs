using System.Management;

namespace Dms.Agent.Core.Transport;

/// <summary>The hardware facts of <c>Win32_ComputerSystem</c> and <c>Win32_BIOS</c>.</summary>
public sealed record HardwareIdentity(string Manufacturer, string Model, string SerialNumber, string BiosVersion, bool DomainJoined, string SmbiosUuid = "", string SystemSku = "")
{
    public static HardwareIdentity Empty { get; } = new(string.Empty, string.Empty, string.Empty, string.Empty, false);
}

public interface IHardwareIdentitySource
{
    HardwareIdentity Read();
}

/// <summary>Reads WMI through System.Management (the same classes the former <c>Get-CimInstance</c> snippet read).</summary>
public sealed class WmiHardwareIdentitySource : IHardwareIdentitySource
{
    public HardwareIdentity Read()
    {
        string manufacturer = string.Empty, model = string.Empty, serial = string.Empty, bios = string.Empty, uuid = string.Empty, sku = string.Empty;
        bool domain = false;
        using (var searcher = new ManagementObjectSearcher("SELECT Manufacturer, Model, PartOfDomain, SystemSKUNumber FROM Win32_ComputerSystem"))
        using (ManagementObjectCollection results = searcher.Get())
        {
            foreach (ManagementBaseObject item in results)
            {
                manufacturer = (item["Manufacturer"] as string)?.Trim() ?? string.Empty;
                model = (item["Model"] as string)?.Trim() ?? string.Empty;
                domain = item["PartOfDomain"] is bool b && b;
                sku = (item["SystemSKUNumber"] as string)?.Trim() ?? string.Empty;
                item.Dispose();
                break;
            }
        }

        using (var searcher = new ManagementObjectSearcher("SELECT SerialNumber, SMBIOSBIOSVersion FROM Win32_BIOS"))
        using (ManagementObjectCollection results = searcher.Get())
        {
            foreach (ManagementBaseObject item in results)
            {
                serial = (item["SerialNumber"] as string)?.Trim() ?? string.Empty;
                bios = (item["SMBIOSBIOSVersion"] as string)?.Trim() ?? string.Empty;
                item.Dispose();
                break;
            }
        }

        // The SMBIOS UUID identifies the machine across a re-image (the rebind token of a DMS re-image is bound to it).
        try
        {
            using var searcher = new ManagementObjectSearcher("SELECT UUID FROM Win32_ComputerSystemProduct");
            using ManagementObjectCollection results = searcher.Get();
            foreach (ManagementBaseObject item in results)
            {
                uuid = (item["UUID"] as string)?.Trim().ToLowerInvariant() ?? string.Empty;
                item.Dispose();
                break;
            }
        }
        catch (ManagementException)
        {
        }

        return new HardwareIdentity(manufacturer, model, serial, bios, domain, uuid, sku);
    }
}
