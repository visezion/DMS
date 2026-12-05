using System.Security.Cryptography.X509Certificates;
using Dms.Identity.AuthService.Config;
using Dms.Identity.AuthService.Security;

namespace Dms.Identity.AuthService.Logon;

/// <summary>What the HTTP layer should answer. <see cref="Response"/> is set for 200; <see cref="Error"/> is a short machine-readable reason otherwise.</summary>
public sealed record GatewayResult(int HttpStatus, VerifyResponse? Response = null, string? Error = null);

/// <summary>
/// The decision layer between the HTTPS endpoint and the verifier: authenticates the calling device by its certificate,
/// binds the request to that device, then runs the verification. Kept free of ASP.NET types so it is easy to test.
/// </summary>
public sealed class LogonGateway(DeviceCertificateValidator certificates, LogonVerifier verifier, AuthServiceOptions options)
{
    public async Task<GatewayResult> HandleVerifyAsync(X509Certificate2? clientCertificate, VerifyRequest? request, CancellationToken ct)
    {
        var check = certificates.Validate(clientCertificate);
        if (!check.Accepted)
        {
            return new GatewayResult(401, Error: check.Reason);
        }

        if (request is null)
        {
            return new GatewayResult(400, Error: "invalid_body");
        }

        // The device id comes from the certificate. A body that names a different device is a spoofing attempt.
        if (!string.IsNullOrEmpty(request.DeviceId) && !string.Equals(request.DeviceId, check.DeviceId, StringComparison.OrdinalIgnoreCase))
        {
            return new GatewayResult(403, Error: "device_mismatch");
        }

        // The id ends up in the event batch sent to the backend, which refuses the whole batch for an id outside this shape.
        if (string.IsNullOrWhiteSpace(request.RequestId) || !System.Text.RegularExpressions.Regex.IsMatch(request.RequestId, "^[A-Za-z0-9._:-]{1,64}$"))
        {
            request = request with { RequestId = Guid.NewGuid().ToString() };
        }

        var response = await verifier.VerifyAsync(request, check.DeviceId!, TimeSpan.FromMilliseconds(options.Server.RequestTimeoutMs), ct).ConfigureAwait(false);
        return new GatewayResult(200, response);
    }
}
