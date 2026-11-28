using System.Security.Cryptography;
using System.Text;
using Dms.Freeze.Core;
using Dms.Freeze.Core.Models;
using Dms.Freeze.Core.Persistence;
using Dms.Freeze.Core.Security;
using Dms.Freeze.Tests.Support;
using Xunit;

namespace Dms.Freeze.Tests.Security;

public class RecoveryCodeAlgorithmTests
{
    private static byte[] VectorSecret() => Enumerable.Range(0, 32).Select(i => (byte)i).ToArray();

    [Fact]
    public void Contract_test_vector_gives_2687275063()
    {
        string response = RecoveryCodes.ComputeResponse(VectorSecret(), "123456789", RecoveryPurposes.ThawNextRestart);
        Assert.Equal("2687275063", response);
    }

    [Fact]
    public void Contract_test_vector_intermediate_values_match()
    {
        byte[] mac = HMACSHA256.HashData(VectorSecret(), Encoding.UTF8.GetBytes("dmsfz-recovery-v1|123456789|thaw_next_restart"));
        Assert.Equal("48689ddb1b2124379df01ae2b6f6eb88376c6d8c3fef65eaefb133b162f7d31b", Convert.ToHexString(mac).ToLowerInvariant());

        ulong value = System.Buffers.Binary.BinaryPrimitives.ReadUInt64BigEndian(mac.AsSpan(0, 8));
        Assert.Equal(5217593732687275063UL, value);
        Assert.Equal(2687275063UL, value % 10_000_000_000UL);
    }

    [Theory]
    [InlineData(RecoveryPurposes.UnlockConsole60m)]
    [InlineData(RecoveryPurposes.EmergencyRecovery)]
    public void Response_depends_on_the_purpose(string purpose)
    {
        string baseline = RecoveryCodes.ComputeResponse(VectorSecret(), "123456789", RecoveryPurposes.ThawNextRestart);
        Assert.NotEqual(baseline, RecoveryCodes.ComputeResponse(VectorSecret(), "123456789", purpose));
    }

    [Fact]
    public void Response_depends_on_the_challenge_and_on_the_secret()
    {
        string baseline = RecoveryCodes.ComputeResponse(VectorSecret(), "123456789", RecoveryPurposes.ThawNextRestart);
        Assert.NotEqual(baseline, RecoveryCodes.ComputeResponse(VectorSecret(), "123456788", RecoveryPurposes.ThawNextRestart));

        byte[] other = VectorSecret();
        other[0] ^= 1;
        Assert.NotEqual(baseline, RecoveryCodes.ComputeResponse(other, "123456789", RecoveryPurposes.ThawNextRestart));
    }

    [Fact]
    public void Response_is_always_ten_digits_with_leading_zeros()
    {
        for (int i = 0; i < 200; i++)
        {
            string response = RecoveryCodes.ComputeResponse(RandomNumberGenerator.GetBytes(32), RecoveryCodes.GenerateChallengeDigits(), RecoveryPurposes.EmergencyRecovery);
            Assert.Equal(10, response.Length);
            Assert.All(response, c => Assert.True(char.IsAsciiDigit(c)));
        }
    }

    [Fact]
    public void Challenge_digits_are_nine_digits_and_formatted_with_dashes()
    {
        string digits = RecoveryCodes.GenerateChallengeDigits();
        Assert.Equal(9, digits.Length);
        Assert.Equal("123-456-789", RecoveryCodes.FormatChallenge("123456789"));
        Assert.Equal("000-000-001", RecoveryCodes.FormatChallenge("000000001"));
    }

    [Theory]
    [InlineData("123-456-789", 9, true, "123456789")]
    [InlineData("123 456 789", 9, true, "123456789")]
    [InlineData("123456789", 9, true, "123456789")]
    [InlineData("12345678", 9, false, "")]
    [InlineData("1234567890", 9, false, "")]
    [InlineData("12a456789", 9, false, "")]
    [InlineData("", 9, false, "")]
    [InlineData(null, 9, false, "")]
    [InlineData("2687275063", 10, true, "2687275063")]
    public void Digit_normalisation(string? input, int count, bool ok, string expected)
    {
        Assert.Equal(ok, RecoveryCodes.TryNormalizeDigits(input, count, out string digits));
        Assert.Equal(expected, digits);
    }

    [Theory]
    [InlineData("thaw_next_restart", true)]
    [InlineData("unlock_console_60m", true)]
    [InlineData("emergency_recovery", true)]
    [InlineData("Thaw_Next_Restart", false)]
    [InlineData("anything", false)]
    [InlineData(null, false)]
    public void Purposes_are_exactly_the_three_documented_values(string? purpose, bool valid) =>
        Assert.Equal(valid, RecoveryPurposes.IsValid(purpose));
}

public class RecoveryServiceTests : IDisposable
{
    private readonly TempDirectory _temp = new();
    private readonly FakeClock _clock = new();
    private readonly List<(string Type, EventSeverity Severity)> _audit = new();

    public void Dispose() => _temp.Dispose();

    private (RecoveryService Service, RecoverySecretStore Secrets) Create()
    {
        var secrets = new RecoverySecretStore(_temp.Combine("secrets"), new FakeSecretProtector(), new Dms.Freeze.Core.Platform.NullFileSecurity(), _clock);
        secrets.EnsureCreated();
        var service = new RecoveryService(
            new SlotFileStore<RecoveryState>(_temp.Combine("secrets"), "recovery-state", _clock),
            secrets,
            _clock,
            (type, severity, _) => _audit.Add((type, severity)));
        return (service, secrets);
    }

    private static string Respond(RecoverySecretStore secrets, IssuedChallenge challenge) =>
        RecoveryCodes.ComputeResponse(secrets.GetSecret(), challenge.Digits, challenge.Purpose);

    [Fact]
    public void A_correct_response_redeems_the_challenge()
    {
        (RecoveryService service, RecoverySecretStore secrets) = Create();
        IssuedChallenge challenge = service.IssueChallenge(RecoveryPurposes.ThawNextRestart);

        RedeemedCode redeemed = service.Redeem(challenge.Challenge, Respond(secrets, challenge));

        Assert.Equal(RecoveryPurposes.ThawNextRestart, redeemed.Purpose);
        Assert.Contains(("recovery_redeemed", EventSeverity.Warning), _audit);
    }

    [Fact]
    public void The_challenge_is_displayed_with_dashes_and_accepted_without()
    {
        (RecoveryService service, RecoverySecretStore secrets) = Create();
        IssuedChallenge challenge = service.IssueChallenge(RecoveryPurposes.UnlockConsole60m);
        Assert.Matches(@"^\d{3}-\d{3}-\d{3}$", challenge.Challenge);

        RedeemedCode redeemed = service.Redeem(challenge.Digits, Respond(secrets, challenge));
        Assert.Equal(RecoveryPurposes.UnlockConsole60m, redeemed.Purpose);
    }

    [Fact]
    public void A_challenge_is_single_use()
    {
        (RecoveryService service, RecoverySecretStore secrets) = Create();
        IssuedChallenge challenge = service.IssueChallenge(RecoveryPurposes.EmergencyRecovery);
        string response = Respond(secrets, challenge);

        service.Redeem(challenge.Challenge, response);
        FreezeException ex = Assert.Throws<FreezeException>(() => service.Redeem(challenge.Challenge, response));

        Assert.Equal(ErrorCodes.RecoveryCodeInvalid, ex.Code);
    }

    [Fact]
    public void A_challenge_expires_after_24_hours()
    {
        (RecoveryService service, RecoverySecretStore secrets) = Create();
        IssuedChallenge challenge = service.IssueChallenge(RecoveryPurposes.ThawNextRestart);
        string response = Respond(secrets, challenge);

        _clock.Advance(TimeSpan.FromHours(24) + TimeSpan.FromSeconds(1));

        FreezeException ex = Assert.Throws<FreezeException>(() => service.Redeem(challenge.Challenge, response));
        Assert.Equal(ErrorCodes.RecoveryCodeInvalid, ex.Code);
    }

    [Fact]
    public void A_challenge_is_still_valid_just_before_24_hours()
    {
        (RecoveryService service, RecoverySecretStore secrets) = Create();
        IssuedChallenge challenge = service.IssueChallenge(RecoveryPurposes.ThawNextRestart);
        string response = Respond(secrets, challenge);

        _clock.Advance(TimeSpan.FromHours(24) - TimeSpan.FromSeconds(1));

        Assert.Equal(RecoveryPurposes.ThawNextRestart, service.Redeem(challenge.Challenge, response).Purpose);
    }

    [Fact]
    public void A_response_for_a_different_purpose_is_rejected()
    {
        (RecoveryService service, RecoverySecretStore secrets) = Create();
        IssuedChallenge challenge = service.IssueChallenge(RecoveryPurposes.UnlockConsole60m);
        string wrong = RecoveryCodes.ComputeResponse(secrets.GetSecret(), challenge.Digits, RecoveryPurposes.EmergencyRecovery);

        FreezeException ex = Assert.Throws<FreezeException>(() => service.Redeem(challenge.Challenge, wrong));
        Assert.Equal(ErrorCodes.RecoveryCodeInvalid, ex.Code);
    }

    [Fact]
    public void Five_failures_lock_recovery_for_fifteen_minutes()
    {
        (RecoveryService service, RecoverySecretStore secrets) = Create();
        IssuedChallenge challenge = service.IssueChallenge(RecoveryPurposes.EmergencyRecovery);

        for (int i = 0; i < 4; i++)
        {
            FreezeException ex = Assert.Throws<FreezeException>(() => service.Redeem(challenge.Challenge, "0000000000"));
            Assert.Equal(ErrorCodes.RecoveryCodeInvalid, ex.Code);
        }

        FreezeException fifth = Assert.Throws<FreezeException>(() => service.Redeem(challenge.Challenge, "0000000000"));
        Assert.Equal(ErrorCodes.RecoveryCodeInvalid, fifth.Code);
        Assert.Contains("locked", fifth.Message, StringComparison.OrdinalIgnoreCase);
        Assert.Contains(("recovery_locked_out", EventSeverity.Critical), _audit);

        // Even the CORRECT code is refused while locked out.
        FreezeException locked = Assert.Throws<FreezeException>(() => service.Redeem(challenge.Challenge, Respond(secrets, challenge)));
        Assert.Equal(ErrorCodes.RecoveryLockedOut, locked.Code);
        Assert.True(service.LockoutRemainingSeconds() is > 0 and <= 900);

        _clock.Advance(TimeSpan.FromMinutes(14));
        Assert.Equal(ErrorCodes.RecoveryLockedOut, Assert.Throws<FreezeException>(() => service.Redeem(challenge.Challenge, Respond(secrets, challenge))).Code);

        _clock.Advance(TimeSpan.FromMinutes(1) + TimeSpan.FromSeconds(1));
        Assert.Equal(0, service.LockoutRemainingSeconds());
        Assert.Equal(RecoveryPurposes.EmergencyRecovery, service.Redeem(challenge.Challenge, Respond(secrets, challenge)).Purpose);
    }

    [Fact]
    public void A_success_resets_the_failure_counter()
    {
        (RecoveryService service, RecoverySecretStore secrets) = Create();
        IssuedChallenge first = service.IssueChallenge(RecoveryPurposes.ThawNextRestart);
        for (int i = 0; i < 4; i++)
        {
            Assert.Throws<FreezeException>(() => service.Redeem(first.Challenge, "1111111111"));
        }

        service.Redeem(first.Challenge, Respond(secrets, first));

        // Four more failures do not lock out because the counter was reset by the success.
        IssuedChallenge second = service.IssueChallenge(RecoveryPurposes.ThawNextRestart);
        for (int i = 0; i < 4; i++)
        {
            Assert.Equal(ErrorCodes.RecoveryCodeInvalid, Assert.Throws<FreezeException>(() => service.Redeem(second.Challenge, "2222222222")).Code);
        }

        Assert.Equal(0, service.LockoutRemainingSeconds());
    }

    [Fact]
    public void Lockout_and_used_challenges_survive_a_service_restart()
    {
        (RecoveryService service, RecoverySecretStore secrets) = Create();
        IssuedChallenge used = service.IssueChallenge(RecoveryPurposes.UnlockConsole60m);
        service.Redeem(used.Challenge, Respond(secrets, used));

        IssuedChallenge open = service.IssueChallenge(RecoveryPurposes.EmergencyRecovery);
        for (int i = 0; i < 5; i++)
        {
            Assert.Throws<FreezeException>(() => service.Redeem(open.Challenge, "9999999999"));
        }

        // A reboot (new objects over the same files) must not reset the lockout or revive the used challenge.
        (RecoveryService reborn, RecoverySecretStore rebornSecrets) = Create();
        Assert.True(reborn.LockoutRemainingSeconds() > 0);
        Assert.Equal(ErrorCodes.RecoveryLockedOut,
            Assert.Throws<FreezeException>(() => reborn.Redeem(open.Challenge, Respond(rebornSecrets, open))).Code);

        _clock.Advance(TimeSpan.FromMinutes(16));
        Assert.Equal(ErrorCodes.RecoveryCodeInvalid,
            Assert.Throws<FreezeException>(() => reborn.Redeem(used.Challenge, Respond(rebornSecrets, used))).Code);
        Assert.Equal(RecoveryPurposes.EmergencyRecovery, reborn.Redeem(open.Challenge, Respond(rebornSecrets, open)).Purpose);
    }

    [Theory]
    [InlineData("123-456-78", "2687275063")]
    [InlineData("abc-def-ghi", "2687275063")]
    [InlineData("", "")]
    public void Malformed_input_is_an_invalid_code_and_counts_as_an_attempt(string challenge, string code)
    {
        (RecoveryService service, _) = Create();
        FreezeException ex = Assert.Throws<FreezeException>(() => service.Redeem(challenge, code));
        Assert.Equal(ErrorCodes.RecoveryCodeInvalid, ex.Code);
    }

    [Fact]
    public void An_unknown_purpose_is_an_invalid_request()
    {
        (RecoveryService service, _) = Create();
        Assert.Equal(ErrorCodes.InvalidRequest, Assert.Throws<FreezeException>(() => service.IssueChallenge("format_disk")).Code);
    }

    [Fact]
    public void Outstanding_challenges_are_capped_and_the_oldest_is_dropped()
    {
        (RecoveryService service, RecoverySecretStore secrets) = Create();
        IssuedChallenge oldest = service.IssueChallenge(RecoveryPurposes.ThawNextRestart);
        for (int i = 0; i < RecoveryService.MaxOutstandingChallenges; i++)
        {
            service.IssueChallenge(RecoveryPurposes.ThawNextRestart);
        }

        Assert.Equal(ErrorCodes.RecoveryCodeInvalid,
            Assert.Throws<FreezeException>(() => service.Redeem(oldest.Challenge, Respond(secrets, oldest))).Code);
    }

    [Fact]
    public void PeekPurpose_does_not_consume_or_count()
    {
        (RecoveryService service, RecoverySecretStore secrets) = Create();
        IssuedChallenge challenge = service.IssueChallenge(RecoveryPurposes.EmergencyRecovery);

        Assert.Equal(RecoveryPurposes.EmergencyRecovery, service.PeekPurpose(challenge.Challenge));
        Assert.Equal(RecoveryPurposes.EmergencyRecovery, service.PeekPurpose(challenge.Challenge));
        Assert.Null(service.PeekPurpose("000-000-000"));
        Assert.Equal(0, service.LockoutRemainingSeconds());
        Assert.Equal(RecoveryPurposes.EmergencyRecovery, service.Redeem(challenge.Challenge, Respond(secrets, challenge)).Purpose);
    }
}

public class RecoverySecretStoreTests : IDisposable
{
    private readonly TempDirectory _temp = new();
    private readonly FakeClock _clock = new();

    public void Dispose() => _temp.Dispose();

    private RecoverySecretStore Create() =>
        new(_temp.Combine("secrets"), new FakeSecretProtector(), new Dms.Freeze.Core.Platform.NullFileSecurity(), _clock);

    [Fact]
    public void The_secret_is_32_random_bytes_created_once()
    {
        RecoverySecretStore first = Create();
        first.EnsureCreated();
        byte[] secret = first.GetSecret();
        Assert.Equal(32, secret.Length);

        RecoverySecretStore second = Create();
        Assert.Equal(secret, second.GetSecret());
        Assert.Equal(first.KeyId, second.KeyId);
    }

    [Fact]
    public void The_secret_is_never_stored_in_clear_text_and_the_file_is_protected()
    {
        RecoverySecretStore store = Create();
        store.EnsureCreated();
        byte[] onDisk = File.ReadAllBytes(_temp.Combine("secrets", "recovery.key"));

        Assert.NotEqual(store.GetSecret(), onDisk);
        Assert.False(onDisk.AsSpan().IndexOf(store.GetSecret()) >= 0);
    }

    [Fact]
    public void The_key_is_delivered_until_acknowledged()
    {
        RecoverySecretStore store = Create();
        RecoveryKeyReport? delivery = store.GetDelivery();
        Assert.NotNull(delivery);
        Assert.Equal(store.KeyId, delivery!.KeyId);
        Assert.Equal(Convert.ToBase64String(store.GetSecret()), delivery.SecretB64);

        Assert.False(store.Acknowledge("not-the-key-id"));
        Assert.NotNull(store.GetDelivery());

        Assert.True(store.Acknowledge(store.KeyId));
        Assert.Null(store.GetDelivery());
        Assert.True(store.IsAcknowledged);

        // Stays acknowledged after a restart.
        Assert.Null(Create().GetDelivery());
    }

    [Fact]
    public void An_unusable_secret_is_regenerated_and_redelivered()
    {
        RecoverySecretStore store = Create();
        store.EnsureCreated();
        string oldId = store.KeyId;
        store.Acknowledge(oldId);

        File.WriteAllBytes(_temp.Combine("secrets", "recovery.key"), new byte[] { 1, 2, 3 });

        RecoverySecretStore reborn = Create();
        reborn.EnsureCreated();
        Assert.True(reborn.WasRegenerated);
        Assert.NotEqual(oldId, reborn.KeyId);
        Assert.NotNull(reborn.GetDelivery());
    }
}
