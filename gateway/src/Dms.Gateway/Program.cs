using Dms.Gateway;

WebApplication app = GatewayHost.Build(args).Build();
GatewayHost.MapEndpoints(app);
app.Run();

public partial class Program;

public static class GatewayHost
{
    public static WebApplicationBuilder Build(string[] args)
    {
        WebApplicationBuilder builder = WebApplication.CreateBuilder(args);
        builder.Host.UseWindowsService(o => o.ServiceName = "DmsGateway");
        builder.Host.UseSystemd();

        // Resolved lazily so that configuration added after this point (tests, hosting overrides) is honoured.
        builder.Services.AddSingleton(sp => sp.GetRequiredService<IConfiguration>().GetSection(GatewayOptions.Section).Get<GatewayOptions>() ?? new GatewayOptions());
        builder.Services.AddSingleton(sp => new UpstreamHealth(TimeSpan.FromSeconds(Math.Max(1, sp.GetRequiredService<GatewayOptions>().Upstream.OfflineCooldownSeconds))));
        builder.Services.AddSingleton(sp => new UpstreamClient(sp.GetRequiredService<GatewayOptions>(), sp.GetRequiredService<UpstreamHealth>(), sp.GetService<HttpMessageHandler>()));
        builder.Services.AddSingleton(sp => new RelayStore(Path.Combine(sp.GetRequiredService<GatewayOptions>().StoragePath, "relay.db")));
        builder.Services.AddSingleton(sp =>
        {
            GatewayOptions o = sp.GetRequiredService<GatewayOptions>();
            return new ContentCache(Path.Combine(o.StoragePath, "content"), o.Cache.MaxBytes, o.Cache.MaxObjectBytes);
        });
        builder.Services.AddSingleton(sp =>
        {
            GatewayOptions o = sp.GetRequiredService<GatewayOptions>();
            return new RelayIdentity(Path.Combine(o.StoragePath, "relay-key.b64"), o.Identity.RelayId);
        });
        builder.Services.AddSingleton<RelayRegistrar>();
        builder.Services.AddSingleton<RelayHandler>();
        builder.Services.AddSingleton<QueueDrainer>();
        builder.Services.AddSingleton<RelayHeartbeatService>();
        builder.Services.AddHostedService<QueueForwarderService>();
        builder.Services.AddHostedService(sp => sp.GetRequiredService<RelayHeartbeatService>());

        builder.WebHost.ConfigureKestrel(k =>
        {
            k.Limits.MaxRequestBodySize = 256L * 1024 * 1024; // the real limit (Gateway:Queue:MaxBodyBytes) is enforced while the body is read
            k.AddServerHeader = false;
        });

        return builder;
    }

    public static void MapEndpoints(WebApplication app)
    {
        app.MapGet("/_relay/healthz", () => Results.Text("ok"));
        app.MapGet("/_relay/status", (HttpContext ctx, RelayHeartbeatService status, RelayStore store) =>
        {
            // Operator diagnostics: this computer only.
            if (ctx.Connection.RemoteIpAddress is { } ip && !System.Net.IPAddress.IsLoopback(ip))
            {
                return Results.StatusCode(StatusCodes.Status403Forbidden);
            }

            return Results.Json(new { status = status.BuildStatus(), recent = store.Recent(50).Select(r => new { r.Seq, r.DeviceId, r.Method, r.Path, r.State, r.Status, r.Detail }) });
        });

        // Everything else is the device-facing API of the DMS server, relayed.
        app.Map("/{**path}", (HttpContext ctx, RelayHandler handler) => handler.HandleAsync(ctx));
    }
}
