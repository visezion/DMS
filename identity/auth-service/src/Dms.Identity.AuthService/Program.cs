using System.Net;
using System.Reflection;
using System.Security.Authentication;
using System.Security.Cryptography.X509Certificates;
using Dms.Identity.AuthService;
using Dms.Identity.AuthService.Backend;
using Dms.Identity.AuthService.Config;
using Dms.Identity.AuthService.Directory;
using Dms.Identity.AuthService.Logon;
using Dms.Identity.AuthService.Security;
using Microsoft.AspNetCore.Server.Kestrel.Https;

// DMS Authentication Service. Runs next to the DMS backend on the DMS server host (systemd unit, Windows service, or `dotnet run` in a lab).
// It is configured by the backend over loopback only; this file only wires things together.

var builder = WebApplication.CreateBuilder(args);
builder.Host.UseSystemd();
builder.Host.UseWindowsService();

var options = builder.Configuration.GetSection(AuthServiceOptions.SectionName).Get<AuthServiceOptions>() ?? new AuthServiceOptions();
try
{
    OptionsValidator.ThrowIfInvalid(options);
}
catch (ConfigurationException ex)
{
    // Clear, complete, and free of secrets; then stop so the supervisor shows the failure.
    Console.Error.WriteLine(ex.Message);
    return 78; // EX_CONFIG
}

string version = typeof(Program).Assembly.GetCustomAttribute<AssemblyInformationalVersionAttribute>()?.InformationalVersion ?? "0.0.0";
var listen = new Uri(options.Server.Listen);
X509Certificate2 serverCertificate = ServerCertificateLoader.Load(options.Server);

builder.WebHost.ConfigureKestrel(kestrel =>
{
    kestrel.AddServerHeader = false;
    kestrel.Limits.MaxRequestBodySize = options.Server.MaxRequestBodyBytes;
    var address = listen.Host is "0.0.0.0" or "*" or "+" ? IPAddress.Any : listen.Host == "[::]" ? IPAddress.IPv6Any : IPAddress.Parse(listen.Host);
    kestrel.Listen(address, listen.Port, listenOptions => listenOptions.UseHttps(https =>
    {
        https.ServerCertificate = serverCertificate;
        https.SslProtocols = SslProtocols.Tls12 | SslProtocols.Tls13;
        // The certificate is optional at the TLS layer so /v1/health stays reachable; /v1/logon/verify enforces it itself.
        // Kestrel's own validation would use the machine trust store, so it is bypassed in favour of DeviceCertificateValidator.
        https.ClientCertificateMode = ClientCertificateMode.AllowCertificate;
        https.ClientCertificateValidation = (_, _, _) => true;
    }));
});

// The service's own key pair for sealed secret delivery. If it cannot be created (permissions), the service still starts and uses the
// older unsealed exchange, which a backend with legacy delivery switched off will refuse; the reason is written to the console.
ServiceKeyStore? keyStore = null;
try
{
    keyStore = new ServiceKeyStore(string.IsNullOrWhiteSpace(options.Backend.KeyFile) ? ServiceKeyStore.DefaultPath() : options.Backend.KeyFile);
}
catch (Exception ex) when (ex is IOException or UnauthorizedAccessException or System.Security.Cryptography.CryptographicException)
{
    Console.Error.WriteLine("The service key could not be created or read (" + ex.GetType().Name + "); sealed secret delivery is unavailable. Check the permissions of Backend:KeyFile.");
}

builder.Services.AddSingleton(options);
// The backend workers (ConfigPoller, EventShipper, HealthReporter) take the Backend section directly; without this the host failed to start.
builder.Services.AddSingleton(options.Backend);
builder.Services.AddSingleton<SettingsProvider>();
builder.Services.AddSingleton<ISettingsProvider>(sp => sp.GetRequiredService<SettingsProvider>());
builder.Services.AddSingleton<IDirectoryConnectionFactory, LdapDirectoryConnectionFactory>();
builder.Services.AddSingleton<OpenLdapDirectory>();
builder.Services.AddSingleton<IOpenLdapDirectory>(sp => sp.GetRequiredService<OpenLdapDirectory>());
builder.Services.AddSingleton<SambaDirectory>();
builder.Services.AddSingleton<ISambaDirectory>(sp => sp.GetRequiredService<SambaDirectory>());
builder.Services.AddSingleton<RateLimiter>();
builder.Services.AddSingleton(new EventQueue(options.Backend.EventQueueCapacity));
builder.Services.AddSingleton<IEventSink>(sp => sp.GetRequiredService<EventQueue>());
builder.Services.AddSingleton<IServiceTokenProvider>(new FileServiceTokenProvider(options.Backend.TokenFile));
builder.Services.AddSingleton<IBackendApi>(sp => new BackendClient(
    BackendClient.CreateHttpClient(options.Backend), sp.GetRequiredService<IServiceTokenProvider>(), sp.GetRequiredService<ILogger<BackendClient>>(),
    keyStore, options.Backend.RequireSealed));
builder.Services.AddSingleton<DeviceCertificateValidator>();
builder.Services.AddSingleton<LogonVerifier>();
builder.Services.AddSingleton<LogonGateway>();
builder.Services.AddSingleton<EventShipper>();
builder.Services.AddSingleton<ConfigPoller>();
builder.Services.AddSingleton(sp => new HealthReporter(
    sp.GetRequiredService<IOpenLdapDirectory>(), sp.GetRequiredService<ISambaDirectory>(), sp.GetRequiredService<ISettingsProvider>(),
    sp.GetRequiredService<IBackendApi>(), options.Backend, version, sp.GetRequiredService<ILogger<HealthReporter>>()));
builder.Services.AddHostedService<BackendWorkerHost>();
builder.Services.AddSingleton(StuckCallTracker.Shared);
builder.Services.AddHostedService<DirectoryWatchdog>();

var app = builder.Build();
if (keyStore is not null)
{
    // The administrator compares this value with the fingerprint in the dashboard (Windows sign-in service, Sealed secret delivery).
    app.Logger.LogInformation("Sealed delivery key {KeyId}", keyStore.Current.KeyId);
}

app.MapPost("/v1/logon/verify", async (HttpContext http, LogonGateway gateway, ILogger<LogonGateway> log, CancellationToken ct) =>
{
    VerifyRequest? body;
    try
    {
        body = await http.Request.ReadFromJsonAsync<VerifyRequest>(ct);
    }
    catch (Exception ex) when (ex is System.Text.Json.JsonException or BadHttpRequestException or InvalidOperationException)
    {
        body = null;
    }

    var certificate = await http.Connection.GetClientCertificateAsync(ct);
    var result = await gateway.HandleVerifyAsync(certificate, body, ct);
    // One line per request, with no user name or password: rejected requests (401/400/403) leave no other trace.
    log.LogInformation("verify from {Remote}: http {Status} {Outcome} (client certificate {Cert})",
        http.Connection.RemoteIpAddress, result.HttpStatus, result.Response?.Status ?? result.Error, certificate is null ? "absent" : "present");
    http.Response.Headers.CacheControl = "no-store";
    if (result.Response is { RetryAfterSeconds: { } retry })
    {
        http.Response.Headers.RetryAfter = retry.ToString();
    }

    return result.Response is not null
        ? Results.Json(result.Response)
        : Results.Json(new { error = result.Error }, statusCode: result.HttpStatus);
});

app.MapGet("/v1/health", (HealthReporter health, ISettingsProvider settings) =>
{
    var report = health.Latest;
    bool ok = report.Configured && report.Ldap.All(h => h.Ok) && report.Dcs.Where(d => string.Equals(d.Host, settings.Current.Samba.WriteDc, StringComparison.OrdinalIgnoreCase)).All(d => d.Ok);
    return Results.Json(new
    {
        status = !report.Configured ? "unconfigured" : ok ? "ok" : "degraded",
        ldap = report.Ldap.Select(h => new { host = h.Host, ok = h.Ok, ms = h.Ms }),
        dcs = report.Dcs.Select(d => new { host = d.Host, ok = d.Ok, ms = d.Ms, replication_ok = d.ReplicationOk }),
        version = report.Version,
    });
});

app.Run();
return 0;

/// <summary>Entry point marker for tests.</summary>
public partial class Program;
