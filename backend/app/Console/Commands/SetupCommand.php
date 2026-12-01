<?php

namespace App\Console\Commands;

use App\Services\Setup\InitialSetupService;
use Illuminate\Console\Command;
use InvalidArgumentException;

class SetupCommand extends Command
{
    protected $signature = 'dms:setup
        {--name= : Administrator display name}
        {--email= : Administrator e-mail (login)}
        {--password= : Password (prefer the prompt or --generate-password; arguments can leak into shell history)}
        {--generate-password : Generate a random password and print it once}
        {--tenant-name=Default Tenant : Name of the default organisation}';

    protected $description = 'First-run setup: permissions, platform super-admin role and the first administrator. No default password exists.';

    public function handle(InitialSetupService $setup): int
    {
        if ($setup->hasAnyUser()) {
            $this->error('Setup refused: users already exist. Manage accounts in the web console.');

            return self::FAILURE;
        }

        $email = trim((string) $this->option('email'));
        if ($email === '' && $this->input->isInteractive()) {
            $email = trim((string) $this->ask('Administrator e-mail'));
        }
        $name = trim((string) $this->option('name'));
        if ($name === '' && $this->input->isInteractive()) {
            $name = trim((string) $this->ask('Administrator name', 'DMS Admin'));
        }

        $generated = false;
        $password = (string) $this->option('password');
        if ($password === '' && $this->option('generate-password')) {
            $password = $setup->generatePassword();
            $generated = true;
        }
        if ($password === '' && $this->input->isInteractive()) {
            $password = (string) $this->secret('Password (min '.InitialSetupService::MIN_PASSWORD_LENGTH.' characters, empty to generate one)');
            if ($password === '') {
                $password = $setup->generatePassword();
                $generated = true;
            }
        }
        if ($email === '' || $password === '') {
            $this->error('Provide --email and either --password or --generate-password (or run interactively).');

            return self::FAILURE;
        }

        try {
            $setup->ensureRbac((string) $this->option('tenant-name'));
            $admin = $setup->createAdmin($name, $email, $password);
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Administrator created: '.$admin->email);
        if ($generated) {
            $this->warn('Generated password (shown once, store it now): '.$password);
        }
        $this->line('Next: enable MFA for this account in the web console (Profile). See docs/strategy/SECURITY_REMEDIATION.md.');

        return self::SUCCESS;
    }
}
