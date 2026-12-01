using System.Management;

namespace Dms.Agent.Core.Transport;

/// <summary>The hardware facts of <c>Win32_ComputerSystem</c> and <c>Win32_BIOS</c>.</summary>
public sealed record HardwareIdentity(string Manufacturer, string Model, string SerialNumber, string BiosVersion, bool DomainJoined)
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
        string manufacturer = string.Empty, model = string.Empty, serial = string.Empty, bios = string.Empty;
        bool domain = false;
        using (var searcher = new ManagementObjectSearcher("SELECT Manufacturer, Model, PartOfDomain FROM Win32_ComputerSystem"))
        using (ManagementObjectCollection results = searcher.Get())
        {
            foreach (ManagementBaseObject item in results)
            {
                manufacturer = (item["Manufacturer"] as string)?.Trim() ?? string.Empty;
                model = (item["Model"] as string)?.Trim() ?? string.Empty;
                domain = item["PartOfDomain"] is bool b && b;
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

        return new HardwareIdentity(manufacturer, model, serial, bios, domain);
    }
}
