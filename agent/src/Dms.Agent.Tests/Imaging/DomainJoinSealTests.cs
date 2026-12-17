using System.Security.Cryptography;
using Dms.Agent.Core.Imaging;
using Xunit;

namespace Dms.Agent.Tests.Imaging;

public sealed class DomainJoinSealTests
{
    private const string DeviceId = "0f1e2d3c-4b5a-4978-8695-a4b3c2d1e0f9";

    // Interop with the PHP server: made by App\Services\Backup\EndpointBackupService::sealTo('TESTBLOB', key 'odj', '0F1E2D3C-...' (upper case on purpose),
    // 'dms-odj-v1', 'domain-join'). The key is the test-only P-256 key also used by the backup interop test.
    private const string PhpPrivatePkcs8 = "MIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgIeBmxIDEt4ugXxdJwGGzqT3gMUvjSMKM7JSNo33iKmChRANCAASRvPMMTuGjlSWHDG17BriarMouNHbGmPzR62Uvm/DfIQGzdXznP7Hqkx7xeyCv3swMNPoFXZFNqJJ9oM0LUgE0";
    private const string PhpSealed = "v1.odj.MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAE5WT6pFr1eZcTv3p3qP8iM6yqnWU0vbZwQ4As5vBwbI6R4z7ZdH_XK5OTgA-bLcMrYjoU7Yjsgv7pkhJ9b0pk-Q.Dpc3pP8QshmFl3dp.Z4g-ulJ_jns.VSAxJzTx589TLiEeU8hlhQ";

    [Fact]
    public void Round_trip_works_and_the_device_id_is_case_insensitive()
    {
        using ECDiffieHellman key = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        string sealedValue = DomainJoinSeal.Seal("odj-blob", key.ExportSubjectPublicKeyInfo(), "odj", DeviceId);

        Assert.Equal("odj-blob", DomainJoinSeal.Open(sealedValue, key, DeviceId.ToUpperInvariant()));
    }

    [Fact]
    public void Another_device_or_another_key_cannot_open_it()
    {
        using ECDiffieHellman key = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        using ECDiffieHellman other = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        string sealedValue = DomainJoinSeal.Seal("odj-blob", key.ExportSubjectPublicKeyInfo(), "odj", DeviceId);

        Assert.ThrowsAny<CryptographicException>(() => DomainJoinSeal.Open(sealedValue, key, "another-device"));
        Assert.ThrowsAny<CryptographicException>(() => DomainJoinSeal.Open(sealedValue, other, DeviceId));
    }

    [Fact]
    public void A_changed_ciphertext_or_key_id_is_rejected()
    {
        using ECDiffieHellman key = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        string[] parts = DomainJoinSeal.Seal("odj-blob", key.ExportSubjectPublicKeyInfo(), "odj", DeviceId).Split('.');

        string[] tamperedCipher = (string[])parts.Clone();
        tamperedCipher[4] = (tamperedCipher[4][0] == 'A' ? "B" : "A") + tamperedCipher[4][1..];
        Assert.ThrowsAny<CryptographicException>(() => DomainJoinSeal.Open(string.Join('.', tamperedCipher), key, DeviceId));

        string[] otherKid = (string[])parts.Clone();
        otherKid[1] = "other";
        Assert.ThrowsAny<CryptographicException>(() => DomainJoinSeal.Open(string.Join('.', otherKid), key, DeviceId));
    }

    [Theory]
    [InlineData("")]
    [InlineData("not a sealed value")]
    [InlineData("v2.a.b.c.d.e")]
    [InlineData("v1.odj.!!!.!!!.!!!.!!!")]
    [InlineData("v1.odj.AAAA.AAAA.AAAA.AAAA")]
    public void A_malformed_value_throws_a_cryptographic_exception(string value)
    {
        using ECDiffieHellman key = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);

        Assert.ThrowsAny<CryptographicException>(() => DomainJoinSeal.Open(value, key, DeviceId));
    }

    [Fact]
    public void A_backup_blob_does_not_open_as_a_domain_join_blob()
    {
        using ECDiffieHellman key = ECDiffieHellman.Create(ECCurve.NamedCurves.nistP256);
        string backup = Core.Backup.BackupSealedCredentials.Seal("x", key.ExportSubjectPublicKeyInfo(), "odj", DeviceId);

        Assert.ThrowsAny<CryptographicException>(() => DomainJoinSeal.Open(backup, key, DeviceId));
    }

    [Fact]
    public void A_blob_sealed_by_the_php_server_opens_here()
    {
        using ECDiffieHellman key = ECDiffieHellman.Create();
        key.ImportPkcs8PrivateKey(Convert.FromBase64String(PhpPrivatePkcs8), out _);

        Assert.Equal("TESTBLOB", DomainJoinSeal.Open(PhpSealed, key, DeviceId));
    }
}
