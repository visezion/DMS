using Dms.Identity.AuthService.Config;
using Dms.Identity.AuthService.Logon;
using Dms.Identity.AuthService.Security;
using Dms.Identity.AuthService.Tests.Support;

namespace Dms.Identity.AuthService.Tests;

public sealed class DeviceCertificateTests : IDisposable
{
    private readonly TestPki _pki = new("Dms");
    private readonly Harness _h = new();

    public void Dispose() => _pki.Dispose();

    private DeviceCertificateValidator ValidatorWith(string caPem, params string[] revoked)
    {
        Assert.True(_h.Settings.Apply(new RemoteConfig { CaPem = caPem, RevokedSerials = revoked.ToList() }));
        return new DeviceCertificateValidator(_h.Settings);
    }

    [Fact]
    public void Certificate_from_the_DMS_issuing_CA_is_accepted_and_maps_to_the_device_id()
    {
        var validator = ValidatorWith(_pki.IssuingPem); // intermediate as the only anchor
        using var cert = _pki.IssueDevice("0b6f1c7e-1111-4222-8333-944455556666");

        var result = validator.Validate(cert);

        Assert.True(result.Accepted, result.Reason);
        Assert.Equal("0b6f1c7e-1111-4222-8333-944455556666", result.DeviceId);
    }

    [Fact]
    public void Chain_PEM_with_root_and_issuing_works_too()
    {
        var validator = ValidatorWith(_pki.ChainPem);
        using var cert = _pki.IssueDevice("dev-a");
        var r = validator.Validate(cert); Assert.True(r.Accepted, r.Reason);
    }

    [Fact]
    public void Subject_CN_is_used_when_the_certificate_has_no_device_URI()
    {
        var validator = ValidatorWith(_pki.IssuingPem);
        using var cert = _pki.IssueDevice("dev-cn", withUri: false);
        Assert.Equal("dev-cn", validator.Validate(cert).DeviceId);
    }

    [Fact]
    public void Certificate_from_another_CA_is_rejected()
    {
        var validator = ValidatorWith(_pki.IssuingPem);
        using var rogue = new TestPki("Rogue");
        using var cert = rogue.IssueDevice("dev-evil");

        var result = validator.Validate(cert);

        Assert.False(result.Accepted);
        Assert.Equal("untrusted_certificate", result.Reason);
    }

    [Fact]
    public void Self_signed_certificate_is_rejected()
    {
        var validator = ValidatorWith(_pki.IssuingPem);
        using var cert = _pki.Root; // a CA certificate presented as a client certificate
        Assert.False(validator.Validate(cert).Accepted);
    }

    [Fact]
    public void Revoked_serial_is_rejected_even_though_the_chain_is_good()
    {
        using var cert = _pki.IssueDevice("dev-revoked");
        var validator = ValidatorWith(_pki.IssuingPem, "0x" + cert.SerialNumber.ToLowerInvariant());

        var result = validator.Validate(cert);

        Assert.False(result.Accepted);
        Assert.Equal("certificate_revoked", result.Reason);
    }

    [Fact]
    public void Expired_certificate_is_rejected()
    {
        var validator = ValidatorWith(_pki.IssuingPem);
        using var cert = _pki.IssueDevice("dev-old", notAfter: DateTimeOffset.UtcNow.AddHours(-1));
        Assert.False(validator.Validate(cert).Accepted);
    }

    [Fact]
    public void Certificate_that_is_not_for_client_authentication_is_rejected()
    {
        var validator = ValidatorWith(_pki.IssuingPem);
        using var cert = _pki.IssueDevice("dev-noeku", clientAuth: false);
        Assert.False(validator.Validate(cert).Accepted);
    }

    [Fact]
    public void Missing_certificate_or_missing_CA_is_rejected()
    {
        var validator = new DeviceCertificateValidator(_h.Settings);
        Assert.Equal("no_client_certificate", validator.Validate(null).Reason);
        using var cert = _pki.IssueDevice("dev-x");
        Assert.Equal("no_issuing_ca_configured", validator.Validate(cert).Reason);
    }

    [Fact]
    public async Task Gateway_returns_401_for_a_bad_certificate_and_never_runs_the_verification()
    {
        var validator = ValidatorWith(_pki.IssuingPem);
        var gateway = new LogonGateway(validator, _h.Verifier, _h.Options);
        using var rogue = new TestPki("Rogue");
        using var cert = rogue.IssueDevice("dev-evil");

        var result = await gateway.HandleVerifyAsync(cert, Harness.Request(device: "dev-evil"), CancellationToken.None);

        Assert.Equal(401, result.HttpStatus);
        Assert.Empty(_h.World.Connections);
        Assert.Empty(_h.Events.Events);
    }

    [Fact]
    public async Task Gateway_refuses_a_body_that_names_a_different_device_than_the_certificate()
    {
        var validator = ValidatorWith(_pki.IssuingPem);
        var gateway = new LogonGateway(validator, _h.Verifier, _h.Options);
        using var cert = _pki.IssueDevice("dev-real");

        var result = await gateway.HandleVerifyAsync(cert, Harness.Request(device: "dev-someone-else"), CancellationToken.None);

        Assert.Equal(403, result.HttpStatus);
        Assert.Empty(_h.World.Connections);
    }

    [Fact]
    public async Task Events_stay_inside_the_backend_limits_so_one_odd_request_cannot_block_the_whole_event_queue()
    {
        var validator = ValidatorWith(_pki.IssuingPem);
        var gateway = new LogonGateway(validator, _h.Verifier, _h.Options);
        using var cert = _pki.IssueDevice("dev-real");
        string longUser = new('u', 250);

        var request = Harness.Request(user: longUser, device: "dev-real") with { RequestId = "not a valid id!", Computer = new string('c', 300) };
        var result = await gateway.HandleVerifyAsync(cert, request, CancellationToken.None);

        Assert.Equal(200, result.HttpStatus);
        var e = Assert.Single(_h.Events.Events);
        Assert.Matches("^[A-Za-z0-9._:-]{1,64}$", e.RequestId);
        Assert.Equal(e.RequestId, result.Response!.RequestId);
        Assert.Equal(190, e.Username.Length);
        Assert.Equal(190, e.Computer!.Length);
    }

    [Fact]
    public async Task Gateway_runs_the_verification_for_a_good_certificate_using_the_certificate_device_id()
    {
        var validator = ValidatorWith(_pki.IssuingPem);
        var gateway = new LogonGateway(validator, _h.Verifier, _h.Options);
        _h.AddAdUser("jdoe", "dms-pwd:20261101090000Z", null);
        using var cert = _pki.IssueDevice("dev-real");

        var result = await gateway.HandleVerifyAsync(cert, Harness.Request(device: "dev-real"), CancellationToken.None);

        Assert.Equal(200, result.HttpStatus);
        Assert.Equal(LogonStatus.InSync, result.Response!.Status);
        Assert.Equal("dev-real", Assert.Single(_h.Events.Events).DeviceId);
    }

    [Fact]
    public void Serial_normalisation_makes_formats_comparable()
    {
        Assert.Equal("a1b2", SettingsProvider.NormaliseSerial("0x00A1:B2"));
        Assert.Equal("0", SettingsProvider.NormaliseSerial("00"));
    }
}
