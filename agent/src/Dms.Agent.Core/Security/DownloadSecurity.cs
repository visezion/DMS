using System.Security.Cryptography;
using System.Security.Cryptography.X509Certificates;
using System.Text;
using Dms.Agent.Core.Runtime;
using Dms.Agent.Core.Transport;

namespace Dms.Agent.Core.Security;

/// <summary>A download that was refused before or after the transfer. <see cref="Exception.Message"/> starts with a stable code.</summary>
public sealed class DownloadRefusedException(string code, string message) : InvalidOperationException($"{code}: {message}")
{
    public string Code { get; } = code;
}

/// <summary>Where artifacts may come from, and what must be known about them before they are used.</summary>
public static class DownloadGuard
{
    /// <summary>Lower-case <c>scheme://host[:port]</c> (default ports dropped), or <c>null</c> when the text is not an absolute http(s) URL.</summary>
    public static string? NormalizeOrigin(string? value)
    {
        if (!Uri.TryCreate(value?.Trim(), UriKind.Absolute, out Uri? uri)
            || (uri.Scheme != Uri.UriSchemeHttps && uri.Scheme != Uri.UriSchemeHttp))
        {
            return null;
        }

        return uri.GetLeftPart(UriPartial.Authority).ToLowerInvariant();
    }

    /// <summary>A SHA-256 of 64 hex digits is mandatory: an empty value no longer skips the check.</summary>
    public static string RequireSha256(string? sha256)
    {
        string value = (sha256 ?? string.Empty).Trim().ToLowerInvariant();
        if (value.Length != 64 || !value.All(Uri.IsHexDigit))
        {
            throw new DownloadRefusedException("E_SHA256_REQUIRED", "A SHA-256 (64 hex digits) is required for every download.");
        }

        return value;
    }

    /// <summary>
    /// The URL must be absolute, carry no credentials, and live on the configured DMS server origin or on an origin that the signed
    /// policy lists. Plain HTTP is only accepted for this computer or, with the lab override, for the DMS server itself.
    /// </summary>
    public static Uri ValidateUrl(string? url, Uri? serverBase, IEnumerable<string> allowedOrigins, bool labOverride)
    {
        if (!Uri.TryCreate(url?.Trim(), UriKind.Absolute, out Uri? uri))
        {
            throw new DownloadRefusedException("E_URL_INVALID", "download_url is missing or not an absolute URL.");
        }

        if (!string.IsNullOrEmpty(uri.UserInfo))
        {
            throw new DownloadRefusedException("E_URL_CREDENTIALS", "download_url must not carry credentials.");
        }

        string origin = uri.GetLeftPart(UriPartial.Authority).ToLowerInvariant();
        string? serverOrigin = serverBase is null ? null : NormalizeOrigin(serverBase.ToString());
        bool isServer = serverOrigin is not null && string.Equals(origin, serverOrigin, StringComparison.Ordinal);
        bool isAllowed = allowedOrigins.Any(o => string.Equals(NormalizeOrigin(o), origin, StringComparison.Ordinal));
        if (!isServer && !isAllowed)
        {
            throw new DownloadRefusedException("E_ORIGIN_NOT_ALLOWED", $"The origin {origin} is neither the configured DMS server nor allowed by the signed policy.");
        }

        if (uri.Scheme == Uri.UriSchemeHttp && !uri.IsLoopback && !(isServer && labOverride))
        {
            throw new DownloadRefusedException("E_INSECURE_URL", "Plain HTTP downloads are refused.");
        }

        return uri;
    }
}

public enum PackageSignatureState
{
    /// <summary>No signature was supplied.</summary>
    Absent,

    /// <summary>The signature verifies against an accepted key.</summary>
    Verified,

    /// <summary>A signature was supplied and does not verify.</summary>
    Invalid,

    /// <summary>
    /// A signature was supplied but this agent holds no key to check it (no root pinned yet, no policy signing key). Treated like
    /// <see cref="Absent"/>: the SHA-256 is still bound by the signed command envelope (lab finding E-lab-3).
    /// </summary>
    Unverifiable,
}

/// <summary>
/// The detached Ed25519 package signature. Signed text: <c>dms.package.v1\n{sha256 lower-case hex}\n{file_name}\n</c>, signature over the UTF-8
/// bytes, base64, delivered as <c>package_signature</c> next to <c>sha256</c> and <c>file_name</c> in the job payload.
/// </summary>
public static class PackageSignature
{
    public static string SigningText(string sha256, string fileName) => $"dms.package.v1\n{sha256.Trim().ToLowerInvariant()}\n{fileName}\n";

    public static PackageSignatureState Verify(string sha256, string fileName, string? signatureBase64, IEnumerable<byte[]> acceptedKeys)
    {
        if (string.IsNullOrWhiteSpace(signatureBase64))
        {
            return PackageSignatureState.Absent;
        }

        List<byte[]> keys = acceptedKeys.ToList();
        if (keys.Count == 0)
        {
            return PackageSignatureState.Unverifiable;
        }

        byte[] message = Encoding.UTF8.GetBytes(SigningText(sha256, fileName));
        return keys.Any(key => KeysetTrustValidator.VerifySignature(key, message, signatureBase64))
            ? PackageSignatureState.Verified
            : PackageSignatureState.Invalid;
    }
}

/// <summary>
/// The security wiring of one running agent: where secrets and trust live, the pinned trust root, the signed policy, the event log and the
/// transport decision. <see cref="ApiClient"/> builds it; the job handlers reach it through <see cref="Current"/>. Tests build their own.
/// </summary>
public sealed class AgentSecurityContext
{
    private static AgentSecurityContext? _current;
    private static readonly object Gate = new();

    public required AgentBootstrapConfiguration Bootstrap { get; init; }

    public required SecurityEventLog Events { get; init; }

    public required AgentPolicyStore Policy { get; init; }

    public required TrustStore Trust { get; init; }

    public required KeysetTrustValidator Validator { get; init; }

    public required SecretFileStore Secrets { get; init; }

    public required TransportDecision Transport { get; init; }

    public string SecurityDirectory => Bootstrap.SecurityDirectory;

    /// <summary>The configured DMS server (the one origin that downloads may always use).</summary>
    public Uri? ServerBase => Uri.TryCreate(Bootstrap.ResolvedApiBaseUrl, UriKind.Absolute, out Uri? uri) ? uri : null;

    public IReadOnlyList<byte[]> RootPublicKeys() => Validator.RootPublicKeys();

    public List<X509Certificate2> PinnedCas() => TrustStore.ParseCertificates(Validator.Bundle.CaCertificatesPem);

    /// <summary>The context of the running agent. Created from the bootstrap configuration when the API client did not register one.</summary>
    public static AgentSecurityContext Current
    {
        get
        {
            lock (Gate)
            {
                return _current ??= Create(AgentBootstrapConfiguration.Load());
            }
        }
        set
        {
            lock (Gate)
            {
                _current = value;
            }
        }
    }

    /// <summary>Production wiring (DPAPI, SYSTEM-only ACLs) unless fakes are passed.</summary>
    public static AgentSecurityContext Create(
        AgentBootstrapConfiguration bootstrap,
        ISecretProtector? protector = null,
        Action<string>? hardenDirectory = null,
        bool useDefaultHardening = true,
        Func<DateTimeOffset>? clock = null)
    {
        Action<string>? harden = hardenDirectory ?? (useDefaultHardening ? Dms.Agent.Core.Protection.DirectoryAcl.RestrictToSystemAndAdministrators : null);
        DateTimeOffset Now() => (clock ?? (() => DateTimeOffset.UtcNow))();
        var events = new SecurityEventLog(Path.Combine(bootstrap.SecurityDirectory, "security-events.json"), clock);
        var trust = new TrustStore(bootstrap.SecurityDirectory, harden);
        TrustBundle? provisioned = TrustStore.ReadProvisioned(
            bootstrap.BaseDirectory, bootstrap.DmsDirectory, Environment.GetEnvironmentVariable, bootstrap.AppSettings);
        bool enrolledBefore = File.Exists(bootstrap.DeviceIdPath)
            || Guid.TryParse(Environment.GetEnvironmentVariable("DMS_DEVICE_ID"), out Guid existing) && existing != Guid.Empty;
        int graceDays = int.TryParse(Environment.GetEnvironmentVariable("DMS_LEGACY_KEYSET_GRACE_DAYS"), out int days) ? Math.Clamp(days, 0, 90) : 30;
        var validator = new KeysetTrustValidator(
            trust,
            provisioned,
            new KeysetTrustOptions { WasEnrolledBefore = enrolledBefore, LegacyGraceDays = graceDays },
            Now,
            events.Record);

        TransportDecision transport = TransportPolicy.Evaluate(
            bootstrap.ResolvedApiBaseUrl,
            bootstrap.ApiBaseUrlSource,
            bootstrap.AllowInsecureHttp,
            validator.Bundle.CaCertificatesPem.Count > 0);
        if (transport.Level == TransportSecurityLevel.HttpLabOverride)
        {
            events.Record("insecure_transport_override", transport.Reason);
        }
        else if (!transport.Allowed)
        {
            events.Record("transport_refused", transport.Reason);
        }

        if (!CommandEnvelopeVerifier.PayloadHashEnforced)
        {
            events.Record("unhashed_payload_override",
                $"LAB OVERRIDE: {CommandEnvelopeVerifier.UnhashedPayloadOptOutVariable}=true, so a command whose payload hash does not match is still accepted (the signature is still checked). Do not use in production.");
        }

        return new AgentSecurityContext
        {
            Bootstrap = bootstrap,
            Events = events,
            Policy = new AgentPolicyStore(Path.Combine(bootstrap.SecurityDirectory, "agent-policy.json")),
            Trust = trust,
            Validator = validator,
            Secrets = new SecretFileStore(protector ?? new DpapiMachineProtector(), harden),
            Transport = transport,
        };
    }
}

/// <summary>Downloads an artifact under the rules of <see cref="DownloadGuard"/>, the policy and the package signature.</summary>
public sealed class ArtifactFetcher
{
    private readonly AgentSecurityContext _context;
    private readonly Func<Uri, bool, HttpMessageHandler> _handlerFactory;
    private readonly TimeSpan _timeout;
    private readonly IReadOnlyList<Uri> _relays;

    /// <param name="context">The security wiring.</param>
    /// <param name="handlerFactory">Creates the HTTP handler for an origin (second argument: it is the DMS server origin). Tests return a fake handler.</param>
    /// <param name="timeout">Total time allowed for one download.</param>
    /// <param name="relayOrigins">
    /// Branch relays that mirror the DMS server's downloads, in order of preference. Default: the configured fallback endpoints. A relay is used only when its
    /// origin is also listed in the signed policy (<c>download_origins</c>); the SHA-256 (and the package signature) is verified exactly as for the server, and a
    /// failing or lying relay falls back to the next relay and finally to the DMS server itself.
    /// </param>
    public ArtifactFetcher(AgentSecurityContext context, Func<Uri, bool, HttpMessageHandler>? handlerFactory = null, TimeSpan? timeout = null, IReadOnlyList<Uri>? relayOrigins = null)
    {
        _context = context;
        _handlerFactory = handlerFactory ?? DefaultHandler;
        _timeout = timeout ?? TimeSpan.FromMinutes(120);
        _relays = relayOrigins ?? ReadConfiguredRelays(context);
    }

    private static IReadOnlyList<Uri> ReadConfiguredRelays(AgentSecurityContext context)
    {
        if (context.ServerBase is not { } server)
        {
            return [];
        }

        IReadOnlyList<string> raw = EndpointListReader.ReadRaw(
            Environment.GetEnvironmentVariable, Path.Combine(context.Bootstrap.DmsDirectory, "api-fallback-urls.txt"), context.Bootstrap.AppSettings);
        return raw.Count == 0 ? [] : EndpointListReader.Filter(raw, server, context.Bootstrap.AllowInsecureHttp, caPinned: true);
    }

    public sealed record Result(string Path, string Sha256, PackageSignatureState Signature);

    /// <param name="agentUpdate">An agent update: only the pinned root verifies its signature, never a policy key.</param>
    public async Task<Result> DownloadAsync(
        string? url,
        string destinationPath,
        string? expectedSha256,
        string fileName,
        string? packageSignature,
        bool agentUpdate,
        CancellationToken cancellationToken)
    {
        AgentPolicy policy = _context.Policy.Current;
        try
        {
            string sha256 = DownloadGuard.RequireSha256(expectedSha256);
            Uri uri = DownloadGuard.ValidateUrl(url, _context.ServerBase, policy.DownloadOrigins, _context.Bootstrap.AllowInsecureHttp);

            string? directory = Path.GetDirectoryName(destinationPath);
            if (!string.IsNullOrEmpty(directory))
            {
                Directory.CreateDirectory(directory);
            }

            string actual = await TryRelaysAsync(uri, destinationPath, sha256, policy, cancellationToken)
                ?? await TransferAsync(uri, destinationPath, policy, cancellationToken);
            if (!string.Equals(actual, sha256, StringComparison.Ordinal))
            {
                File.Delete(destinationPath);
                throw new DownloadRefusedException("E_SHA256_MISMATCH", $"sha256 mismatch expected={sha256} actual={actual}");
            }

            IEnumerable<byte[]> keys = _context.RootPublicKeys();
            if (!agentUpdate)
            {
                keys = keys.Concat(policy.PackageSigningKeys
                    .Select(k => TryDecode(k.PublicKeyBase64))
                    .Where(k => k is { Length: 32 })
                    .Select(k => k!));
            }

            PackageSignatureState state = PackageSignature.Verify(actual, fileName, packageSignature, keys);
            bool unchecked_ = state is PackageSignatureState.Absent or PackageSignatureState.Unverifiable;
            if (state == PackageSignatureState.Invalid || (unchecked_ && policy.RequirePackageSignature))
            {
                File.Delete(destinationPath);
                throw new DownloadRefusedException(
                    state == PackageSignatureState.Invalid ? "E_PACKAGE_SIGNATURE_INVALID" : "E_PACKAGE_SIGNATURE_REQUIRED",
                    state == PackageSignatureState.Invalid ? "The package signature does not verify." : "The signed policy requires a package signature that this agent can verify.");
            }

            return new Result(destinationPath, actual, state);
        }
        catch (DownloadRefusedException ex)
        {
            _context.Events.Record("download_refused", $"{ex.Code} {Truncate(url)}");
            throw;
        }
    }

    /// <summary>
    /// For callers that verify the hash themselves right after the download (the protection engine and native image installs, which have
    /// their own mandatory-hash checks and error codes): the URL rules (DMS origin or policy origin, HTTPS) apply, the hash is measured and returned.
    /// </summary>
    /// <param name="expectedSha256">When given, relays may serve the download (and a relay that serves other bytes is skipped); without it only the DMS server is used.</param>
    public async Task<Result> DownloadMeasuredAsync(string? url, string destinationPath, CancellationToken cancellationToken, string? expectedSha256 = null)
    {
        AgentPolicy policy = _context.Policy.Current;
        try
        {
            Uri uri = DownloadGuard.ValidateUrl(url, _context.ServerBase, policy.DownloadOrigins, _context.Bootstrap.AllowInsecureHttp);
            string? directory = Path.GetDirectoryName(destinationPath);
            if (!string.IsNullOrEmpty(directory))
            {
                Directory.CreateDirectory(directory);
            }

            string? relayHash = expectedSha256 is not null && expectedSha256.Trim().Length == 64 && expectedSha256.Trim().All(Uri.IsHexDigit)
                ? expectedSha256.Trim().ToLowerInvariant()
                : null;
            string actual = (relayHash is null ? null : await TryRelaysAsync(uri, destinationPath, relayHash, policy, cancellationToken))
                ?? await TransferAsync(uri, destinationPath, policy, cancellationToken);
            return new Result(destinationPath, actual, PackageSignatureState.Absent);
        }
        catch (DownloadRefusedException ex)
        {
            _context.Events.Record("download_refused", $"{ex.Code} {Truncate(url)}");
            throw;
        }
    }

    internal const int MinChunkSize = 1024;
    internal const int MaxChunkSize = 256 * 1024 * 1024;

    private bool IsServerOrigin(Uri uri) =>
        string.Equals(DownloadGuard.NormalizeOrigin(uri.ToString()), DownloadGuard.NormalizeOrigin(_context.ServerBase?.ToString()), StringComparison.Ordinal);

    /// <summary>
    /// A download from the DMS server may be served by a branch relay instead. The relay is only a faster path to the same bytes: its origin must be in the
    /// signed policy, the hash is verified here, and any failure (unreachable, refused, wrong bytes) moves on to the next relay and finally to the server.
    /// Returns the verified hash, or <c>null</c> when no relay delivered.
    /// </summary>
    private async Task<string?> TryRelaysAsync(Uri uri, string destinationPath, string expectedSha256, AgentPolicy policy, CancellationToken cancellationToken)
    {
        if (_relays.Count == 0 || !IsServerOrigin(uri))
        {
            return null;
        }

        foreach (Uri relay in _relays)
        {
            Uri candidate = FailoverEndpoints.Rebase(uri, relay);
            try
            {
                DownloadGuard.ValidateUrl(candidate.ToString(), _context.ServerBase, policy.DownloadOrigins, _context.Bootstrap.AllowInsecureHttp);
            }
            catch (DownloadRefusedException ex)
            {
                _context.Events.Record("relay_not_used", $"{ex.Code} {candidate.GetLeftPart(UriPartial.Authority)}");
                continue;
            }

            try
            {
                string actual = await TransferAsync(candidate, destinationPath, policy, cancellationToken, expectedSha256);
                if (string.Equals(actual, expectedSha256, StringComparison.Ordinal))
                {
                    return actual;
                }

                File.Delete(destinationPath);
                _context.Events.Record("relay_content_mismatch", $"{candidate.GetLeftPart(UriPartial.Authority)} served other bytes than {expectedSha256}");
            }
            catch (Exception ex) when (ex is HttpRequestException or IOException or DownloadRefusedException || (ex is OperationCanceledException && !cancellationToken.IsCancellationRequested))
            {
                _context.Events.Record("relay_unavailable", $"{candidate.GetLeftPart(UriPartial.Authority)} {ex.GetType().Name}");
                if (File.Exists(destinationPath))
                {
                    File.Delete(destinationPath);
                }
            }
        }

        return null;
    }

    private string? ReadDeviceId()
    {
        try
        {
            string path = _context.Bootstrap.DeviceIdPath;
            return File.Exists(path) && Guid.TryParse(File.ReadAllText(path).Trim(), out Guid id) && id != Guid.Empty ? id.ToString("D") : null;
        }
        catch (IOException)
        {
            return null;
        }
    }

    private async Task<string> TransferAsync(Uri uri, string destinationPath, AgentPolicy policy, CancellationToken cancellationToken, string? relayExpectedSha256 = null)
    {
        Uri current = uri;
        for (int hop = 0; hop <= 3; hop++)
        {
            bool toRelay = _relays.Any(r => FailoverEndpoints.SameOrigin(r, current));
            // A relay holds a certificate of the internal CA, like the server: the same pin applies.
            bool isServer = toRelay || IsServerOrigin(current);
            using var client = new HttpClient(_handlerFactory(current, isServer), disposeHandler: true) { Timeout = _timeout };
            using var request = new HttpRequestMessage(HttpMethod.Get, current);
            if (toRelay && relayExpectedSha256 is not null)
            {
                // Tells the relay which object this is (its content-addressed cache key); the relay's answer is verified against it here.
                request.Headers.TryAddWithoutValidation("X-DMS-Expected-Sha256", relayExpectedSha256);
                if (ReadDeviceId() is { } deviceId)
                {
                    request.Headers.TryAddWithoutValidation("X-DMS-Device-Id", deviceId);
                }
            }

            using HttpResponseMessage response = await client.SendAsync(request, HttpCompletionOption.ResponseHeadersRead, cancellationToken);
            if ((int)response.StatusCode is >= 300 and < 400 && response.Headers.Location is { } location)
            {
                // A redirect is followed only if the target passes the same rules.
                Uri next = location.IsAbsoluteUri ? location : new Uri(current, location);
                current = DownloadGuard.ValidateUrl(next.ToString(), _context.ServerBase, policy.DownloadOrigins, _context.Bootstrap.AllowInsecureHttp);
                continue;
            }

            response.EnsureSuccessStatusCode();
            using IncrementalHash hash = IncrementalHash.CreateHash(HashAlgorithmName.SHA256);
            await using Stream source = await response.Content.ReadAsStreamAsync(cancellationToken);
            await using var file = new FileStream(destinationPath, FileMode.Create, FileAccess.Write, FileShare.Read);
            byte[] buffer = new byte[81920];
            int read;
            while ((read = await source.ReadAsync(buffer, cancellationToken)) > 0)
            {
                hash.AppendData(buffer, 0, read);
                await file.WriteAsync(buffer.AsMemory(0, read), cancellationToken);
            }

            return Convert.ToHexString(hash.GetHashAndReset()).ToLowerInvariant();
        }

        throw new DownloadRefusedException("E_TOO_MANY_REDIRECTS", "The download was redirected too often.");
    }

    /// <summary>
    /// A multi-gigabyte download (Imaging) that survives interruptions: written to <c>&lt;destination&gt;.part</c>, continued with HTTP Range
    /// requests after a network error or an agent restart, verified chunk by chunk against the server's per-chunk SHA-256 list (a damaged chunk
    /// is downloaded again) and finally against the whole-file SHA-256. Only the DMS server origin (or a signed-policy origin) is accepted.
    /// </summary>
    public async Task<string> DownloadResumableAsync(string? url, string destinationPath, string? expectedSha256, long sizeBytes, int chunkSize,
        IReadOnlyList<string> chunkHashes, Action<long>? progress, CancellationToken cancellationToken, int maxConsecutiveErrors = 12)
    {
        AgentPolicy policy = _context.Policy.Current;
        string sha256 = DownloadGuard.RequireSha256(expectedSha256);
        Uri uri = DownloadGuard.ValidateUrl(url, _context.ServerBase, policy.DownloadOrigins, _context.Bootstrap.AllowInsecureHttp);
        // The chunk size is allocated as a buffer (VerifiedPrefix): bound it before it is used. The hash count must match, so a tiny chunk cannot inflate the list.
        if (sizeBytes <= 0 || chunkSize < MinChunkSize || chunkSize > MaxChunkSize || chunkHashes.Count != (sizeBytes + chunkSize - 1) / chunkSize)
        {
            throw new DownloadRefusedException("E_DOWNLOAD_SPEC", "The download needs its size, a plausible chunk size and one hash per chunk.");
        }

        string part = destinationPath + ".part";
        Directory.CreateDirectory(Path.GetDirectoryName(destinationPath)!);
        if (File.Exists(destinationPath) && new FileInfo(destinationPath).Length == sizeBytes && await HashFileAsync(destinationPath, cancellationToken) == sha256)
        {
            return sha256; // already complete (a resumed job)
        }

        long offset = VerifiedPrefix(part, chunkSize, chunkHashes);
        int errors = 0;
        while (offset < sizeBytes)
        {
            long passStart = offset; // verified bytes at the start of this pass: the error count only resets when a pass moves past it
            try
            {
                using var client = new HttpClient(_handlerFactory(uri, IsServerOrigin(uri)), disposeHandler: true) { Timeout = TimeSpan.FromMinutes(30) };
                using var request = new HttpRequestMessage(HttpMethod.Get, uri);
                if (offset > 0)
                {
                    request.Headers.Range = new System.Net.Http.Headers.RangeHeaderValue(offset, null);
                }

                using HttpResponseMessage response = await client.SendAsync(request, HttpCompletionOption.ResponseHeadersRead, cancellationToken);
                if ((int)response.StatusCode is >= 300 and < 400)
                {
                    // The handler does not follow redirects (the origin rules apply to the first URL only): a retry would get the same answer.
                    throw new DownloadRefusedException("E_DOWNLOAD_REDIRECT", $"The download URL answered with a redirect (HTTP {(int)response.StatusCode}); the server must serve the file directly.");
                }

                response.EnsureSuccessStatusCode();
                if (offset > 0)
                {
                    if (response.StatusCode != System.Net.HttpStatusCode.PartialContent)
                    {
                        offset = 0; // the server ignored the range: it sends the whole file, start again from the beginning
                    }
                    else if (response.Content.Headers.ContentRange?.From != offset)
                    {
                        // A 206 for another range than the requested one would put the wrong bytes at this offset: ask again for the whole file.
                        offset = 0;
                        continue;
                    }
                }

                await using Stream source = await response.Content.ReadAsStreamAsync(cancellationToken);
                await using var file = new FileStream(part, FileMode.OpenOrCreate, FileAccess.Write, FileShare.None);
                file.SetLength(offset);
                file.Seek(offset, SeekOrigin.Begin);
                // offset is always on a chunk boundary here, so every chunk is hashed while it is written.
                using IncrementalHash chunk = IncrementalHash.CreateHash(HashAlgorithmName.SHA256);
                long chunkStart = offset;
                byte[] buffer = new byte[1024 * 1024];
                int read;
                while ((read = await source.ReadAsync(buffer, cancellationToken)) > 0)
                {
                    int pos = 0;
                    while (pos < read)
                    {
                        long chunkEnd = Math.Min(chunkStart + chunkSize, sizeBytes);
                        int take = (int)Math.Min(read - pos, chunkEnd - offset);
                        if (take <= 0)
                        {
                            throw new DownloadRefusedException("E_DOWNLOAD_TOO_LONG", "The server sent more than the announced size.");
                        }

                        await file.WriteAsync(buffer.AsMemory(pos, take), cancellationToken);
                        chunk.AppendData(buffer, pos, take);
                        pos += take;
                        offset += take;
                        if (offset == chunkEnd)
                        {
                            int index = (int)(chunkStart / chunkSize);
                            string got = Convert.ToHexString(chunk.GetHashAndReset());
                            if (!string.Equals(got, chunkHashes[index], StringComparison.OrdinalIgnoreCase))
                            {
                                file.SetLength(chunkStart);
                                offset = chunkStart;
                                throw new IOException($"chunk {index} did not match its SHA-256; downloading it again");
                            }

                            chunkStart = offset;
                        }
                    }

                    progress?.Invoke(offset);
                }

                // A stream that ended inside a chunk: drop the unverified tail, continue from the last verified chunk.
                if (offset < sizeBytes && offset != chunkStart)
                {
                    file.SetLength(chunkStart);
                    offset = chunkStart;
                }

                if (offset > passStart)
                {
                    errors = 0;
                }
                else
                {
                    // An empty body or a stream that closed cleanly before a whole chunk: no progress is an error, with a back-off.
                    if (++errors > maxConsecutiveErrors)
                    {
                        throw new DownloadRefusedException("E_DOWNLOAD_FAILED", "The download kept failing: the server sent no usable data.");
                    }

                    await Task.Delay(TimeSpan.FromSeconds(Math.Min(120, Math.Pow(2, errors))), cancellationToken);
                }
            }
            catch (Exception ex) when ((ex is HttpRequestException or IOException || ex is TaskCanceledException && !cancellationToken.IsCancellationRequested) && ex is not DownloadRefusedException)
            {
                offset = VerifiedPrefix(part, chunkSize, chunkHashes);
                errors = offset > passStart ? 1 : errors + 1;
                if (errors > maxConsecutiveErrors)
                {
                    throw new DownloadRefusedException("E_DOWNLOAD_FAILED", "The download kept failing: " + Truncate(ex.Message));
                }

                await Task.Delay(TimeSpan.FromSeconds(Math.Min(120, Math.Pow(2, errors))), cancellationToken);
            }
        }

        string actual = await HashFileAsync(part, cancellationToken);
        if (!string.Equals(actual, sha256, StringComparison.OrdinalIgnoreCase))
        {
            File.Delete(part);
            throw new DownloadRefusedException("E_HASH_MISMATCH", $"The downloaded file hashes to {actual}, expected {sha256}.");
        }

        File.Move(part, destinationPath, overwrite: true);
        return actual;
    }

    /// <summary>Cuts <paramref name="part"/> back to its leading whole chunks that match their hashes and returns that length (a chunk boundary, or the full size).</summary>
    internal static long VerifiedPrefix(string part, int chunkSize, IReadOnlyList<string> chunkHashes)
    {
        if (!File.Exists(part))
        {
            return 0;
        }

        using var file = new FileStream(part, FileMode.Open, FileAccess.ReadWrite, FileShare.None);
        long length = file.Length;
        long good = 0;
        byte[] buffer = new byte[chunkSize];
        for (int index = 0; index < chunkHashes.Count && good < length; index++)
        {
            int want = (int)Math.Min(chunkSize, length - good);
            file.Seek(good, SeekOrigin.Begin);
            int got = 0;
            while (got < want)
            {
                int n = file.Read(buffer, got, want - got);
                if (n <= 0)
                {
                    break;
                }

                got += n;
            }

            bool lastChunk = index == chunkHashes.Count - 1;
            if ((got < chunkSize && !lastChunk) || !string.Equals(Convert.ToHexString(SHA256.HashData(buffer.AsSpan(0, got))), chunkHashes[index], StringComparison.OrdinalIgnoreCase))
            {
                break;
            }

            good += got;
        }

        if (good < length)
        {
            file.SetLength(good);
        }

        return good;
    }

    private static async Task<string> HashFileAsync(string path, CancellationToken cancellationToken)
    {
        await using var stream = new FileStream(path, FileMode.Open, FileAccess.Read, FileShare.Read, 1024 * 1024, useAsync: true);
        return Convert.ToHexString(await SHA256.HashDataAsync(stream, cancellationToken)).ToLowerInvariant();
    }

    private HttpMessageHandler DefaultHandler(Uri uri, bool isServer)
    {
        List<X509Certificate2> pins = isServer ? _context.PinnedCas() : [];
        return MtlsHttpClientFactory.CreateHandler(pins);
    }

    private static byte[]? TryDecode(string value)
    {
        try
        {
            return Convert.FromBase64String(value);
        }
        catch (FormatException)
        {
            return null;
        }
    }

    private static string Truncate(string? value) => string.IsNullOrEmpty(value) ? string.Empty : value.Length <= 200 ? value : value[..200];
}
