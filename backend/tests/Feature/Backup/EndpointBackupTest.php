<?php

namespace Tests\Feature\Backup;

use App\Integrations\Connectors\Backup\SftpClient;
use App\Integrations\Connectors\BackupLocalConnector;
use App\Integrations\Connectors\BackupS3Connector;
use App\Integrations\Connectors\BackupSftpConnector;
use App\Integrations\Contracts\ConnectorContext;
use App\Models\Backup\DeviceBackupKey;
use App\Models\Backup\EndpointBackupPolicy;
use App\Models\Backup\EndpointBackupRun;
use App\Models\Device;
use App\Models\DeviceGroup;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Services\Backup\EndpointBackupService;
use App\Support\OpenSslKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

class EndpointBackupTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const SHA = 'a3b1c2d4e5f60718293a4b5c6d7e8f90a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private function input(array $over = []): array
    {
        return $over + ['name' => 'User data', 'target_type' => 'group', 'target_id' => (string) Str::uuid(), 'paths' => "D:\\Data\nC:\\Users\\Public\\Persistent", 'excludes' => "*.tmp",
            'repository' => 's3:https://s3.example.org/bucket/pcs', 'restic_path' => 'C:\\Program Files\\restic\\restic.exe', 'restic_sha256' => self::SHA, 'interval_hours' => 24, 'keep_last' => 7];
    }

    private function device(): Device
    {
        return Device::query()->create(['id' => (string) Str::uuid(), 'hostname' => 'PC-'.Str::upper(Str::random(5)), 'os_name' => 'Windows 11', 'agent_version' => '2.0.0', 'status' => 'online', 'tags' => []]);
    }

    /** What the agent does on init: its own P-256 key pair; the public key goes back as SPKI base64. */
    private function agentKey(): array
    {
        $pair = OpenSslKeys::generateEc();

        return [$pair, base64_encode(OpenSslKeys::pemToDer(OpenSslKeys::publicPem($pair))), substr(hash('sha256', OpenSslKeys::pemToDer(OpenSslKeys::publicPem($pair))), 0, 16)];
    }

    /** The agent side of dms-backup-v1 (mirrors agent/src/Dms.Agent.Core/Backup/SealedCredentials.cs). */
    private function agentOpen(string $sealed, $private, string $deviceId): string
    {
        [, $kid, $epk, $nonce, $ct, $tag] = explode('.', $sealed);
        $d = fn ($s) => base64_decode(strtr($s, '-_', '+/'));
        $z = openssl_pkey_derive(OpenSslKeys::derToPem($d($epk)), $private, 32);
        $info = 'dms-backup-v1|'.$kid.'|'.strtolower($deviceId).'|restic';

        return (string) openssl_decrypt($d($ct), 'aes-256-gcm', hash_hkdf('sha256', $z, 32, $info, ''), OPENSSL_RAW_DATA, $d($nonce), $d($tag), $info);
    }

    // Cross-implementation vector: the same device key and ids as agent/src/Dms.Agent.Tests/Backup/BackupTests.cs (Php_sealed_vector_opens_in_the_agent).
    public const VECTOR_SPKI = 'MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEkbzzDE7ho5Ulhwxtewa4mqzKLjR2xpj80etlL5vw3yEBs3V85z+x6pMe8Xsgr97MDDT6BV2RTaiSfaDNC1IBNA==';
    public const VECTOR_KID = '9675bb649f27a984';
    public const VECTOR_DEVICE = '0b0d1f4e-5a33-4d0e-9d6c-2a1a11111111';

    public function test_a_blob_sealed_here_can_be_dumped_for_the_agent_test_and_one_sealed_by_the_agent_opens_here(): void
    {
        $key = new DeviceBackupKey(['key_id' => self::VECTOR_KID, 'public_key_b64' => self::VECTOR_SPKI]);
        $sealed = app(EndpointBackupService::class)->seal('{"repository_password":"Interop-Pass-0123456789"}', $key, self::VECTOR_DEVICE);
        if (($out = getenv('DMS_BACKUP_VECTOR_OUT')) !== false && $out !== '') {
            file_put_contents($out, $sealed);
        }
        $this->assertStringStartsWith('v1.'.self::VECTOR_KID.'.', $sealed);

        // Blob produced by the C# agent implementation (BackupSealedCredentials.Seal) for the same key; opens with the matching private key.
        $csharp = getenv('DMS_BACKUP_CSHARP_VECTOR') ?: (string) @file_get_contents(base_path('tests/Fixtures/backup-csharp-vector.txt'));
        if (trim($csharp) === '') {
            $this->markTestSkipped('No C# vector available.');
        }
        $private = openssl_pkey_get_private(self::VECTOR_PRIVATE_PEM);
        $this->assertNotFalse($private);
        $this->assertSame('{"repository_password":"Interop-Pass-0123456789"}', $this->agentOpen(trim($csharp), $private, self::VECTOR_DEVICE));
    }

    public const VECTOR_PRIVATE_PEM = "-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQgIeBmxIDEt4ugXxdJ\nwGGzqT3gMUvjSMKM7JSNo33iKmChRANCAASRvPMMTuGjlSWHDG17BriarMouNHbG\nmPzR62Uvm/DfIQGzdXznP7Hqkx7xeyCv3swMNPoFXZFNqJJ9oM0LUgE0\n-----END PRIVATE KEY-----\n";

    public function test_policies_refuse_system_folders_whole_drives_and_a_missing_binary_hash(): void
    {
        $actor = $this->makeUser(['endpoint_backup.manage']);
        $svc = app(EndpointBackupService::class);
        foreach (['C:\\Windows\\System32', 'c:\\program files\\x', 'C:\\', 'D:', 'relative\\path', 'D:\\a\\..\\b', 'C:\\DMSRecovery'] as $bad) {
            try {
                $svc->createPolicy($this->input(['paths' => $bad]), [], $actor);
                $this->fail("$bad accepted");
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
        foreach ([['restic_sha256' => 'abc'], ['restic_path' => 'C:\\tools\\evil.exe'], ['restic_path' => '..\\restic.exe'], ['repository' => "x\ny"]] as $over) {
            try {
                $svc->createPolicy($this->input($over), [], $actor);
                $this->fail('accepted '.json_encode($over));
            } catch (InvalidArgumentException) {
                $this->assertTrue(true);
            }
        }
        $policy = $svc->createPolicy($this->input(), ['AWS_ACCESS_KEY_ID' => 'k', 'AWS_SECRET_ACCESS_KEY' => 's'], $actor);
        $this->assertCount(2, $policy->paths);
        $this->assertSame(40, strlen($policy->credentials['repository_password']));
        $this->assertStringNotContainsString('AWS_SECRET', (string) json_encode($policy->toArray()), 'credentials are hidden from serialisation');
        $this->assertStringNotContainsString($policy->credentials['repository_password'], (string) \DB::table('endpoint_backup_policies')->value('credentials'), 'stored encrypted');
    }

    public function test_a_device_without_a_key_gets_a_key_exchange_first_then_sealed_credentials(): void
    {
        $actor = $this->makeUser(['endpoint_backup.manage']);
        $svc = app(EndpointBackupService::class);
        $device = $this->device();
        $policy = $svc->createPolicy($this->input(['target_type' => 'device', 'target_id' => $device->id]), ['AWS_SECRET_ACCESS_KEY' => 'topsecret'], $actor);

        $first = $svc->queue($device, $policy, 'run', [], $actor);
        $this->assertSame('init', $first->action);
        $job = DmsJob::query()->find($first->job_id);
        $this->assertSame(['action' => 'init'], $job->payload);

        [$pair, $pub, $kid] = $this->agentKey();
        $run = JobRun::query()->where('job_id', $job->id)->first();
        $run->forceFill(['status' => 'success', 'result_payload' => ['public_key' => $pub, 'key_id' => $kid]])->save();
        $this->assertSame('success', $first->refresh()->status);
        $this->assertSame($kid, DeviceBackupKey::query()->where('device_id', $device->id)->value('key_id'));

        $second = $svc->queue($device, $policy, 'run', [], $actor);
        $this->assertSame('run', $second->action);
        $payload = DmsJob::query()->find($second->job_id)->payload;
        $this->assertSame(self::SHA, $payload['restic_sha256']);
        $this->assertSame(['D:\\Data', 'C:\\Users\\Public\\Persistent'], $payload['paths']);
        $this->assertStringNotContainsString('topsecret', json_encode($payload));
        $this->assertStringNotContainsString($policy->credentials['repository_password'], json_encode($payload));

        $opened = json_decode($this->agentOpen($payload['sealed_credentials'], $pair, $device->id), true);
        $this->assertSame($policy->credentials['repository_password'], $opened['repository_password']);
        $this->assertSame('topsecret', $opened['env']['AWS_SECRET_ACCESS_KEY']);

        // sealed to THIS device only: another device id (or key) cannot open it
        $this->assertSame('', $this->agentOpen($payload['sealed_credentials'], $pair, (string) Str::uuid()));
        [$otherPair] = $this->agentKey();
        $this->assertSame('', @$this->agentOpen($payload['sealed_credentials'], $otherPair, $device->id));

        // once the result is in, the sealed blob is removed from the stored job and the outcome recorded
        JobRun::query()->where('job_id', $second->job_id)->first()->forceFill(['status' => 'success', 'result_payload' => ['snapshot_id' => 'abcd1234', 'files_new' => 3, 'log' => 'x']])->save();
        $this->assertSame('[removed]', DmsJob::query()->find($second->job_id)->payload['sealed_credentials']);
        $this->assertSame('abcd1234', $second->refresh()->result['snapshot_id']);
        $this->assertArrayNotHasKey('log', $second->result);
    }

    public function test_a_restore_request_is_validated_and_goes_to_a_new_folder(): void
    {
        $actor = $this->makeUser(['endpoint_backup.manage']);
        $svc = app(EndpointBackupService::class);
        $device = $this->device();
        $policy = $svc->createPolicy($this->input(['target_type' => 'device', 'target_id' => $device->id]), [], $actor);
        [, $pub, $kid] = $this->agentKey();
        DeviceBackupKey::query()->create(['device_id' => $device->id, 'tenant_id' => $device->tenant_id, 'key_id' => $kid, 'public_key_b64' => $pub]);

        $run = $svc->queue($device, $policy, 'restore', ['snapshot_id' => 'deadbeef', 'include' => 'D:\\Data\\report.docx'], $actor);
        $p = DmsJob::query()->find($run->job_id)->payload;
        $this->assertSame('deadbeef', $p['snapshot_id']);
        $this->assertSame('C:\\DMS-Restore', $p['restore_root']);

        $this->expectException(InvalidArgumentException::class);
        $svc->queue($device, $policy, 'restore', ['snapshot_id' => 'not a hash; rm -rf'], $actor);
    }

    public function test_the_generic_job_endpoint_refuses_backup_jobs_and_the_page_needs_its_permission(): void
    {
        $this->assertTrue(EndpointBackupService::isBackupJobType('backup_run'));
        $this->actingAs($this->makeUser(['backup.manage']))->get(route('admin.backups.endpoints'))->assertForbidden();
        $this->actingAs($this->makeUser(['endpoint_backup.manage']))->get(route('admin.backups.endpoints'))->assertOk()->assertSee('data-endpoint-backup-page', false);
        $this->actingAs($this->makeUser(['endpoint_backup.manage']))->post(route('admin.backups.endpoints.policies.store'), $this->input(['target_id' => DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'G'])->id, 'paths' => 'C:\\Windows']))
            ->assertSessionHas('folder_error');
    }

    public function test_tick_queues_only_due_devices(): void
    {
        $actor = $this->makeUser(['endpoint_backup.manage']);
        $svc = app(EndpointBackupService::class);
        $device = $this->device();
        $svc->createPolicy($this->input(['target_type' => 'device', 'target_id' => $device->id, 'interval_hours' => 24]), [], $actor);

        $this->assertSame(1, $svc->tick());
        $this->assertSame(0, $svc->tick(), 'a queued run is not queued again');
        EndpointBackupRun::query()->update(['status' => 'success', 'created_at' => now()->subHours(30)]);
        $this->assertSame(1, $svc->tick());
        $this->assertSame(1, EndpointBackupPolicy::query()->count());
    }

    // ------------------------------------------------------------------------------------------------ connectors

    public function test_the_local_folder_connector_stores_lists_and_deletes_only_dms_backup_names(): void
    {
        $dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-loc-'.bin2hex(random_bytes(3));
        mkdir($dir);
        file_put_contents($dir.'/src', 'data');
        file_put_contents($dir.'/keep-me.txt', 'x');
        $c = new BackupLocalConnector;
        $ctx = new ConnectorContext('i', null, ['path' => $dir]);

        $this->assertTrue($c->health($ctx)->ok);
        $this->assertTrue($c->put($ctx, $dir.'/src', 'dms-backup-1.dmsb')->ok);
        $this->assertSame(['dms-backup-1.dmsb' => 4], $c->listFiles($ctx));
        $this->assertFalse($c->put($ctx, $dir.'/src', '../escape')->ok);
        $this->assertFalse($c->delete($ctx, 'keep-me.txt')->ok);
        $this->assertFileExists($dir.'/keep-me.txt');
        $this->assertTrue($c->delete($ctx, 'dms-backup-1.dmsb')->ok);
        $this->assertFalse((new BackupLocalConnector)->health(new ConnectorContext('i', null, ['path' => 'relative/dir']))->ok);
        array_map('unlink', glob($dir.'/*'));
        rmdir($dir);
    }

    public function test_the_s3_connector_signs_requests_and_never_puts_the_secret_on_the_wire(): void
    {
        Http::fake(['*' => Http::response('<ListBucketResult><Contents><Key>dms/dms-backup-9.dmsb</Key><Size>12</Size></Contents></ListBucketResult>', 200)]);
        \App\Integrations\Support\SafeUrl::useResolver(fn () => ['203.0.113.10']);
        $f = sys_get_temp_dir().DIRECTORY_SEPARATOR.'dms-s3-'.bin2hex(random_bytes(3));
        file_put_contents($f, 'archive');
        $c = new BackupS3Connector;
        $ctx = new ConnectorContext('i', null, ['endpoint' => 'https://s3.example.org', 'region' => 'eu-west-1', 'bucket' => 'dms-backups', 'prefix' => 'dms/'], ['access_key_id' => 'AKIDEXAMPLE', 'secret_access_key' => 'SECRETKEYVALUE']);

        $this->assertTrue($c->put($ctx, $f, 'dms-backup-9.dmsb')->ok);
        $this->assertSame(['dms-backup-9.dmsb' => 12], $c->listFiles($ctx));
        $this->assertTrue($c->delete($ctx, 'dms-backup-9.dmsb')->ok);
        Http::assertSent(function ($request) {
            return $request->method() === 'PUT' && str_ends_with($request->url(), '/dms-backups/dms/dms-backup-9.dmsb')
                && str_contains($request->header('Authorization')[0], 'Credential=AKIDEXAMPLE/') && ! str_contains(json_encode($request->headers()), 'SECRETKEYVALUE')
                && $request->header('x-amz-content-sha256')[0] === hash('sha256', 'archive');
        });
        $this->assertFalse($c->put($ctx, $f, 'other-file.txt')->ok);
        unlink($f);
        \App\Integrations\Support\SafeUrl::useResolver(null);
    }

    public function test_the_sftp_connector_says_clearly_when_the_optional_library_is_missing(): void
    {
        $c = new BackupSftpConnector(new SftpClient);
        $ctx = new ConnectorContext('i', null, ['host' => 'sftp.example.org', 'port' => 22, 'username' => 'u', 'host_key_sha256' => str_repeat('a', 64), 'directory' => '/b']);
        if (class_exists(\phpseclib4\Net\SFTP::class)) {
            $this->markTestSkipped('phpseclib is installed here.');
        }
        $h = $c->health($ctx);
        $this->assertFalse($h->ok);
        $this->assertStringContainsString('phpseclib', (string) $h->message);
        $this->assertFalse($c->put($ctx, __FILE__, 'dms-backup-1.dmsb')->ok);
        $this->assertContains('backup_target', BackupSftpConnector::manifest()->capabilities);
        $this->assertSame(['password', 'private_key'], BackupSftpConnector::manifest()->secretFields());
    }

    public function test_a_rejected_policy_keeps_the_credential_names_not_the_values_and_shows_the_repository_error_inline(): void
    {
        $group = \App\Models\DeviceGroup::query()->create(['id' => (string) Str::uuid(), 'name' => 'G']);
        $user = $this->makeUser(['endpoint_backup.manage']);
        $input = $this->input(['target_id' => $group->id, 'repository' => 'ftp://bad', 'env_names' => ['AWS_ACCESS_KEY_ID', '', ''], 'env_values' => ['topsecretvalue', '', '']]);

        $this->actingAs($user)->from(route('admin.backups.endpoints'))->post(route('admin.backups.endpoints.policies.store'), $input)->assertSessionHasErrors('repository');
        $html = $this->actingAs($user)->get(route('admin.backups.endpoints'))->assertOk()->getContent();
        $this->assertStringContainsString('value="AWS_ACCESS_KEY_ID"', $html);
        $this->assertStringNotContainsString('topsecretvalue', $html);
        $this->assertStringContainsString('class="ds-error"', $html);
        $this->assertSame(0, EndpointBackupPolicy::query()->count());
    }
}
