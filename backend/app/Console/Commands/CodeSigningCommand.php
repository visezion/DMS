<?php

namespace App\Console\Commands;

use App\Services\AuditLogger;
use App\Services\Trust\CodeSigningService;
use Illuminate\Console\Command;

class CodeSigningCommand extends Command
{
    protected $signature = 'dms:code-signing
        {action=status : ensure | status | export-public | rotate}';

    protected $description = 'Manage the code-signing certificate this server signs the agents it builds with. Host operator / platform.admin only. Prints public facts only.';

    public function handle(CodeSigningService $codeSigning, AuditLogger $audit): int
    {
        try {
            return match (strtolower((string) $this->argument('action'))) {
                'ensure' => $this->ensure($codeSigning, $audit),
                'rotate' => $this->rotate($codeSigning, $audit),
                'export-public' => $this->exportPublic($codeSigning),
                'status' => $this->status($codeSigning),
                default => $this->failWith('Unknown action. Use ensure, status, export-public or rotate.'),
            };
        } catch (\RuntimeException $e) {
            return $this->failWith($e->getMessage());
        }
    }

    private function ensure(CodeSigningService $codeSigning, AuditLogger $audit): int
    {
        $outcome = $codeSigning->ensure();
        if ($outcome['result'] === 'created') {
            $key = $outcome['key'];
            $audit->log('code_signing.init.auto', 'key_material', $key->kid, null, ['kid' => $key->kid, 'thumbprint' => $codeSigning->thumbprint($key), 'subject' => $key->metadata['subject'] ?? null], null);
            $this->info('Code-signing certificate created: '.$codeSigning->thumbprint($key).'. Agents built from now on are signed with it.');

            return self::SUCCESS;
        }
        if ($outcome['result'] === 'unreadable') {
            $this->warn('The code-signing certificate exists but its private key is NOT readable (APP_KEY changed or the key file is missing). Restore storage/app/pki and APP_KEY from the backup, or rotate in Settings > Certificates and trust.');

            return self::FAILURE;
        }
        $this->info('Code-signing certificate already exists: '.$codeSigning->thumbprint($outcome['key']).'. Nothing to do.');

        return self::SUCCESS;
    }

    private function rotate(CodeSigningService $codeSigning, AuditLogger $audit): int
    {
        $before = $codeSigning->thumbprint();
        $key = $codeSigning->rotate();
        $audit->log('code_signing.rotate.cli', 'key_material', $key->kid, ['thumbprint' => $before], ['thumbprint' => $codeSigning->thumbprint($key)], null);
        $this->info('Code-signing certificate rotated: '.($before ?? 'none').' -> '.$codeSigning->thumbprint($key).'. Build and push a new agent: PCs trust the new certificate at their next check-in and drop the old one after they run the new build.');

        return self::SUCCESS;
    }

    private function exportPublic(CodeSigningService $codeSigning): int
    {
        $pem = $codeSigning->certificatePem();
        if ($pem === null) {
            return $this->failWith('No code-signing certificate yet. Run: php artisan dms:code-signing ensure');
        }
        $this->line($pem);

        return self::SUCCESS;
    }

    private function status(CodeSigningService $codeSigning): int
    {
        $status = $codeSigning->status();
        $this->line('State:       '.$status['state']);
        $this->line('Subject:     '.($status['subject'] ?? '-'));
        $this->line('Thumbprint:  '.($status['thumbprint'] ?? '-'));
        $this->line('Valid until: '.($status['not_after'] ?? '-'));
        $this->line('PCs trusting it: '.$status['trusting_devices'].' of '.$status['enrolled_devices']);
        $this->line('Signer:      '.($status['signer']['method'] ?? 'none'));

        return $status['state'] === 'unreadable' ? self::FAILURE : self::SUCCESS;
    }

    private function failWith(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
