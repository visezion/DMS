<?php

namespace Tests\Unit\Protection;

use App\Exceptions\ProtectionException;
use App\Services\Protection\LocalPasswordService;
use App\Services\Protection\RecoveryCodeService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecoveryCodeAndPasswordHashTest extends TestCase
{
    /**
     * The contract's secret: 32 bytes 0x00, 0x01, ..., 0x1F.
     */
    private function contractSecret(): string
    {
        return implode('', array_map('chr', range(0, 31)));
    }

    // ------------------------------------------------------------------------------------------------
    // Recovery codes (contract section 7)
    // ------------------------------------------------------------------------------------------------

    public function test_the_contract_test_vector_produces_2687275063(): void
    {
        $this->assertSame('2687275063', RecoveryCodeService::compute($this->contractSecret(), '123456789', 'thaw_next_restart'));
    }

    public function test_the_intermediate_values_of_the_test_vector_match_the_contract(): void
    {
        $mac = hash_hmac('sha256', 'dmsfz-recovery-v1|123456789|thaw_next_restart', $this->contractSecret());
        $this->assertSame('48689ddb1b2124379df01ae2b6f6eb88376c6d8c3fef65eaefb133b162f7d31b', $mac);

        // first 8 bytes as an unsigned big-endian integer: 5217593732687275063
        $value = '0';
        foreach (str_split(substr(hex2bin($mac), 0, 8)) as $byte) {
            $value = bcadd(bcmul($value, '256', 0), (string) ord($byte), 0);
        }
        $this->assertSame('5217593732687275063', $value);
        $this->assertSame('2687275063', str_pad(bcmod($value, '10000000000'), 10, '0', STR_PAD_LEFT));
    }

    public function test_challenge_separators_are_ignored(): void
    {
        $expected = RecoveryCodeService::compute($this->contractSecret(), '123456789', 'thaw_next_restart');

        $this->assertSame($expected, RecoveryCodeService::compute($this->contractSecret(), '123-456-789', 'thaw_next_restart'));
        $this->assertSame($expected, RecoveryCodeService::compute($this->contractSecret(), ' 123 456 789 ', 'thaw_next_restart'));
    }

    public function test_the_response_depends_on_secret_challenge_and_purpose(): void
    {
        $base = RecoveryCodeService::compute($this->contractSecret(), '123456789', 'thaw_next_restart');

        $this->assertNotSame($base, RecoveryCodeService::compute($this->contractSecret(), '123456780', 'thaw_next_restart'));
        $this->assertNotSame($base, RecoveryCodeService::compute($this->contractSecret(), '123456789', 'unlock_console_60m'));
        $this->assertNotSame($base, RecoveryCodeService::compute($this->contractSecret(), '123456789', 'emergency_recovery'));
        $this->assertNotSame($base, RecoveryCodeService::compute(str_repeat("\x01", 32), '123456789', 'thaw_next_restart'));
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function invalidChallenges(): array
    {
        return ['too short' => ['12345678'], 'too long' => ['1234567890'], 'letters' => ['12345678a'], 'empty' => [''], 'dots' => ['123.456.789']];
    }

    #[DataProvider('invalidChallenges')]
    public function test_challenges_must_be_exactly_nine_digits(string $challenge): void
    {
        $this->expectException(ProtectionException::class);
        RecoveryCodeService::compute($this->contractSecret(), $challenge, 'thaw_next_restart');
    }

    public function test_the_code_is_always_ten_digits_including_leading_zeros(): void
    {
        $leadingZero = 0;
        for ($i = 0; $i < 600; $i++) {
            $code = RecoveryCodeService::compute(random_bytes(32), str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT), 'unlock_console_60m');
            $this->assertMatchesRegularExpression('/^\d{10}$/', $code);
            $leadingZero += $code[0] === '0' ? 1 : 0;
        }
        $this->assertGreaterThan(0, $leadingZero, 'leading zeros must be preserved (about 1 in 10 codes)');
    }

    /**
     * Independent oracle: modular Horner over the eight bytes with native integers (never exceeds 2^63),
     * which equals the unsigned 64-bit value mod 10^10 without bcmath. It also covers values >= 2^63, where a
     * signed unpack('J') would go wrong.
     */
    public function test_the_bcmath_implementation_matches_an_integer_only_oracle_including_values_above_2_pow_63(): void
    {
        $sawHighBit = false;
        for ($i = 0; $i < 400; $i++) {
            $secret = random_bytes(32);
            $challenge = str_pad((string) random_int(0, 999999999), 9, '0', STR_PAD_LEFT);
            $purpose = ['thaw_next_restart', 'unlock_console_60m', 'emergency_recovery'][$i % 3];

            $mac = hash_hmac('sha256', 'dmsfz-recovery-v1|'.$challenge.'|'.$purpose, $secret, true);
            $sawHighBit = $sawHighBit || (ord($mac[0]) & 0x80) !== 0;
            $remainder = 0;
            foreach (str_split(substr($mac, 0, 8)) as $byte) {
                $remainder = ($remainder * 256 + ord($byte)) % 10000000000;
            }

            $this->assertSame(str_pad((string) $remainder, 10, '0', STR_PAD_LEFT), RecoveryCodeService::compute($secret, $challenge, $purpose));
        }
        $this->assertTrue($sawHighBit, 'the sample must include 64-bit values with the top bit set');
    }

    // ------------------------------------------------------------------------------------------------
    // Local console password hash (contract section 7.1)
    // ------------------------------------------------------------------------------------------------

    public function test_the_hash_has_the_contract_format(): void
    {
        $hash = LocalPasswordService::hash('Correct horse battery');

        $this->assertMatchesRegularExpression('#^pbkdf2-sha256\$600000\$[A-Za-z0-9+/]+={0,2}\$[A-Za-z0-9+/]+={0,2}$#', $hash);
        [$algorithm, $iterations, $salt, $key] = explode('$', $hash);
        $this->assertSame('pbkdf2-sha256', $algorithm);
        $this->assertSame('600000', $iterations);
        $this->assertSame(16, strlen(base64_decode($salt, true)), '16-byte salt');
        $this->assertSame(32, strlen(base64_decode($key, true)), '32-byte derived key');
        $this->assertSame($salt, base64_encode(base64_decode($salt, true)), 'standard base64 with padding');
        $this->assertSame($key, base64_encode(base64_decode($key, true)), 'standard base64 with padding');
        $this->assertStringNotContainsString('Correct horse battery', $hash);
    }

    public function test_every_hash_uses_a_fresh_random_salt(): void
    {
        $a = LocalPasswordService::hash('same password');
        $b = LocalPasswordService::hash('same password');

        $this->assertNotSame($a, $b);
        $this->assertTrue(LocalPasswordService::verify('same password', $a));
        $this->assertTrue(LocalPasswordService::verify('same password', $b));
    }

    public function test_pbkdf2_matches_the_rfc_7914_known_answer(): void
    {
        // RFC 7914 section 11: PBKDF2-HMAC-SHA-256, P = "passwd", S = "salt", c = 1; the first 32 of 64 output bytes.
        $hash = LocalPasswordService::hash('passwd', 'salt', 1);
        [, , , $key] = explode('$', $hash);

        $this->assertSame('55ac046e56e3089fec1691c22544b605f94185216dde0465e68b9d57c20dacbc', bin2hex(base64_decode($key, true)));
    }

    public function test_verification_accepts_only_the_right_password(): void
    {
        $hash = LocalPasswordService::hash('S3cret-lab-pass', random_bytes(16), 1000);

        $this->assertTrue(LocalPasswordService::verify('S3cret-lab-pass', $hash));
        $this->assertFalse(LocalPasswordService::verify('s3cret-lab-pass', $hash));
        $this->assertFalse(LocalPasswordService::verify('', $hash));
        $this->assertFalse(LocalPasswordService::verify('S3cret-lab-pass', 'not-a-hash'));
        $this->assertFalse(LocalPasswordService::verify('S3cret-lab-pass', 'bcrypt$10$abc$def'));
        $this->assertFalse(LocalPasswordService::verify('S3cret-lab-pass', 'pbkdf2-sha256$0$AAAA$BBBB'));
    }

    public function test_parse_rejects_malformed_hashes(): void
    {
        $this->assertNull(LocalPasswordService::parse('pbkdf2-sha256$600000$c2FsdA=='));
        $this->assertNull(LocalPasswordService::parse('pbkdf2-sha256$abc$c2FsdA==$aGFzaA=='));
        $this->assertNull(LocalPasswordService::parse('pbkdf2-sha256$600000$%%%$aGFzaA=='));
        $this->assertNull(LocalPasswordService::parse('pbkdf2-sha512$600000$c2FsdA==$aGFzaA=='));
        $this->assertSame(['iterations' => 600000, 'salt' => 'salt', 'key' => 'hash'], LocalPasswordService::parse('pbkdf2-sha256$600000$c2FsdA==$aGFzaA=='));
    }
}
