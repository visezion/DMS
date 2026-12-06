<?php

namespace App\Console\Commands;

use App\Services\AuditLogger;
use App\Services\Pki\PkiService;
use App\Services\Settings\SettingsService;
use Illuminate\Console\Command;

class PkiCommand extends Command
{
    protected $signature = 'dms:pki
        {action=status : status | init | issue-server | renew | export-root | export-root-key | discard-root-key | rotate-issuing | revoke-device}
        {target? : revoke-device: the device id}
        {--org= : init: organisation name used in the CA names}
        {--host=* : issue-server/init: host name, IP or URL for the certificate (repeatable)}
        {--no-root-key : init: do not keep the root key on this server (use export-root-key first if you need it later)}
        {--force : renew: re-issue even when not due}
        {--out= : export-root / export-root-key: write to this file instead of stdout}
        {--json : status: machine-readable output}';

    protected $description = 'Internal PKI: root + issuing CA, server TLS certificate, device client certificates. Host operator / platform.admin only; every change is audited.';

    public function handle(PkiService $pki, AuditLogger $audit, SettingsService $settings): int
    {
        try {
            return match (strtolower((string) $this->argument('action'))) {
                'status' => $this->status($pki),
                'init' => $this->init($pki, $audit, $settings),
                'issue-server' => $this->issueServer($pki, $audit, $settings),
                'renew' => $this->renew($pki, $audit),
                'export-root' => $this->exportRoot($pki),
                'export-root-key' => $this->exportRootKey($pki, $audit),
                'discard-root-key' => $this->discardRootKey($pki, $audit),
                'rotate-issuing' => $this->rotateIssuing($pki, $audit),
                'revoke-device' => $this->revokeDevice($pki, $audit),
                default => $this->fail2('Unknown action.'),
            };
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return $this->fail2($e->getMessage());
        }
    }

    private function status(PkiService $pki): int
    {
        $status = $pki->status();
        if ($this->option('json')) {
            $this->line(json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $this->line('Mode: '.($status['mode'] ?? 'not configured'));
        foreach (['root' => 'Root CA', 'issuing' => 'Issuing CA', 'server' => 'Server certificate'] as $key => $label) {
            $c = $status[$key];
            $this->line($label.': '.($c ? $c['subject'].' | until '.$c['not_after']->toDateString().' ('.$c['days_left'].' days)' : 'none'));
        }
        $this->line('Root key on this server: '.($status['root_key_on_server'] ? 'yes' : 'no'));
        $this->line('Active device certificates: '.$status['device_certificates']);
        foreach ($status['warnings'] as $warning) {
            $this->warn($warning);
        }

        return self::SUCCESS;
    }

    private function init(PkiService $pki, AuditLogger $audit, SettingsService $settings): int
    {
        $org = (string) ($this->option('org') ?: $settings->get('org.name') ?: 'DMS');
        $pki->initialiseCa($org, ! $this->option('no-root-key'));
        $settings->set('pki.mode', 'internal');
        $audit->log('pki.ca.created.cli', 'pki', 'ca', null, ['fingerprint_sha256' => $pki->trustAnchorFingerprint()], null);
        $this->info('Certificate authority created. Root SHA-256: '.$pki->trustAnchorFingerprint());
        if ($this->option('host')) {
            return $this->issueServer($pki, $audit, $settings);
        }
        $this->line('Next: php artisan dms:pki issue-server --host=dms.example.org --host=10.0.0.5');

        return self::SUCCESS;
    }

    private function issueServer(PkiService $pki, AuditLogger $audit, SettingsService $settings): int
    {
        $hosts = (array) $this->option('host');
        if ($hosts === []) {
            $hosts = array_filter(explode("\n", (string) $settings->get('server.public_urls')));
        }
        $cert = $pki->issueServerCertificate($hosts);
        $audit->log('pki.server.issued.cli', 'pki', $cert->serial, null, ['hosts' => $cert->sans, 'not_after' => $cert->not_after->toIso8601String()], null);
        $this->info('Server certificate issued for '.implode(', ', $cert->sans).' (until '.$cert->not_after->toDateString().').');
        $this->line('Files for the reverse proxy: '.$pki->deployDirectory().' (fullchain.pem, privkey.pem, ca.pem)');

        return self::SUCCESS;
    }

    private function renew(PkiService $pki, AuditLogger $audit): int
    {
        $log = $pki->renewDue((bool) $this->option('force'));
        foreach ($log as $line) {
            $this->info($line);
            $audit->log('pki.server.renewed.cli', 'pki', 'server', null, ['note' => $line], null);
        }
        if ($log === []) {
            $this->line('Nothing to renew.');
        }
        foreach ($pki->warnings() as $warning) {
            $this->warn($warning);
        }

        return self::SUCCESS;
    }

    private function exportRoot(PkiService $pki): int
    {
        $pem = $pki->rootPem();
        if ($pem === null) {
            return $this->fail2('No CA configured.');
        }
        if ($out = $this->option('out')) {
            file_put_contents((string) $out, $pem);
            $this->info('Written to '.$out.' (SHA-256 '.$pki->trustAnchorFingerprint().').');
        } else {
            $this->line(trim($pem));
        }

        return self::SUCCESS;
    }

    private function exportRootKey(PkiService $pki, AuditLogger $audit): int
    {
        $out = (string) $this->option('out');
        if ($out === '') {
            return $this->fail2('Use --out=<file>; the key is never printed.');
        }
        $pass = (string) $this->secret('Passphrase for the exported key (min 12 characters)');
        $confirm = (string) $this->secret('Repeat passphrase');
        if (! hash_equals($pass, $confirm)) {
            return $this->fail2('The passphrases differ.');
        }
        $pem = $pki->exportRootKey($pass);
        file_put_contents($out, $pem);
        @chmod($out, 0600);
        $audit->log('pki.root_key.exported.cli', 'pki', 'root', null, null, null);
        $this->info('Encrypted root key written to '.$out.'. Store it offline, then you may run: dms:pki discard-root-key');

        return self::SUCCESS;
    }

    private function discardRootKey(PkiService $pki, AuditLogger $audit): int
    {
        if ($this->input->isInteractive() && ! $this->confirm('Remove the root key from this server? Make sure you exported it (export-root-key).', false)) {
            return self::FAILURE;
        }
        $pki->discardRootKey();
        $audit->log('pki.root_key.discarded.cli', 'pki', 'root', null, null, null);
        $this->info('Root key removed from this server.');

        return self::SUCCESS;
    }

    private function rotateIssuing(PkiService $pki, AuditLogger $audit): int
    {
        $new = $pki->rotateIssuingCa();
        $audit->log('pki.issuing.rotated.cli', 'pki', $new->serial, null, ['serial' => $new->serial], null);
        $this->info('New issuing CA '.$new->serial.'. Now run: php artisan dms:pki renew --force');

        return self::SUCCESS;
    }

    private function revokeDevice(PkiService $pki, AuditLogger $audit): int
    {
        $id = (string) $this->argument('target');
        if ($id === '') {
            return $this->fail2('Give the device id.');
        }
        $count = $pki->revokeDevice($id, 'Revoked from the command line');
        $audit->log('pki.device.revoked.cli', 'device', $id, null, ['certificates' => $count], null);
        $this->info("Revoked {$count} certificate(s) for {$id}.");

        return self::SUCCESS;
    }

    private function fail2(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
