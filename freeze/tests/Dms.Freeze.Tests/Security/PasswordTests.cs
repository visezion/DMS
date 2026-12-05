using System.Security.Cryptography;
using System.Text;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Persistence;
using Dms.Freeze.Core.Security;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Security;

public class LocalPasswordHasherTests
{
    private static byte[] Salt() => Enumerable.Range(1, 16).Select(i => (byte)i).ToArray();

    [Theory]
    [InlineData(1, "120fb6cffcf8b32c43e7225256c4f837a86548c92ccc35480805987cb70be17b")]
    [InlineData(2, "ae4d0c95af6b46d32d0adff928f06dd02a303f8ef3c251dfd6e2d85a95474c43")]
    [InlineData(4096, "c5e478d59288c841aa530db6845c4c8d962893a001ce4e11a4963873aa98134a")]
    public void Raw_PBKDF2_HMAC_SHA256_matches_the_published_vectors(int iterations, string expectedHex)
    {
        // Published PBKDF2-HMAC-SHA256 test vectors: P="password", S="salt", dkLen=32.
        byte[] key = LocalPasswordHasher.DeriveKey("password", Encoding.ASCII.GetBytes("salt"), iterations);
        Assert.Equal(expectedHex, Convert.ToHexString(key).ToLowerInvariant());
    }

    [Fact]
    public void A_hash_built_from_known_inputs_has_the_documented_format_and_verifies()
    {
        string hash = LocalPasswordHasher.CreateHash("correct horse battery staple", Salt(), 100_000);

        string[] parts = hash.Split('$');
        Assert.Equal(4, parts.Length);
        Assert.Equal("pbkdf2-sha256", parts[0]);
        Assert.Equal("100000", parts[1]);
        Assert.Equal(Convert.ToBase64String(Salt()), parts[2]);

        // Independent derivation with the BCL.
        byte[] expected = Rfc2898DeriveBytes.Pbkdf2(Encoding.UTF8.GetBytes("correct horse battery staple"), Salt(), 100_000, HashAlgorithmName.SHA256, 32);
        Assert.Equal(Convert.ToBase64String(expected), parts[3]);
        Assert.Equal(44, parts[3].Length); // 32 bytes, standard base64 with padding
        Assert.EndsWith("=", parts[3]);

        Assert.True(LocalPasswordHasher.Verify("correct horse battery staple", hash));
        Assert.False(LocalPasswordHasher.Verify("correct horse battery stapl", hash));
        Assert.False(LocalPasswordHasher.Verify(string.Empty, hash));
    }

    [Fact]
    public void The_server_default_of_600000_iterations_is_accepted()
    {
        string hash = LocalPasswordHasher.CreateHash("pw", Salt(), LocalPasswordHasher.DefaultIterations);
        Assert.True(LocalPasswordHasher.IsValidHash(hash, out string? error), error);
        Assert.True(LocalPasswordHasher.Verify("pw", hash));
    }

    [Fact]
    public void Random_salts_make_two_hashes_of_the_same_password_differ()
    {
        string a = LocalPasswordHasher.CreateHash("same", 100_000);
        string b = LocalPasswordHasher.CreateHash("same", 100_000);
        Assert.NotEqual(a, b);
        Assert.True(LocalPasswordHasher.Verify("same", a));
        Assert.True(LocalPasswordHasher.Verify("same", b));
    }

    [Fact]
    public void Fewer_than_100000_iterations_are_rejected_when_creating_and_when_validating()
    {
        Assert.Throws<ArgumentOutOfRangeException>(() => LocalPasswordHasher.CreateHash("pw", Salt(), 99_999));

        // A hash made elsewhere with too few iterations never verifies and is reported with a reason.
        byte[] weakKey = LocalPasswordHasher.DeriveKey("pw", Salt(), 1000);
        string weak = $"pbkdf2-sha256$1000${Convert.ToBase64String(Salt())}${Convert.ToBase64String(weakKey)}";
        Assert.False(LocalPasswordHasher.IsValidHash(weak, out string? error));
        Assert.Contains("100000", error);
        Assert.False(LocalPasswordHasher.Verify("pw", weak));
    }

    [Fact]
    public void Exactly_100000_iterations_is_the_minimum_that_passes()
    {
        string atMinimum = LocalPasswordHasher.CreateHash("pw", Salt(), 100_000);
        Assert.True(LocalPasswordHasher.IsValidHash(atMinimum, out _));
    }

    [Fact]
    public void An_excessive_iteration_count_is_rejected_so_a_crafted_hash_cannot_burn_cpu()
    {
        string crazy = $"pbkdf2-sha256$2000000000${Convert.ToBase64String(Salt())}${Convert.ToBase64String(new byte[32])}";
        Assert.False(LocalPasswordHasher.IsValidHash(crazy, out _));
        Assert.False(LocalPasswordHasher.Verify("pw", crazy));
    }

    [Theory]
    [InlineData(null)]
    [InlineData("")]
    [InlineData("   ")]
    [InlineData("plaintext-password")]
    [InlineData("pbkdf2-sha256$100000$AAAA")]
    [InlineData("pbkdf2-sha1$100000$AAAAAAAAAAAAAAAAAAAAAA==$AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=")]
    [InlineData("pbkdf2-sha256$abc$AAAAAAAAAAAAAAAAAAAAAA==$AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=")]
    [InlineData("pbkdf2-sha256$100000$!!!notbase64!!!$AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=")]
    [InlineData("pbkdf2-sha256$100000$AAAA$AAAA")]
    [InlineData("pbkdf2-sha256$-100000$AAAAAAAAAAAAAAAAAAAAAA==$AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=")]
    [InlineData("pbkdf2-sha256$100000$AAAAAAAAAAAAAAAAAAAAAA==$AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=$extra")]
    public void Malformed_hashes_are_rejected_and_never_verify(string? hash)
    {
        Assert.False(LocalPasswordHasher.IsValidHash(hash, out string? error));
        Assert.False(string.IsNullOrWhiteSpace(error));
        Assert.False(LocalPasswordHasher.Verify("anything", hash));
    }

    [Fact]
    public void Passwords_are_hashed_as_utf8_without_normalisation()
    {
        string hash = LocalPasswordHasher.CreateHash("pässwörd☃", Salt(), 100_000);
        Assert.True(LocalPasswordHasher.Verify("pässwörd☃", hash));
        Assert.False(LocalPasswordHasher.Verify("passwörd☃", hash));
    }
}

public class LocalAuthServiceTests : IDisposable
{
    private readonly TempDirectory _temp = new();
    private readonly FakeClock _clock = new();
    private readonly List<(string Type, EventSeverity Severity)> _audit = new();

    public void Dispose() => _temp.Dispose();

    private LocalAuthService Create() =>
        new(new SlotFileStore<LocalAuthRecord>(_temp.Combine("secrets"), "local-auth", _clock), _clock, (t, s, _) => _audit.Add((t, s)));

    private static string Hash(string password) => LocalPasswordHasher.CreateHash(password, 100_000);

    [Fact]
    public void Without_a_password_every_administrator_is_authorised()
    {
        LocalAuthService auth = Create();
        Assert.False(auth.IsPasswordConfigured);
        auth.Authorize(null, null);
    }

    [Fact]
    public void With_a_password_the_password_is_required()
    {
        LocalAuthService auth = Create();
        auth.SetPasswordHash(Hash("s3cret"));
        Assert.True(auth.IsPasswordConfigured);

        FreezeException missing = Assert.Throws<FreezeException>(() => auth.Authorize(null, null));
        Assert.Equal(ErrorCodes.Unauthorized, missing.Code);
        Assert.True((bool)missing.Details!["password_required"]!);

        FreezeException wrong = Assert.Throws<FreezeException>(() => auth.Authorize("nope", null));
        Assert.Equal(ErrorCodes.Unauthorized, wrong.Code);

        auth.Authorize("s3cret", null);
    }

    [Fact]
    public void Five_wrong_passwords_lock_the_console_for_fifteen_minutes()
    {
        LocalAuthService auth = Create();
        auth.SetPasswordHash(Hash("s3cret"));

        for (int i = 0; i < 5; i++)
        {
            Assert.Throws<FreezeException>(() => auth.Authorize("wrong", null));
        }

        // Locked: even the right password is refused.
        FreezeException locked = Assert.Throws<FreezeException>(() => auth.Authorize("s3cret", null));
        Assert.Equal(ErrorCodes.Unauthorized, locked.Code);
        Assert.True((bool)locked.Details!["locked_out"]!);

        _clock.Advance(TimeSpan.FromMinutes(15) + TimeSpan.FromSeconds(1));
        auth.Authorize("s3cret", null);
        Assert.Contains(_audit, a => a.Type == "auth_failed");
    }

    [Fact]
    public void A_correct_password_resets_the_failure_counter()
    {
        LocalAuthService auth = Create();
        auth.SetPasswordHash(Hash("s3cret"));
        for (int i = 0; i < 4; i++)
        {
            Assert.Throws<FreezeException>(() => auth.Authorize("wrong", null));
        }

        auth.Authorize("s3cret", null);
        for (int i = 0; i < 4; i++)
        {
            Assert.Throws<FreezeException>(() => auth.Authorize("wrong", null));
        }

        auth.Authorize("s3cret", null);
    }

    [Fact]
    public void The_lockout_survives_a_restart()
    {
        LocalAuthService auth = Create();
        auth.SetPasswordHash(Hash("s3cret"));
        for (int i = 0; i < 5; i++)
        {
            Assert.Throws<FreezeException>(() => auth.Authorize("wrong", null));
        }

        LocalAuthService reborn = Create();
        Assert.True(reborn.IsPasswordConfigured);
        Assert.Throws<FreezeException>(() => reborn.Authorize("s3cret", null));
    }

    [Fact]
    public void A_console_session_replaces_the_password_for_sixty_minutes()
    {
        LocalAuthService auth = Create();
        auth.SetPasswordHash(Hash("s3cret"));

        (string token, DateTimeOffset expires) = auth.CreateConsoleSession();
        Assert.Equal(_clock.UtcNow + TimeSpan.FromMinutes(60), expires);

        auth.Authorize(null, token);
        Assert.Throws<FreezeException>(() => auth.Authorize(null, token + "x"));

        _clock.Advance(TimeSpan.FromMinutes(59));
        auth.Authorize(null, token);

        _clock.Advance(TimeSpan.FromMinutes(2));
        Assert.Throws<FreezeException>(() => auth.Authorize(null, token));
    }

    [Fact]
    public void Setting_a_weak_or_malformed_hash_is_rejected()
    {
        LocalAuthService auth = Create();
        Assert.Equal(ErrorCodes.InvalidRequest, Assert.Throws<FreezeException>(() => auth.SetPasswordHash("hunter2")).Code);
        string weak = $"pbkdf2-sha256$1000${Convert.ToBase64String(new byte[16])}${Convert.ToBase64String(new byte[32])}";
        Assert.Equal(ErrorCodes.InvalidRequest, Assert.Throws<FreezeException>(() => auth.SetPasswordHash(weak)).Code);
        Assert.False(auth.IsPasswordConfigured);
    }

    [Fact]
    public void The_stored_record_never_contains_the_plaintext_password()
    {
        LocalAuthService auth = Create();
        auth.SetPasswordHash(Hash("Tr0ub4dor&3"));
        string text = string.Join("\n", Directory.GetFiles(_temp.Combine("secrets")).Select(File.ReadAllText));
        Assert.DoesNotContain("Tr0ub4dor", text);
        Assert.Contains("pbkdf2-sha256$", text);
    }
}
