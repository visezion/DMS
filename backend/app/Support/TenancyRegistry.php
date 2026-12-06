<?php

namespace App\Support;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * Single list of how every Eloquent model relates to tenancy. The CI test (TenancyModelInventoryTest) fails when a
 * model is neither tenant-scoped (BelongsToTenant) nor listed here with a reason. Keep docs/strategy/TENANCY.md in sync.
 */
final class TenancyRegistry
{
    /** @var array<class-string<Model>,string> platform-level models and why they are not tenant-scoped */
    public const PLATFORM_MODELS = [
        \App\Models\Tenant::class => 'The organisation registry itself.',
        \App\Models\Permission::class => 'Global permission catalogue (slugs); roles, which are tenant-scoped, grant them.',
        \App\Models\PlatformSetting::class => 'Platform/server settings (URLs, device-auth mode, PKI, setup state); only platform.admin edits them.',
        \App\Models\ControlPlaneSetting::class => 'Per-tenant settings stored under a "tenant:<id>:" key prefix (platform keys have none); builder fails closed without a context.',
        \App\Models\PkiCertificate::class => 'Internal PKI (CA / server / device certificates) is installed once per server; issuance is gated by platform.admin / device auth.',
        \App\Models\Identity\LapsKey::class => 'Server-wide LAPS sealing key pair (APP_KEY encrypted); not organisation data.',
        \App\Models\Backup\BackupRun::class => 'Server backups cover the whole DMS server (database, keys, PKI); there is one backup history, visible only to a platform user in multi-tenant mode.',
        \App\Models\Network\NetworkOui::class => 'Public IEEE OUI vendor reference data.',
        \App\Models\PersonalAccessToken::class => 'Sanctum token: resolved before any tenant exists; carries tenant_id and is bound to its owner\'s tenant by the middleware.',
        \App\Models\Identity\WebauthnCredential::class => 'Owned by a user (tenant-scoped); reached only through the user. No tenant column of its own.',
        \App\Models\Identity\ConsoleIdentityLink::class => 'Owned by a user (tenant-scoped); reached only through the user. No tenant column of its own.',
    ];

    /** @return list<class-string<Model>> */
    public static function allModels(): array
    {
        $base = app_path('Models');
        $models = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! str_ends_with((string) $file, '.php')) {
                continue;
            }
            $relative = str_replace(['/', '.php'], ['\\', ''], str_replace('\\', '/', substr((string) $file, strlen($base) + 1)));
            $class = 'App\\Models\\'.$relative;
            if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new \ReflectionClass($class))->isAbstract()) {
                $models[] = $class;
            }
        }
        sort($models);

        return $models;
    }

    /** @return list<class-string<Model>> */
    public static function scopedModels(): array
    {
        return array_values(array_filter(
            self::allModels(),
            fn (string $class): bool => in_array(BelongsToTenant::class, class_uses_recursive($class), true)
        ));
    }

    /** @return list<string> tables of the tenant-scoped models */
    public static function scopedTables(): array
    {
        return array_values(array_unique(array_map(fn (string $class): string => (new $class)->getTable(), self::scopedModels())));
    }
}
