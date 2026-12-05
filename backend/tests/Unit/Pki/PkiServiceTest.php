<?php

namespace Tests\Unit\Pki;

use App\Models\PkiCertificate;
use App\Services\Pki\PkiKeyStore;
use App\Services\Pki\PkiService;
use App\Services\Pki\SanList;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class PkiServiceTest extends TestCase
{
    use RefreshDatabase;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-pki-test-'.bin2hex(random_bytes(4));
        config(['dms.pki.dir' => $this->dir.'/keys', 'dms.pki.deploy_dir' => $this->dir.'/deploy']);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir.'/*/*') ?: [] as $file) {
            @unlink($file);
        }
        foreach (glob($this->dir.'/*') ?: [] as $path) {
            is_dir($path) ? @rmdir($path) : @unlink($path);
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    private function pki(): PkiService
    {
        return app(PkiService::class);
    }

    private function tmpFile(string $name, string $contents): string
    {
        @mkdir($this->dir, 0700, true);
        $path = $this->dir.DIRECTORY_SEPARATOR.$name;
        file_put_contents($path, $contents);

        return $path;
    }

    /** @return array<string,mixed> */
    private function clientKeyOptions(): array
    {
        $cnf = $this->tmpFile('req.cnf', "[req]\ndistinguished_name=dn\nprompt=no\n[dn]\nCN=x\n");

        return ['config' => $cnf, 'private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1', 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
    }

    public function test_chain_is_valid_and_server_certificate_has_the_requested_sans(): void
    {
        $parts = $this->pki()->initialiseCa('Acme School');
        $server = $this->pki()->issueServerCertificate(['https://dms.acme.test', '10.20.30.40', 'dms']);

        $this->assertSame('root', $parts['root']->kind);
        $parsed = openssl_x509_parse($server->certificate_pem);
        $san = $parsed['extensions']['subjectAltName'];
        $this->assertStringContainsString('DNS:dms.acme.test', $san);
        $this->assertStringContainsString('IP Address:10.20.30.40', $san);
        $this->assertStringContainsString('DNS:dms', $san);
        $this->assertStringContainsString('TLS Web Server Authentication', $parsed['extensions']['extendedKeyUsage']);
        $this->assertStringContainsString('CA:FALSE', $parsed['extensions']['basicConstraints']);

        $rootFile = $this->tmpFile('root.pem', $this->pki()->rootPem());
        $interFile = $this->tmpFile('inter.pem', $this->pki()->issuingCa()->certificate_pem);
        $this->assertTrue(openssl_x509_checkpurpose($server->certificate_pem, X509_PURPOSE_SSL_SERVER, [$rootFile], $interFile));
        // without the intermediate the chain is incomplete
        $this->assertNotTrue(@openssl_x509_checkpurpose($server->certificate_pem, X509_PURPOSE_SSL_SERVER, [$rootFile]));

        $details = openssl_pkey_get_details(openssl_pkey_get_public($server->certificate_pem));
        $this->assertSame('prime256v1', $details['ec']['curve_name']);

        $root = openssl_x509_parse($parts['root']->certificate_pem);
        $this->assertStringContainsString('pathlen:1', $root['extensions']['basicConstraints']);
        $this->assertStringContainsString('pathlen:0', openssl_x509_parse($parts['intermediate']->certificate_pem)['extensions']['basicConstraints']);

        $deploy = $this->pki()->deployDirectory();
        $this->assertFileExists($deploy.'/fullchain.pem');
        $this->assertFileExists($deploy.'/privkey.pem');
        $this->assertSame(2, substr_count((string) file_get_contents($deploy.'/ca-chain.pem'), 'BEGIN CERTIFICATE'));
        $this->assertSame($this->pki()->rootPem(), file_get_contents($deploy.'/ca.pem'));
        $this->assertSame(2, substr_count((string) file_get_contents($deploy.'/fullchain.pem'), 'BEGIN CERTIFICATE'));
    }

    public function test_private_keys_are_encrypted_at_rest(): void
    {
        $this->pki()->initialiseCa('Acme');
        $this->pki()->issueServerCertificate('dms.acme.test');

        $store = app(PkiKeyStore::class);
        $files = glob($store->directory().'/*.key.enc');
        $this->assertCount(3, $files); // root, issuing, server
        foreach ($files as $file) {
            $contents = (string) file_get_contents($file);
            $this->assertStringStartsWith('enc1:', $contents);
            $this->assertStringNotContainsString('PRIVATE KEY', $contents);
            if (DIRECTORY_SEPARATOR === '/') {
                $this->assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
            }
        }
        $issuing = $this->pki()->issuingCa();
        $this->assertStringContainsString('PRIVATE KEY', (string) $store->get($issuing->key_file));
        $this->assertNull($store->get('missing.key.enc'));
        $this->expectException(\RuntimeException::class);
        $store->get('../evil');
    }

    public function test_renewal_happens_only_inside_the_window(): void
    {
        $this->pki()->initialiseCa('Acme');
        $first = $this->pki()->issueServerCertificate(['dms.acme.test', '192.168.1.5']);

        $this->assertSame([], $this->pki()->renewDue());
        $this->assertSame([], $this->pki()->status()['warnings']);

        $first->forceFill(['not_after' => now()->addDays(5)])->save();
        $this->assertNotEmpty($this->pki()->status()['warnings']);
        $log = $this->pki()->renewDue();
        $this->assertCount(1, $log);

        $second = $this->pki()->serverCertificate();
        $this->assertNotSame($first->id, $second->id);
        $this->assertSame('superseded', $first->fresh()->status);
        $this->assertNull($first->fresh()->key_file);
        $this->assertEqualsCanonicalizing(['dms.acme.test', '192.168.1.5'], $second->sans);
    }

    public function test_device_certificate_is_issued_from_a_csr_only_with_the_device_cn(): void
    {
        $this->pki()->initialiseCa('Acme');
        $opts = $this->clientKeyOptions();
        $key = openssl_pkey_new($opts);
        openssl_csr_export(openssl_csr_new(['commonName' => 'dev-123'], $key, $opts), $csr);

        $issued = $this->pki()->issueDeviceCertificate('dev-123', $csr);
        $parsed = openssl_x509_parse($issued['certificate_pem']);
        $this->assertStringContainsString('TLS Web Client Authentication', $parsed['extensions']['extendedKeyUsage']);
        $this->assertStringContainsString('URI:urn:dms:device:dev-123', $parsed['extensions']['subjectAltName']);
        $rootFile = $this->tmpFile('root.pem', $this->pki()->rootPem());
        $interFile = $this->tmpFile('inter.pem', $this->pki()->issuingCa()->certificate_pem);
        $this->assertTrue(openssl_x509_checkpurpose($issued['certificate_pem'], X509_PURPOSE_SSL_CLIENT, [$rootFile], $interFile));

        // a second issuance supersedes the first; revocation flips the inventory
        $this->pki()->issueDeviceCertificate('dev-123', $csr);
        $this->assertSame(1, PkiCertificate::query()->where('kind', 'device')->where('status', 'active')->count());
        $this->assertSame(1, $this->pki()->revokeDevice('dev-123', 'lost'));

        $this->expectException(InvalidArgumentException::class);
        $this->pki()->issueDeviceCertificate('someone-else', $csr);
    }

    public function test_leaf_certificates_never_outlive_the_issuing_ca_and_an_expired_ca_cannot_sign(): void
    {
        $this->pki()->initialiseCa('Acme');
        $opts = $this->clientKeyOptions();
        $key = openssl_pkey_new($opts);
        openssl_csr_export(openssl_csr_new(['commonName' => 'dev-9'], $key, $opts), $csr);

        $ca = $this->pki()->issuingCa();
        // pretend the CA has ~10 days left: only the DB record is consulted for the cap
        $ca->forceFill(['not_after' => now()->addDays(10)->addHour()])->save();
        $issued = $this->pki()->issueDeviceCertificate('dev-9', $csr);
        $leafEnd = openssl_x509_parse($issued['certificate_pem'])['validTo_time_t'];
        $this->assertLessThanOrEqual(now()->addDays(11)->getTimestamp(), $leafEnd);

        $ca->forceFill(['not_after' => now()->subDay()])->save();
        $this->expectException(\RuntimeException::class);
        $this->pki()->issueDeviceCertificate('dev-9', $csr);
    }

    public function test_device_csr_with_extra_subject_fields_is_refused(): void
    {
        $this->pki()->initialiseCa('Acme');
        $opts = $this->clientKeyOptions();
        $key = openssl_pkey_new($opts);
        openssl_csr_export(openssl_csr_new(['commonName' => 'dev-1', 'organizationName' => 'Evil'], $key, $opts), $csr);
        $this->expectException(InvalidArgumentException::class);
        $this->pki()->issueDeviceCertificate('dev-1', $csr);
    }

    public function test_imported_ca_must_match_its_key_and_is_stored_encrypted(): void
    {
        $source = $this->pki()->initialiseCa('Source');
        $store = app(PkiKeyStore::class);
        $issuingKey = (string) $store->get($source['intermediate']->key_file);
        $certPem = $source['intermediate']->certificate_pem;
        $rootPem = $source['root']->certificate_pem;
        PkiCertificate::query()->delete();

        $opts = $this->clientKeyOptions();
        $other = openssl_pkey_new($opts);
        openssl_pkey_export($other, $otherPem, null, $opts);
        try {
            $this->pki()->importCa($certPem, $otherPem);
            $this->fail('mismatched key accepted');
        } catch (InvalidArgumentException) {
            $this->assertNull($this->pki()->issuingCa());
        }

        $imported = $this->pki()->importCa($certPem, $issuingKey, null, $rootPem);
        $this->assertSame('intermediate', $imported->kind);
        $this->assertNotNull($this->pki()->root());
        $server = $this->pki()->issueServerCertificate('imported.test');
        $this->assertStringContainsString('DNS:imported.test', openssl_x509_parse($server->certificate_pem)['extensions']['subjectAltName']);

        PkiCertificate::query()->delete();
        $this->expectException(InvalidArgumentException::class); // a leaf is not a CA
        $this->pki()->importCa($server->certificate_pem, $issuingKey);
    }

    public function test_root_key_export_and_discard(): void
    {
        $this->pki()->initialiseCa('Acme');
        $this->assertTrue($this->pki()->rootKeyAvailable());
        $exported = $this->pki()->exportRootKey('a long passphrase!');
        $this->assertStringContainsString('ENCRYPTED PRIVATE KEY', $exported);
        $this->assertNotFalse(openssl_pkey_get_private($exported, 'a long passphrase!'));

        $this->pki()->discardRootKey();
        $this->assertFalse($this->pki()->rootKeyAvailable());
        $this->assertNotNull($this->pki()->issuingCa()); // issuing CA keeps working
        $this->expectException(\RuntimeException::class);
        $this->pki()->rotateIssuingCa();
    }

    public function test_rotating_the_issuing_ca_keeps_the_root(): void
    {
        $this->pki()->initialiseCa('Acme');
        $old = $this->pki()->issuingCa();
        $new = $this->pki()->rotateIssuingCa();
        $this->assertNotSame($old->id, $new->id);
        $this->assertSame('superseded', $old->fresh()->status);
        $this->pki()->issueServerCertificate('dms.acme.test');
        $rootFile = $this->tmpFile('root.pem', $this->pki()->rootPem());
        $interFile = $this->tmpFile('inter.pem', $new->certificate_pem);
        $this->assertTrue(openssl_x509_checkpurpose($this->pki()->serverCertificate()->certificate_pem, X509_PURPOSE_SSL_SERVER, [$rootFile], $interFile));
    }

    public function test_san_list_validation(): void
    {
        $this->assertSame([['type' => 'DNS', 'value' => 'a.example'], ['type' => 'IP', 'value' => '10.0.0.1']], SanList::parse("A.example, 10.0.0.1\nhttps://a.example/"));
        foreach (['', 'bad_host', 'x:y', "evil\nsubjectAltName=DNS:x", 'https://u:p@a.example', 'https://a.example/path', 'ftp://a.example', '-a.example'] as $bad) {
            try {
                SanList::parse($bad);
                $this->fail("accepted: {$bad}");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
