using Dms.Identity.AuthService.Backend;
using Dms.Identity.AuthService.Config;
using Dms.Identity.AuthService.Security;

namespace Dms.Identity.AuthService;

/// <summary>Runs the loopback workers (settings poll, event shipping, health) for the lifetime of the host. A failure in one never stops the others or the logon endpoint.</summary>
public sealed class BackendWorkerHost(ConfigPoller poller, EventShipper shipper, HealthReporter health, ILogger<BackendWorkerHost> log) : BackgroundService
{
    protected override Task ExecuteAsync(CancellationToken stoppingToken)
    {
        log.LogInformation("DMS Authentication Service started; waiting for settings from the backend.");
        return Task.WhenAll(Guard(poller.RunAsync, stoppingToken), Guard(shipper.RunAsync, stoppingToken), Guard(health.RunAsync, stoppingToken));
    }

    private async Task Guard(Func<CancellationToken, Task> worker, CancellationToken ct)
    {
        while (!ct.IsCancellationRequested)
        {
            try
            {
                await worker(ct);
                return;
            }
            catch (OperationCanceledException)
            {
                return;
            }
            catch (Exception ex)
            {
                log.LogError(ex, "A background worker failed; restarting it in 5 seconds.");
                await Task.Delay(TimeSpan.FromSeconds(5), CancellationToken.None);
            }
        }
    }
}

/// <summary>Loads the PEM server certificate (the DMS internal-CA certificate that DMS writes under <c>storage/app/pki/deploy</c>).</summary>
public static class ServerCertificateLoader
{
    public static System.Security.Cryptography.X509Certificates.X509Certificate2 Load(ServerOptions o)
    {
        var pem = string.IsNullOrEmpty(o.TlsKeyPassword)
            ? System.Security.Cryptography.X509Certificates.X509Certificate2.CreateFromPemFile(o.TlsCertificatePath, o.TlsKeyPath)
            : System.Security.Cryptography.X509Certificates.X509Certificate2.CreateFromEncryptedPemFile(o.TlsCertificatePath, o.TlsKeyPassword, o.TlsKeyPath);

        // On Windows the TLS stack (SChannel) cannot use an ephemeral PEM key directly: round-trip through PFX in memory.
        if (OperatingSystem.IsWindows())
        {
            var pfx = new System.Security.Cryptography.X509Certificates.X509Certificate2(
                pem.Export(System.Security.Cryptography.X509Certificates.X509ContentType.Pfx));
            pem.Dispose();
            return pfx;
        }

        return pem;
    }
}
