<?php

namespace App\Console\Commands;

use App\Models\Device;
use App\Models\DeviceIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Synthetic devices for load tests (tools/loadtest/dms-loadtest.php). Each one gets an Ed25519 request-signing key, exactly like an
 * enrolled agent, so the driver signs its requests the same way. The private keys go only to the file given with --out (on the
 * machine that runs the driver; delete it afterwards). Refused on a production server unless --allow-production; "purge" removes
 * every load-test device and its rows again.
 */
class LoadTestDevicesCommand extends Command
{
    protected $signature = 'dms:loadtest:devices {action : seed or purge} {--count=200 : devices to create (seed)} {--out= : JSON file for the driver (seed)} {--allow-production : run even when APP_ENV=production}';

    protected $description = 'Create or remove synthetic signed devices for load tests (never on production unless explicitly allowed)';

    public const PREFIX = 'LOADTEST-';

    public function handle(): int
    {
        if (app()->environment('production') && ! $this->option('allow-production')) {
            $this->error('Refused: this is a production server. Load test against a staging copy, or pass --allow-production if you really mean it.');

            return self::FAILURE;
        }
        if (! function_exists('sodium_crypto_sign_keypair')) {
            $this->error('The PHP sodium extension is needed.');

            return self::FAILURE;
        }

        return match ($this->argument('action')) {
            'seed' => $this->seed(),
            'purge' => $this->purge(),
            default => $this->fail('Use seed or purge.'),
        };
    }

    private function seed(): int
    {
        $count = max(1, min(20000, (int) $this->option('count')));
        $out = (string) $this->option('out');
        if ($out === '') {
            $this->error('Give --out=<file> for the driver.');

            return self::FAILURE;
        }
        $devices = [];
        DB::transaction(function () use ($count, &$devices) {
            for ($i = 1; $i <= $count; $i++) {
                $pair = sodium_crypto_sign_keypair();
                $device = Device::query()->create([
                    'id' => (string) Str::uuid(), 'hostname' => self::PREFIX.str_pad((string) $i, 5, '0', STR_PAD_LEFT),
                    'os_name' => 'Windows 11 Enterprise', 'os_version' => '10.0.26100', 'agent_version' => '1.9.0',
                    'status' => 'offline', 'tags' => ['loadtest' => true],
                ]);
                DeviceIdentity::query()->create([
                    'id' => (string) Str::uuid(), 'device_id' => $device->id, 'identity_type' => 'request_signing_ed25519',
                    'public_key_pem' => base64_encode(sodium_crypto_sign_publickey($pair)), 'valid_from' => now()->subMinute(), 'valid_to' => now()->addDays(30), 'revoked' => false,
                ]);
                $devices[] = ['id' => $device->id, 'hostname' => $device->hostname, 'secret_key' => base64_encode(sodium_crypto_sign_secretkey($pair))];
            }
        });
        file_put_contents($out, json_encode(['devices' => $devices], JSON_PRETTY_PRINT));
        @chmod($out, 0600);
        $this->info($count.' load-test devices created; keys written to '.$out.' (delete it after the test).');

        return self::SUCCESS;
    }

    private function purge(): int
    {
        $ids = Device::query()->where('hostname', 'like', self::PREFIX.'%')->pluck('id');
        foreach ($ids->chunk(500) as $chunk) {
            DeviceIdentity::query()->whereIn('device_id', $chunk)->delete();
            foreach (['job_runs', 'compliance_results', 'device_signed_in_accounts', 'device_user_policy_deliveries', 'device_group_memberships'] as $table) {
                if (\Illuminate\Support\Facades\Schema::hasTable($table)) {
                    DB::table($table)->whereIn('device_id', $chunk)->delete();
                }
            }
            Device::query()->whereIn('id', $chunk)->forceDelete();
        }
        $this->info($ids->count().' load-test devices removed.');

        return self::SUCCESS;
    }
}
