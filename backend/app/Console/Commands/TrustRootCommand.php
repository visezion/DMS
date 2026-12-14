<?php

namespace App\Console\Commands;

use App\Services\AuditLogger;
use App\Services\Trust\TrustRootService;
use Illuminate\Console\Command;

class TrustRootCommand extends Command
{
    protected $signature = 'dms:trust-root
        {action=status : init | ensure | export-public | rotate | offer | status}
        {--kid= : Key id for init/rotate (default generated)}
        {--offer-days= : init/offer: days the one-time root offer for pre-pinning agents stays open (0 closes it)}
        {--json : export-public: print the installer config JSON}
        {--force : rotate: allow a second rotation while the previous one is still being published}
        {--require : ensure: exit with an error when there is still no root afterwards (devices exist, so none was created)}';

    protected $description = 'Manage the agent trust root (Ed25519 root key that signs the command keyset, root rotations and packages). Host operator / platform.admin only.';

    public function handle(TrustRootService $trust, AuditLogger $audit): int
    {
        $action = strtolower((string) $this->argument('action'));

        try {
            return match ($action) {
                'init' => $this->init($trust, $audit),
                'ensure' => $this->ensure($trust, $audit),
                'rotate' => $this->rotate($trust, $audit),
                'export-public' => $this->exportPublic($trust),
                'offer' => $this->offer($trust, $audit),
                'status' => $this->status($trust),
                default => $this->failWith('Unknown action. Use init, ensure, export-public, rotate, offer or status.'),
            };
        } catch (\RuntimeException|\InvalidArgumentException $exception) {
            return $this->failWith($exception->getMessage());
        }
    }

    private function init(TrustRootService $trust, AuditLogger $audit): int
    {
        $offer = $this->option('offer-days');
        $key = $trust->init($this->option('kid') ?: null, $offer !== null ? (int) $offer : null);
        $audit->log('trust.root.init.cli', 'key_material', $key->kid, null, ['kid' => $key->kid, 'fingerprint_sha256' => $key->public_fingerprint_sha256], null);
        $this->info("Trust root created: {$key->kid}");

        return $this->exportPublic($trust);
    }

    /**
     * Idempotent: used by install, upgrade and deploy so a server never runs without a root. Prints only public facts.
     */
    private function ensure(TrustRootService $trust, AuditLogger $audit): int
    {
        // The code-signing certificate is ensured in the same step (install, upgrade and deploy already run this command).
        // It never fails this command: a server without it still works, its agents are just not signed.
        try {
            $signing = app(\App\Services\Trust\CodeSigningService::class)->ensure();
            if ($signing['result'] === 'created') {
                $audit->log('code_signing.init.auto', 'key_material', $signing['key']->kid, null, ['kid' => $signing['key']->kid, 'thumbprint' => app(\App\Services\Trust\CodeSigningService::class)->thumbprint($signing['key'])], null);
                $this->info('Code-signing certificate created. Agents built from this server are signed with it.');
            } elseif ($signing['result'] === 'unreadable') {
                $this->warn('The code-signing private key is not readable (APP_KEY changed or the key file is missing); agents cannot be signed until it is restored or rotated.');
            }
        } catch (\Throwable $e) {
            $this->warn('Code-signing certificate not created: '.$e->getMessage());
        }

        $offer = $this->option('offer-days');
        $outcome = $trust->ensure($offer !== null ? (int) $offer : null, $this->option('kid') ?: null);

        if ($outcome['result'] === 'created') {
            $key = $outcome['key'];
            $audit->log('trust.root.init.auto', 'key_material', $key->kid, null, ['kid' => $key->kid, 'fingerprint_sha256' => $key->public_fingerprint_sha256], null);
            $this->info("Trust root created: {$key->kid} (fingerprint sha256 {$key->public_fingerprint_sha256}). Agent installers built from this server now carry it.");

            return self::SUCCESS;
        }
        if ($outcome['result'] === 'exists') {
            $this->info("Trust root already exists: {$outcome['key']->kid}. Nothing to do.");
            if (! $trust->isInitialised()) {
                $this->warn('Its private key is NOT readable (APP_KEY changed or the key file is missing): keysets cannot be signed. Restore storage/app/keys and APP_KEY from the backup.');

                return self::FAILURE;
            }

            return self::SUCCESS;
        }

        $this->warn('NO TRUST ROOT, and this server already has enrolled devices, so none was created automatically.');
        $this->warn('Agents cannot run signed commands (E_SIG_UNKNOWN_KID) until one exists. Decide how to migrate them, then run:');
        $this->warn('  php artisan dms:trust-root init --offer-days=0     (no one-time root offer; reinstall the agents with a new installer)');
        $this->warn('  php artisan dms:trust-root init --offer-days=60    (agents enrolled before may pin the root once, during their migration window)');
        $this->warn('or use Settings > Certificates and trust in the dashboard (Create the agent trust root).');

        return $this->option('require') ? self::FAILURE : self::SUCCESS;
    }

    private function rotate(TrustRootService $trust, AuditLogger $audit): int
    {
        $before = $trust->active();
        if ($before && ($before->metadata['rotation']['publish_until'] ?? null) && now()->lt(\Illuminate\Support\Carbon::parse($before->metadata['rotation']['publish_until'])) && ! $this->option('force')) {
            return $this->failWith('The previous rotation is still being published; agents that missed it cannot follow two hops. Wait until it ends or pass --force.');
        }
        $key = $trust->rotate($this->option('kid') ?: null);
        $audit->log('trust.root.rotate.cli', 'key_material', $key->kid, ['previous_kid' => $before?->kid], ['kid' => $key->kid, 'fingerprint_sha256' => $key->public_fingerprint_sha256], null);
        $this->info("Root rotated: {$before?->kid} -> {$key->kid}. The keyset is now signed by the new root; agents pinned to the old root follow the signed rotation at their next keyset fetch.");
        $this->warn('Re-bundle installers with the NEW public key (dms:trust-root export-public).');

        return self::SUCCESS;
    }

    private function exportPublic(TrustRootService $trust): int
    {
        $public = $trust->publicKey();
        if (! $public) {
            return $this->failWith('No trust root yet. Run: php artisan dms:trust-root init');
        }
        $config = $trust->installerConfig();
        if ($this->option('json')) {
            $this->line(json_encode($config, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->line('TrustRootKid:       '.$public['kid']);
            $this->line('TrustRootPublicKey: '.$public['public_key_base64']);
            $this->line('Fingerprint (sha256 of the raw key): '.$public['fingerprint_sha256']);
            $this->line('CaCertificatePem:   '.(isset($config['CaCertificatePem']) ? 'configured (DMS_TRUST_CA_CERT_PATH)' : 'not configured'));
        }

        return self::SUCCESS;
    }

    private function offer(TrustRootService $trust, AuditLogger $audit): int
    {
        $days = (int) ($this->option('offer-days') ?? config('dms.trust.offer_days', 60));
        if ($days <= 0) {
            $trust->closeOffer();
            $this->info('Root offer closed: keysets no longer carry root_public_key.');
        } else {
            $trust->openOffer($days);
            $this->info("Root offer open for {$days} day(s).");
        }
        $audit->log('trust.root.offer.cli', 'key_material', 'trust_root', null, ['days' => $days], null);

        return self::SUCCESS;
    }

    private function status(TrustRootService $trust): int
    {
        $public = $trust->publicKey();
        if (! $public) {
            $this->warn('No trust root: keysets are served unsigned (legacy). A freshly enrolled agent refuses them (E_SIG_UNKNOWN_KID on every job), and agents enrolled earlier stop accepting them after their migration window. Run: php artisan dms:trust-root ensure (or init).');

            return self::SUCCESS;
        }
        $this->line('Active root: '.$public['kid']);
        $this->line('Offer for pre-pinning agents: '.($trust->offerOpen() ? 'open' : 'closed'));
        $this->line('Private key readable: '.($trust->isInitialised() ? 'yes' : 'NO (APP_KEY changed or file missing)'));

        return self::SUCCESS;
    }

    private function failWith(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
