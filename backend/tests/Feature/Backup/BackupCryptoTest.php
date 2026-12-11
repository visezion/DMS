<?php

namespace Tests\Feature\Backup;

use App\Integrations\Connectors\Backup\SigV4;
use App\Services\Backup\BackupArchive;
use App\Services\Backup\BackupCrypto;
use RuntimeException;
use Tests\TestCase;

class BackupCryptoTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-crypto-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*') ?: [] as $f) {
            is_dir($f) ? $this->rrmdir($f) : @unlink($f);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function rrmdir(string $d): void
    {
        foreach (glob($d.'/*') ?: [] as $f) {
            is_dir($f) ? $this->rrmdir($f) : @unlink($f);
        }
        @rmdir($d);
    }

    private function plain(int $bytes): string
    {
        $p = $this->dir.'/plain';
        file_put_contents($p, $bytes > 0 ? random_bytes($bytes) : "");

        return $p;
    }

    public function test_round_trip_across_several_chunks_with_a_random_key(): void
    {
        $k = BackupCrypto::generateKeyPair();
        $plain = $this->plain(BackupCrypto::CHUNK * 2 + 123);
        BackupCrypto::encryptFile($plain, $this->dir.'/enc', $k['recipient']);
        BackupCrypto::decryptFile($this->dir.'/enc', $this->dir.'/dec', $k['secret']);

        $this->assertSame(hash_file('sha256', $plain), hash_file('sha256', $this->dir.'/dec'));
        $this->assertSame(3, BackupCrypto::inspect($this->dir.'/enc')['chunks']);
        $this->assertStringNotContainsString(substr((string) file_get_contents($plain), 0, 32), (string) file_get_contents($this->dir.'/enc'));
        $this->assertSame($k['key_id'], BackupCrypto::inspect($this->dir.'/enc')['header']['kid']);
    }

    public function test_an_empty_file_and_an_exact_chunk_multiple_round_trip(): void
    {
        $k = BackupCrypto::generateKeyPair();
        foreach ([0, BackupCrypto::CHUNK] as $size) {
            $plain = $this->plain($size);
            BackupCrypto::encryptFile($plain, $this->dir.'/enc', $k['recipient']);
            BackupCrypto::decryptFile($this->dir.'/enc', $this->dir.'/dec', $k['secret']);
            $this->assertSame(hash_file('sha256', $plain), hash_file('sha256', $this->dir.'/dec'), "size $size");
        }
    }

    public function test_a_passphrase_opens_the_backup_but_only_a_public_key_was_needed_to_make_it(): void
    {
        $r = BackupCrypto::recipientFromPassphrase('correct horse battery staple');
        $this->assertStringStartsWith('dmsr1:', $r['recipient']);
        $this->assertStringNotContainsString('horse', $r['recipient']);
        $plain = $this->plain(5000);
        BackupCrypto::encryptFile($plain, $this->dir.'/enc', $r['recipient']);
        BackupCrypto::decryptFile($this->dir.'/enc', $this->dir.'/dec', 'correct horse battery staple');
        $this->assertSame(hash_file('sha256', $plain), hash_file('sha256', $this->dir.'/dec'));

        $this->expectException(RuntimeException::class);
        BackupCrypto::decryptFile($this->dir.'/enc', $this->dir.'/dec2', 'a different passphrase here');
    }

    public function test_a_short_passphrase_and_a_bad_recipient_are_refused(): void
    {
        $this->assertFalse(BackupCrypto::isValidRecipient('dmsr1:abc'));
        $this->assertFalse(BackupCrypto::isValidRecipient('age1xyz'));
        $this->expectException(RuntimeException::class);
        BackupCrypto::recipientFromPassphrase('short');
    }

    public function test_the_wrong_key_a_flipped_byte_and_a_truncated_file_fail_and_leave_no_plaintext(): void
    {
        $k = BackupCrypto::generateKeyPair();
        $other = BackupCrypto::generateKeyPair();
        $plain = $this->plain(BackupCrypto::CHUNK + 10);
        BackupCrypto::encryptFile($plain, $this->dir.'/enc', $k['recipient']);

        $attempts = [
            'wrong key' => fn () => BackupCrypto::decryptFile($this->dir.'/enc', $this->dir.'/d1', $other['secret']),
            'flipped byte' => function () use ($k) {
                $b = (string) file_get_contents($this->dir.'/enc');
                $b[strlen($b) - 40] = $b[strlen($b) - 40] ^ "\x01";
                file_put_contents($this->dir.'/flip', $b);
                BackupCrypto::decryptFile($this->dir.'/flip', $this->dir.'/d2', $k['secret']);
            },
            'truncated at a chunk boundary' => function () use ($k) {
                $b = (string) file_get_contents($this->dir.'/enc');
                $hl = unpack('N', substr($b, 6, 4))[1];
                file_put_contents($this->dir.'/trunc', substr($b, 0, 10 + $hl + 4 + BackupCrypto::CHUNK + 16));
                BackupCrypto::decryptFile($this->dir.'/trunc', $this->dir.'/d3', $k['secret']);
            },
        ];
        foreach ($attempts as $name => $attempt) {
            try {
                $attempt();
                $this->fail("$name should have failed");
            } catch (RuntimeException) {
                $this->assertTrue(true);
            }
        }
        $this->assertFileDoesNotExist($this->dir.'/d1');
        $this->assertFileDoesNotExist($this->dir.'/d2');
        $this->assertFileDoesNotExist($this->dir.'/d3');
    }

    public function test_archive_round_trip_detects_changes_and_refuses_path_traversal(): void
    {
        file_put_contents($this->dir.'/a.txt', 'alpha');
        file_put_contents($this->dir.'/b.bin', random_bytes(3000));
        $m = BackupArchive::write($this->dir.'/arch', ['x/a.txt' => $this->dir.'/a.txt', 'y/b.bin' => $this->dir.'/b.bin']);
        $this->assertCount(2, $m['files']);
        $out = $this->dir.'/out';
        $r = BackupArchive::read($this->dir.'/arch', $out);
        $this->assertSame(hash('sha256', 'alpha'), $r['files']['x/a.txt']);
        $this->assertSame('alpha', file_get_contents($out.'/x/a.txt'));

        $b = (string) file_get_contents($this->dir.'/arch');
        // Flip one bit: writing a fixed letter left the archive unchanged whenever the random byte already was that letter
        // (1 run in 256; failed the v0.10.4 release run).
        $i = strlen($b) - 10;
        $b[$i] = chr(ord($b[$i]) ^ 0x01);
        file_put_contents($this->dir.'/arch2', $b);
        try {
            BackupArchive::read($this->dir.'/arch2');
            $this->fail('tampered archive accepted');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SHA-256', $e->getMessage());
        }

        $this->expectException(RuntimeException::class);
        BackupArchive::write($this->dir.'/bad', ['../evil' => $this->dir.'/a.txt']);
    }

    public function test_sigv4_matches_the_published_aws_example(): void
    {
        // AWS S3 documentation, "GET Bucket (List Objects)" header-signing example.
        $h = SigV4::sign('GET', 'examplebucket.s3.amazonaws.com', '/', ['max-keys' => '2', 'prefix' => 'J'], hash('sha256', ''), 'us-east-1', 'AKIAIOSFODNN7EXAMPLE', 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY', 1369353600);
        $this->assertStringContainsString('Signature=34b48302e7b5fa45bde8084f4b7868a86f0a534bc59db6670ed5711ef69dc6f7', $h['Authorization']);
        $this->assertSame('20130524T000000Z', $h['x-amz-date']);
    }
}
