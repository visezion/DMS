namespace Dms.Gateway;

/// <summary>Configuration section <c>Gateway</c> (appsettings.json, or environment variables <c>Gateway__Upstream__Url</c> and so on).</summary>
public sealed class GatewayOptions
{
    public const string Section = "Gateway";

    /// <summary><c>relay</c>: store-and-forward, envelope cache, content cache. <c>proxy</c>: pass-through and content cache only (never queues; offline gives 503).</summary>
    public string Mode { get; set; } = "relay";

    public UpstreamOptions Upstream { get; set; } = new();

    /// <summary>Directory for the SQLite database, the content cache and the relay key. Must be on a durable disk.</summary>
    public string StoragePath { get; set; } = "data";

    public QueueOptions Queue { get; set; } = new();

    public CacheOptions Cache { get; set; } = new();

    public IdentityOptions Identity { get; set; } = new();

    /// <summary>Seconds in <c>Retry-After</c> on answers that were produced without the upstream.</summary>
    public int RetryAfterSeconds { get; set; } = 60;

    /// <summary>Turns the queue forwarder and the heartbeat loop off (tests drive them by hand).</summary>
    public bool RunBackgroundServices { get; set; } = true;

    public bool IsRelay => string.Equals(Mode, "relay", StringComparison.OrdinalIgnoreCase);
}

public sealed class UpstreamOptions
{
    /// <summary>Origin of the DMS server (<c>https://dms.school.example</c>). Paths are forwarded unchanged: the device signature covers the path.</summary>
    public string Url { get; set; } = string.Empty;

    public int TimeoutSeconds { get; set; } = 30;

    /// <summary>PEM file with the internal CA that issued the server certificate. When set, only certificates chaining to it are accepted.</summary>
    public string? CaPemPath { get; set; }

    /// <summary>Optional client certificate (PFX) from the internal CA for mutual TLS towards the server.</summary>
    public string? ClientCertPath { get; set; }

    public string? ClientCertPassword { get; set; }

    /// <summary>Lab only: allow plain HTTP to a non-loopback upstream.</summary>
    public bool AllowInsecure { get; set; }

    /// <summary>After a failure the upstream is not tried again for this long (the forwarder probes it in the meantime).</summary>
    public int OfflineCooldownSeconds { get; set; } = 15;

    /// <summary>The API prefix. Offline answers and the queue classification use it.</summary>
    public string ApiPrefix { get; set; } = "/api/v1";
}

public sealed class QueueOptions
{
    public int MaxItems { get; set; } = 50_000;

    /// <summary>The relay cannot verify device signatures (it holds no device keys): this quota stops one noisy or forged source from filling the queue.</summary>
    public int MaxItemsPerDevice { get; set; } = 1000;

    public long MaxBytes { get; set; } = 512L * 1024 * 1024;

    public long MaxBodyBytes { get; set; } = 16L * 1024 * 1024;

    /// <summary>The server's device-request window (<c>nonce_window_seconds</c>, default 300, minimum 60). A request older than this cannot be replayed without the relayed contract.</summary>
    public int ServerWindowSeconds { get; set; } = 300;

    /// <summary>Safety margin: a time-limited item is dropped when it would arrive within this many seconds of the window end.</summary>
    public int WindowMarginSeconds { get; set; } = 30;

    /// <summary>When true the relay sends the relayed headers (see docs) so that a server implementing the contract accepts delayed results.</summary>
    public bool SendRelayedHeaders { get; set; } = true;

    public int ProbeSeconds { get; set; } = 10;

    /// <summary>Rejected and dropped items are kept this long for the operator, then purged.</summary>
    public int DeadLetterRetentionDays { get; set; } = 14;

    /// <summary>Delivered or not, an item older than this is dead (results must not live forever on a lost box).</summary>
    public int MaxItemAgeDays { get; set; } = 30;
}

public sealed class CacheOptions
{
    public long MaxBytes { get; set; } = 20L * 1024 * 1024 * 1024;

    public long MaxObjectBytes { get; set; } = 4L * 1024 * 1024 * 1024;

    /// <summary>Paths (regular expressions, matched against the request path) that are artifact downloads and may be served from the content cache.</summary>
    public List<string> ContentPathPatterns { get; set; } =
    [
        @"^/api/v1/protection/engine-releases/[^/]+/download$",
        @"^/agent/releases/[^/]+/download$",
        @"^/packages/files/[^/]+/download$",
    ];

    /// <summary>Header in which the agent states the SHA-256 it expects (from the signed command). Without it a download is passed through and not cached.</summary>
    public string ExpectedHashHeader { get; set; } = "X-DMS-Expected-Sha256";

    /// <summary>A cache hit skips the server's own authorisation (signed URL, device auth). With this on, the request must at least carry a device id header.</summary>
    public bool RequireDeviceHeaderForHits { get; set; } = true;
}

public sealed class IdentityOptions
{
    /// <summary>Stable name of this relay (shown in the server UI). Defaults to the machine name.</summary>
    public string? RelayId { get; set; }

    /// <summary>One-time enrolment token issued by an administrator on the server. Consumed at first start; may be removed from the config afterwards.</summary>
    public string? EnrolmentToken { get; set; }

    public int HeartbeatSeconds { get; set; } = 60;

    /// <summary>Server paths of the relay contract (see docs/strategy/AGENT_GATEWAY.md, section Server contract).</summary>
    public string EnrolPath { get; set; } = "/api/v1/relay/enroll";

    public string HeartbeatPath { get; set; } = "/api/v1/relay/heartbeat";
}
