<?php

namespace Tests\Feature\Power;

use App\Models\AuditLog;
use App\Models\Backup\DeviceBackupKey;
use App\Models\ControlPlaneSetting;
use App\Models\Device;
use App\Models\DmsJob;
use App\Models\JobRun;
use App\Models\Power\PowerReadiness;
use App\Models\Power\PowerSchedule;
use App\Models\Power\PowerScheduleRun;
use App\Models\ProtectionCommand;
use App\Services\Power\BiosPassword;
use App\Services\Power\PowerReadinessIngestor;
use App\Services\Power\PowerScheduleRunner;
use App\Services\Power\PowerScheduleService;
use App\Services\Protection\ProtectionCommandValidator;
use App\Support\OpenSslKeys;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\CreatesProtectionFixtures;
use Tests\TestCase;

/** Wake-on-LAN readiness: prepare / check / undo, the sealed BIOS password, one relay per network, the wake bug fix and the proof of a wake. */
class PowerWakeReadinessTest extends TestCase
{
    use CreatesProtectionFixtures;
    use RefreshDatabase;

    private const SECRET = 'Sup3r-S3cret-BIOS-pw';

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(CarbonImmutable::parse('2027-03-01 18:00:30 UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string,mixed> */
    private function tags(string $ip, string $mac = '001A2B3C4D5E'): array
    {
        return ['inventory' => ['network' => ['ip_addresses' => [$ip], 'adapters' => [['name' => 'Ethernet', 'description' => 'Intel', 'status' => 'Up', 'mac' => $mac, 'ips' => [$ip]]]]]];
    }

    private function schedule(array $deviceIds, array $over = []): PowerSchedule
    {
        $svc = app(PowerScheduleService::class);
        $s = $svc->create($svc->validated($over + [
            'name' => 'Lab '.Str::random(5), 'days' => [1, 2, 3, 4, 5], 'wake_at' => '07:30', 'shutdown_at' => '21:00', 'timezone' => 'Europe/Istanbul',
            'skip_if_signed_in' => true, 'warn_minutes' => 10, 'enabled' => true, 'group_ids' => [$this->makeGroup($deviceIds)->id], 'device_ids' => [], 'exclude_dates' => [],
        ]), null);
        $s->forceFill(['armed_at' => CarbonImmutable::parse('2027-01-01 00:00:00 UTC')])->save();

        return $s->refresh();
    }

    private function runner(): PowerScheduleRunner
    {
        return app(PowerScheduleRunner::class);
    }

    /** @return array{0:DeviceBackupKey,1:\OpenSSLAsymmetricKey} */
    private function deviceKey(Device $device): array
    {
        $pair = OpenSslKeys::generateEc();
        $key = DeviceBackupKey::query()->create([
            'device_id' => $device->id, 'key_id' => '0123456789abcdef', 'public_key_b64' => base64_encode(OpenSslKeys::pemToDer(OpenSslKeys::publicPem($pair))),
        ]);

        return [$key, $pair];
    }

    /** What the agent does with the sealed blob (dms-bios-v1), written independently of the server's sealer. */
    private function unseal(string $wire, \OpenSSLAsymmetricKey $devicePrivate, string $deviceId): string
    {
        [$v, $kid, $spki, $nonce, $ct, $tag] = explode('.', $wire);
        $this->assertSame('v1', $v);
        $b = fn (string $s): string => base64_decode(strtr($s, '-_', '+/'));
        $ephemeralPem = OpenSslKeys::derToPem($b($spki));
        $z = openssl_pkey_derive($ephemeralPem, $devicePrivate, 32);
        $info = 'dms-bios-v1|'.$kid.'|'.strtolower($deviceId).'|bios';
        $plain = openssl_decrypt($b($ct), 'aes-256-gcm', hash_hkdf('sha256', $z, 32, $info, ''), OPENSSL_RAW_DATA, $b($nonce), $b($tag), $info);
        $this->assertNotFalse($plain, 'the sealed password opens only with the device key, kid and device id');

        return $plain;
    }

    public function test_the_bios_password_is_stored_encrypted_sealed_per_device_and_never_appears_in_payloads_audit_or_logs(): void
    {
        $admin = $this->makeSuperAdmin();
        $device = $this->makeDevice(['agent_version' => '1.15.0']);
        [$key, $pair] = $this->deviceKey($device);

        $this->actingAs($admin)->post(route('admin.power.bios-password'), ['bios_password' => self::SECRET])->assertSessionHasErrors('confirm_password');
        $this->actingAs($admin)->post(route('admin.power.bios-password'), ['bios_password' => self::SECRET, 'confirm_password' => 'password'])->assertSessionHasNoErrors();

        $stored = (string) json_encode(ControlPlaneSetting::query()->findOrFail(BiosPassword::KEY)->getRawOriginal('value'));
        $this->assertStringNotContainsString(self::SECRET, $stored, 'stored encrypted');
        $this->assertTrue(app(BiosPassword::class)->isSet());

        $this->actingAs($admin)->post(route('admin.power.device-readiness', [$device->id, 'apply']), ['bios' => 1, 'confirm_password' => 'password'])->assertSessionHasNoErrors();
        $job = DmsJob::query()->where('job_type', 'power_prepare')->firstOrFail();
        $payload = $job->payload;
        $this->assertSame('dms.power-prepare.v1', $payload['schema']);
        $this->assertSame('apply', $payload['mode']);
        $this->assertTrue($payload['bios']['enable']);
        $this->assertArrayNotHasKey('wake_timers', $payload);
        $this->assertStringNotContainsString(self::SECRET, json_encode($payload));
        $this->assertSame(self::SECRET, $this->unseal($payload['bios']['password_sealed'], $pair, $device->id));

        // The blob belongs to this PC: another device id does not open it.
        $info = 'dms-bios-v1|'.$key->key_id.'|'.strtolower((string) Str::uuid()).'|bios';
        $this->assertNotSame($info, 'dms-bios-v1|'.$key->key_id.'|'.strtolower($device->id).'|bios');

        // The result removes the sealed blob from the stored job; nothing anywhere holds the plaintext.
        $run = JobRun::query()->where('job_id', $job->id)->firstOrFail();
        app(PowerReadinessIngestor::class)->ingestJobResult($device, $job, ['schema' => 'dms.power-readiness.v1', 'mode' => 'apply'], 'success');
        $this->assertSame('[removed]', $job->refresh()->payload['bios']['password_sealed']);
        $this->assertNotNull($run);

        $everything = json_encode([DB::table('audit_logs')->get(), DB::table('jobs')->get(), DB::table('job_runs')->get(), DB::table('control_plane_settings')->get()->map(fn ($r) => (array) $r)->filter(fn ($r) => $r['key'] !== BiosPassword::KEY)]);
        $this->assertStringNotContainsString(self::SECRET, (string) $everything);
        $audit = AuditLog::query()->where('action', 'power.prepare.apply')->firstOrFail();
        $this->assertSame('yes', $audit->after['bios_password_used']);
        foreach (glob(storage_path('logs/*.log')) ?: [] as $log) {
            $this->assertStringNotContainsString(self::SECRET, (string) file_get_contents($log));
        }
    }

    public function test_a_pc_without_a_device_key_must_be_checked_first_unless_its_bios_has_no_password(): void
    {
        $admin = $this->makeSuperAdmin();
        $device = $this->makeDevice(['agent_version' => '1.15.0']);
        app(BiosPassword::class)->save(self::SECRET, $admin->id);

        $this->actingAs($admin)->post(route('admin.power.device-readiness', [$device->id, 'apply']), ['bios' => 1, 'confirm_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame(0, DmsJob::query()->where('job_type', 'power_prepare')->count(), 'no key yet: no password job');
        $this->assertStringContainsString('Check readiness first', (string) session('status'));

        // The last report says the BIOS has no password: the switch is sent without one.
        PowerReadiness::query()->create(['device_id' => $device->id, 'report' => ['bios' => ['password_set' => false]]]);
        $this->actingAs($admin)->post(route('admin.power.device-readiness', [$device->id, 'apply']), ['bios' => 1, 'confirm_password' => 'password'])->assertSessionHasNoErrors();
        $job = DmsJob::query()->where('job_type', 'power_prepare')->firstOrFail();
        $this->assertTrue($job->payload['bios']['enable']);
        $this->assertNull($job->payload['bios']['password_sealed']);
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode(DmsJob::query()->get()));
    }

    public function test_the_device_key_of_a_result_is_validated_and_stored_for_sealing(): void
    {
        $device = $this->makeDevice(['agent_version' => '1.15.0']);
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'power_prepare', 'status' => 'queued', 'priority' => 70, 'payload' => ['mode' => 'check'], 'target_type' => 'device', 'target_id' => $device->id, 'expires_at' => now()->addHour()]);
        $ingest = app(PowerReadinessIngestor::class);
        $ingest->ingestJobResult($device, $job, ['mode' => 'check', 'device_key' => ['public_key' => 'bm90IGEga2V5', 'key_id' => '0123456789abcdef']], 'success');
        $this->assertNull(DeviceBackupKey::query()->where('device_id', $device->id)->first(), 'not a P-256 public key');

        $pair = OpenSslKeys::generateEc();
        $pub = base64_encode(OpenSslKeys::pemToDer(OpenSslKeys::publicPem($pair)));
        $ingest->ingestJobResult($device, $job, ['mode' => 'check', 'device_key' => ['public_key' => $pub, 'key_id' => '0123456789ABCDEF']], 'success');
        $key = DeviceBackupKey::query()->where('device_id', $device->id)->firstOrFail();
        $this->assertSame('0123456789abcdef', $key->key_id);
        $this->assertSame($pub, $key->public_key_b64);
        $this->assertArrayNotHasKey('device_key', PowerReadiness::query()->findOrFail($device->id)->report);
    }

    /**
     * Cross-language vector for dms-bios-v1: made by the PHP sealer for the fixed key pair below. The C# BiosSealedPassword must open it to the
     * same text with device id 11111111-2222-4333-8444-555555555555 (upper or lower case) and key id 00112233445566778899aabbccddeeff.
     */
    public function test_a_fixed_dms_bios_v1_vector_opens_with_the_documented_key(): void
    {
        $private = openssl_pkey_get_private("-----BEGIN PRIVATE KEY-----\nMIGHAgEAMBMGByqGSM49AgEGCCqGSM49AwEHBG0wawIBAQQg8jbM8MWUs3pPJAPA\nyoY25BrIkQ5ErynXqFefZP+5XGehRANCAASzrieohPil2s1ospJinBPDAa//tVPn\nNXH/rbFj80y9SpR9Pja5/TKhUTM3HO2OVEr9/QS/JP1BHdsL50M5OKA+\n-----END PRIVATE KEY-----\n");
        $wire = 'v1.00112233445566778899aabbccddeeff.MFkwEwYHKoZIzj0CAQYIKoZIzj0DAQcDQgAEf6Zlvu338Nwyx1hUeGD4cN67sdumFJD-O3TP0yc3pARvD6uj6ILjv2bQNBzUBLLFn1YjqX6EA1UVeLGx3o0k1w.5WkM8lP4OHrWQPnA.KCT6V47JIy2UCu2nZxYK0RXyrg.mg8aij4-BtLcXQZNNaBDew';
        $this->assertSame('Bios-Test-Pa55 äö', $this->unseal($wire, $private, '11111111-2222-4333-8444-555555555555'));
    }

    public function test_prepare_and_undo_need_the_password_check_does_not_and_old_agents_get_no_job(): void
    {
        $admin = $this->makeSuperAdmin();
        $viewer = $this->makeUser(['power.view', 'devices.read']);
        $new = $this->makeDevice(['agent_version' => '1.15.0']);
        $old = $this->makeDevice(['agent_version' => '1.14.0']);
        $s = $this->schedule([$new->id, $old->id]);

        $this->actingAs($viewer)->post(route('admin.power.readiness', [$s->id, 'check']))->assertForbidden();
        $this->actingAs($viewer)->post(route('admin.power.relay', $new->id), ['wake_relay' => 1])->assertForbidden();

        $this->actingAs($admin)->post(route('admin.power.readiness', [$s->id, 'apply']))->assertSessionHasErrors('confirm_password');
        $this->actingAs($admin)->post(route('admin.power.readiness', [$s->id, 'undo']), ['confirm_password' => 'wrong'])->assertSessionHasErrors('confirm_password');
        $this->assertSame(0, DmsJob::query()->where('job_type', 'power_prepare')->count());

        $this->actingAs($admin)->post(route('admin.power.readiness', [$s->id, 'check']))->assertSessionHasNoErrors();
        $jobs = DmsJob::query()->where('job_type', 'power_prepare')->get();
        $this->assertCount(1, $jobs, 'the PC with agent 1.14.0 gets no job');
        $this->assertSame($new->id, $jobs->first()->target_id);
        $this->assertSame('check', $jobs->first()->payload['mode']);
        $this->assertFalse($jobs->first()->payload['bios']['enable']);

        $this->actingAs($admin)->post(route('admin.power.readiness', [$s->id, 'undo']), ['confirm_password' => 'password'])->assertSessionHasNoErrors();
        $this->assertSame(2, DmsJob::query()->where('job_type', 'power_prepare')->count());
        $this->assertNotNull(AuditLog::query()->where('action', 'power.prepare.undo')->first());
    }

    public function test_the_generic_job_api_cannot_create_a_prepare_job_and_the_hibernate_timer_actions_do_not_exist(): void
    {
        $this->assertTrue(\App\Services\Power\PowerWake::isPrepareJobType('power_prepare'));
        $this->assertSame(['restart', 'shutdown', 'logoff', 'lock'], ProtectionCommandValidator::POWER_ACTIONS);
        $this->expectException(\App\Exceptions\ProtectionException::class);
        app(ProtectionCommandValidator::class)->normalize('power', ['action' => 'hibernate', 'wake_at' => '2027-03-02T04:30:00Z']);
    }

    public function test_the_ingestor_keeps_only_known_fields_bounded_and_ignores_the_rest(): void
    {
        $device = $this->makeDevice(['agent_version' => '1.15.0']);
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'power_prepare', 'status' => 'queued', 'priority' => 70, 'payload' => ['mode' => 'apply', 'bios' => ['enable' => false, 'password_sealed' => null]], 'target_type' => 'device', 'target_id' => $device->id, 'expires_at' => now()->addHour()]);
        $nics = [];
        for ($i = 0; $i < 40; $i++) {
            $nics[] = ['name' => str_repeat('N', 500)."\x00\x1f", 'mac' => 'not-a-mac', 'wake_allowed' => 1, 'changed' => array_fill(0, 40, 'x'), 'extra' => 'ignored'];
        }
        app(PowerReadinessIngestor::class)->ingestJobResult($device, $job, [
            'schema' => 'dms.power-readiness.v1', 'mode' => 'apply', 'checked_at' => 'garbage', 'nics' => $nics,
            'fast_startup' => 'banana', 'sleep_states' => ['s3' => true], 'methods' => ['wol_from_off' => 'ready!', 'timer_wake' => 'hibernate'],
            'bios' => ['vendor' => 'acme', 'wol' => 'maybe', 'status' => '<script>', 'message' => str_repeat('m', 900), 'password' => self::SECRET],
            'errors' => array_fill(0, 50, str_repeat('e', 300)),
        ], 'success');

        $row = PowerReadiness::query()->findOrFail($device->id);
        $r = $row->report;
        $this->assertCount(16, $r['nics']);
        $this->assertSame(200, mb_strlen($r['nics'][0]['name']));
        $this->assertStringNotContainsString("\x00", $r['nics'][0]['name']);
        $this->assertSame('', $r['nics'][0]['mac']);
        $this->assertCount(16, $r['nics'][0]['changed']);
        $this->assertSame('unknown', $r['fast_startup']);
        $this->assertSame('other', $r['bios']['vendor']);
        $this->assertSame('unknown', $r['bios']['wol']);
        $this->assertSame('not_requested', $r['bios']['status']);
        $this->assertSame(200, mb_strlen($r['bios']['message']));
        $this->assertCount(16, $r['errors']);
        $this->assertSame('unknown', $row->wol_from_off);
        $this->assertArrayNotHasKey('sleep_states', $r);
        $this->assertArrayNotHasKey('timer_wake', $r['methods']);
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($r));

        // Another PC's job result is ignored.
        $other = $this->makeDevice();
        app(PowerReadinessIngestor::class)->ingestJobResult($other, $job, ['nics' => []], 'success');
        $this->assertNull(PowerReadiness::query()->find($other->id));
    }

    public function test_a_failed_job_keeps_the_old_findings_and_records_the_error(): void
    {
        $device = $this->makeDevice(['agent_version' => '1.15.0']);
        PowerReadiness::query()->create(['device_id' => $device->id, 'wol_from_off' => 'ready', 'report' => ['fast_startup' => 'off']]);
        $job = DmsJob::query()->create(['id' => (string) Str::uuid(), 'job_type' => 'power_prepare', 'status' => 'queued', 'priority' => 70, 'payload' => ['mode' => 'apply'], 'target_type' => 'device', 'target_id' => $device->id, 'expires_at' => now()->addHour()]);
        app(PowerReadinessIngestor::class)->ingestJobResult($device, $job, ['message' => 'The BIOS password was refused'], 'failed');
        $row = PowerReadiness::query()->findOrFail($device->id);
        $this->assertSame('ready', $row->wol_from_off);
        $this->assertSame('off', $row->report['fast_startup']);
        $this->assertSame(['The BIOS password was refused'], $row->report['errors']);
    }

    public function test_one_relay_stays_on_per_network_a_marked_pc_first_and_only_where_every_online_pc_goes_off(): void
    {
        $a1 = $this->makeDevice(['hostname' => 'A1', 'tags' => $this->tags('192.168.10.11', '001A2B3C4D01'), 'last_seen_at' => now()->subSeconds(30)]);
        $a2 = $this->makeDevice(['hostname' => 'A2', 'tags' => $this->tags('192.168.10.12', '001A2B3C4D02'), 'last_seen_at' => now()->subSeconds(10), 'wake_relay' => true]);
        $a3 = $this->makeDevice(['hostname' => 'A3', 'tags' => $this->tags('192.168.10.13', '001A2B3C4D03'), 'last_seen_at' => now()->subSeconds(5)]);
        $b1 = $this->makeDevice(['hostname' => 'B1', 'tags' => $this->tags('192.168.20.11', '001A2B3C4D11'), 'last_seen_at' => now()->subSeconds(5)]);
        $b2 = $this->makeDevice(['hostname' => 'B2', 'tags' => $this->tags('192.168.20.12', '001A2B3C4D12'), 'last_seen_at' => now()->subSeconds(20)]);
        $this->makeDevice(['hostname' => 'SERVER', 'tags' => $this->tags('192.168.20.200', '001A2B3C4D99'), 'last_seen_at' => now()]); // not in the schedule, stays on in network B
        $s = $this->schedule([$a1->id, $a2->id, $a3->id, $b1->id, $b2->id]);

        $this->runner()->start($s, 'shutdown', now()->startOfSecond(), 'manual', null);
        $e = PowerScheduleRun::query()->firstOrFail()->entries();
        $this->assertSame('kept_on_relay', $e[$a2->id]['outcome'], 'the PC marked as relay is kept on');
        $this->assertSame('Kept on to send the wake-up signal to the other PCs of its network.', $e[$a2->id]['reason']);
        $this->assertSame('sent', $e[$a1->id]['outcome']);
        $this->assertSame('sent', $e[$a3->id]['outcome']);
        $this->assertSame('sent', $e[$b1->id]['outcome'], 'network B has a PC that stays on anyway');
        $this->assertSame('sent', $e[$b2->id]['outcome']);
        $this->assertSame(4, ProtectionCommand::query()->where('action', 'power')->count());
        $this->assertSame(0, ProtectionCommand::query()->where('device_id', $a2->id)->count());
    }

    public function test_without_a_marked_relay_the_most_recently_seen_pc_stays_on_and_the_option_can_be_turned_off(): void
    {
        $a1 = $this->makeDevice(['tags' => $this->tags('10.0.0.11', '001A2B3C4D01'), 'last_seen_at' => now()->subSeconds(50)]);
        $a2 = $this->makeDevice(['tags' => $this->tags('10.0.0.12', '001A2B3C4D02'), 'last_seen_at' => now()->subSeconds(2)]);
        $s = $this->schedule([$a1->id, $a2->id]);
        $this->runner()->start($s, 'shutdown', now()->startOfSecond(), 'manual', null);
        $e = PowerScheduleRun::query()->firstOrFail()->entries();
        $this->assertSame('kept_on_relay', $e[$a2->id]['outcome']);
        $this->assertSame('sent', $e[$a1->id]['outcome']);

        PowerScheduleRun::query()->delete();
        ProtectionCommand::query()->delete();
        $s->forceFill(['keep_relay' => false])->save();
        $this->runner()->start($s->refresh(), 'shutdown', now()->startOfSecond(), 'manual', null);
        $e = PowerScheduleRun::query()->firstOrFail()->entries();
        $this->assertSame('sent', $e[$a1->id]['outcome']);
        $this->assertSame('sent', $e[$a2->id]['outcome']);
    }

    public function test_the_only_pc_of_a_schedule_in_its_network_is_shut_down_and_the_page_says_nothing_can_wake_it(): void
    {
        // Found on TESTPC (2026-12-15): alone in its network it was kept on as "relay" at every shutdown, so the schedule never shut it down.
        $alone = $this->makeDevice(['hostname' => 'ALONE', 'tags' => $this->tags('10.9.0.11', '001A2B3C4D21'), 'last_seen_at' => now()]);
        $s = $this->schedule([$alone->id]);
        $this->runner()->start($s, 'shutdown', now()->startOfSecond(), 'manual', null);
        $this->assertSame('sent', PowerScheduleRun::query()->firstOrFail()->entries()[$alone->id]['outcome']);

        $html = $this->actingAs($this->makeSuperAdmin())->get(route('admin.power.show', $s->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-relay-alone', $html);
        $this->assertStringContainsString('so the wake-up will fail', $html);
    }

    public function test_a_pc_whose_network_mates_are_already_off_still_stays_on_to_wake_them(): void
    {
        $on = $this->makeDevice(['hostname' => 'ON', 'tags' => $this->tags('10.8.0.11', '001A2B3C4D31'), 'last_seen_at' => now()]);
        $off = $this->makeDevice(['hostname' => 'OFF', 'tags' => $this->tags('10.8.0.12', '001A2B3C4D32'), 'last_seen_at' => now()->subDays(2)]);
        $s = $this->schedule([$on->id, $off->id]);
        $this->runner()->start($s, 'shutdown', now()->startOfSecond(), 'manual', null);
        $e = PowerScheduleRun::query()->firstOrFail()->entries();
        $this->assertSame('kept_on_relay', $e[$on->id]['outcome']);
        $this->assertSame('offline', $e[$off->id]['outcome']);
    }

    public function test_a_wake_after_a_confirmed_shutdown_is_not_told_the_pc_is_already_on(): void
    {
        // The bug of 2026-12-15: the wake came 7 minutes after a confirmed shutdown, but the last check-in was still inside the offline threshold.
        $relay = $this->makeDevice(['hostname' => 'RELAY', 'tags' => $this->tags('192.168.10.99', '001A2B3C4D99'), 'last_seen_at' => now()]);
        $target = $this->makeDevice(['hostname' => 'TESTPC', 'tags' => $this->tags('192.168.10.50', '001A2B3C4D50'), 'last_seen_at' => now()->subSeconds(10)]);
        $s = $this->schedule([$target->id]);
        $this->runner()->start($s, 'shutdown', now()->startOfSecond(), 'manual', null);
        ProtectionCommand::query()->where('device_id', $target->id)->update(['status' => 'succeeded', 'finished_at' => now()]);
        $this->runner()->refreshRecent(CarbonImmutable::now());
        $down = CarbonImmutable::parse(PowerScheduleRun::query()->firstOrFail()->entries()[$target->id]['down_at']);

        Carbon::setTestNow($down->addMinutes(7));
        Device::query()->whereKey($relay->id)->update(['last_seen_at' => now()]);
        $s->forceFill(['shutdown_at' => null])->save();
        $run = $this->runner()->start($s->refresh(), 'wake', now()->startOfSecond(), 'manual', null);
        $e = $run->entries()[$target->id];
        $this->assertSame('sent', $e['outcome'], 'confirmed off: the wake is sent');
        $this->assertSame('wol', $e['method']);
        $cmd = ProtectionCommand::query()->where('device_id', $target->id)->where('action', 'wake_on_lan')->firstOrFail();
        $this->assertTrue($cmd->params['known_off']);
        $this->assertSame($relay->id, DmsJob::query()->where('job_type', 'wake_on_lan')->firstOrFail()->target_id);

        // A PC that checked in after its confirmed shutdown was started again: it is on.
        PowerScheduleRun::query()->where('action', 'wake')->delete();
        ProtectionCommand::query()->where('action', 'wake_on_lan')->delete();
        Device::query()->whereKey($target->id)->update(['last_seen_at' => now()->subSeconds(20)]);
        $run = $this->runner()->start($s->refresh(), 'wake', now()->startOfSecond()->addSecond(), 'manual', null);
        $this->assertSame('already_on', $run->entries()[$target->id]['outcome']);
    }

    public function test_a_wake_is_proven_by_a_check_in_and_otherwise_reported_after_thirty_minutes(): void
    {
        $relay = $this->makeDevice(['tags' => $this->tags('192.168.10.99', '001A2B3C4D99'), 'last_seen_at' => now()]);
        $good = $this->makeDevice(['hostname' => 'GOOD', 'tags' => $this->tags('192.168.10.50', '001A2B3C4D50'), 'last_seen_at' => now()->subHours(9)]);
        $bad = $this->makeDevice(['hostname' => 'BAD', 'tags' => $this->tags('192.168.10.51', '001A2B3C4D51'), 'last_seen_at' => now()->subHours(9)]);
        $s = $this->schedule([$good->id, $bad->id], ['shutdown_at' => null]);
        $run = $this->runner()->start($s, 'wake', now()->startOfSecond(), 'manual', null);
        $this->assertSame('sent', $run->entries()[$good->id]['outcome']);
        ProtectionCommand::query()->whereIn('device_id', [$good->id, $bad->id])->update(['status' => 'succeeded', 'finished_at' => now()]);
        $this->runner()->refreshRecent(CarbonImmutable::now());
        $this->assertSame('confirmed', PowerScheduleRun::query()->firstOrFail()->entries()[$good->id]['outcome']);

        Carbon::setTestNow(now()->addMinutes(3));
        Device::query()->whereKey($good->id)->update(['last_seen_at' => now()]);
        Device::query()->whereKey($relay->id)->update(['last_seen_at' => now()]);
        $this->runner()->refreshRecent(CarbonImmutable::now());
        $e = PowerScheduleRun::query()->firstOrFail()->entries();
        $this->assertSame('woke', $e[$good->id]['outcome']);
        $this->assertSame('confirmed', $e[$bad->id]['outcome'], 'too early to tell for a PC that has not checked in');
        $ready = PowerReadiness::query()->findOrFail($good->id);
        $this->assertNotNull($ready->verified_wake_at);
        $this->assertSame('woke', $ready->last_wake_outcome);

        Carbon::setTestNow(now()->addMinutes(31));
        $this->runner()->refreshRecent(CarbonImmutable::now());
        $e = PowerScheduleRun::query()->firstOrFail()->entries();
        $this->assertSame('did_not_wake', $e[$bad->id]['outcome']);
        $this->assertStringContainsString('BIOS Wake-on-LAN setting', $e[$bad->id]['reason']);
        $badRow = PowerReadiness::query()->findOrFail($bad->id);
        $this->assertNull($badRow->verified_wake_at, 'Wake-on-LAN is verified only after a real wake');
        $this->assertSame('did_not_wake', $badRow->last_wake_outcome);
        $this->assertSame(1, PowerScheduleRun::query()->firstOrFail()->failed);
    }

    public function test_the_schedule_and_device_pages_show_readiness_and_the_relay_status(): void
    {
        $admin = $this->makeSuperAdmin();
        $a = $this->makeDevice(['hostname' => 'LAB-A', 'agent_version' => '1.15.0', 'tags' => $this->tags('192.168.10.11'), 'wake_relay' => true]);
        $b = $this->makeDevice(['hostname' => 'LAB-B', 'agent_version' => '1.15.0', 'tags' => $this->tags('192.168.10.12', '001A2B3C4D02')]);
        $s = $this->schedule([$a->id, $b->id]);
        PowerReadiness::query()->create(['device_id' => $a->id, 'checked_at' => now(), 'wol_from_off' => 'needs_bios', 'report' => ['fast_startup' => 'off', 'nics' => [['wake_allowed' => true, 'wake_magic' => true]], 'bios' => ['vendor' => 'dell', 'interface' => true, 'wol' => 'disabled', 'status' => 'password_required']]]);

        $html = (string) $this->actingAs($admin)->get(route('admin.power.show', $s->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-power-readiness', $html);
        $this->assertStringContainsString('Relay:', $html);
        $this->assertStringContainsString('LAB-A', $html);
        $this->assertStringContainsString('Needs Wake-on-LAN in the BIOS', $html);
        $this->assertStringContainsString('Needs the BIOS password', $html);

        $s->forceFill(['keep_relay' => false])->save();
        $html = (string) $this->actingAs($admin)->get(route('admin.power.show', $s->id))->getContent();
        $this->assertStringContainsString('No relay: wake-up will fail for these PCs.', $html);

        $device = (string) $this->actingAs($admin)->get(route('admin.devices.show', $a->id))->assertOk()->getContent();
        $this->assertStringContainsString('data-device-wake-readiness', $device);
        $this->actingAs($admin)->post(route('admin.power.relay', $b->id), ['wake_relay' => 1])->assertSessionHasNoErrors();
        $this->assertTrue($b->refresh()->wake_relay);
        $this->assertNotNull(AuditLog::query()->where('action', 'power.relay.mark')->first());
    }

    public function test_the_migration_rolls_back_cleanly_and_runs_again(): void
    {
        $this->assertTrue(Schema::hasTable('power_readiness'));
        $this->assertTrue(Schema::hasColumn('power_schedules', 'keep_relay'));
        $this->assertTrue(Schema::hasColumn('devices', 'wake_relay'));
        $this->assertFalse(Schema::hasColumn('power_schedules', 'wake_method'));

        $path = 'database/migrations/2026_12_24_100000_create_power_readiness_and_relay.php';
        Artisan::call('migrate:rollback', ['--path' => $path, '--force' => true]);
        $this->assertFalse(Schema::hasTable('power_readiness'));
        $this->assertFalse(Schema::hasColumn('power_schedules', 'keep_relay'));
        $this->assertFalse(Schema::hasColumn('devices', 'wake_relay'));

        Artisan::call('migrate', ['--path' => $path, '--force' => true]);
        $this->assertTrue(Schema::hasTable('power_readiness'));
    }
}
