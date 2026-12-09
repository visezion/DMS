<?php

namespace App\Services\Printing;

use App\Integrations\Connectors\PaperCut\PaperCutApi;
use App\Models\ConnectorInstance;
use App\Services\Integrations\ConnectorManager;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Cached PaperCut status per tenant (read only; nothing secret is stored). refresh() calls the server, get() reads the cache.
 */
class PaperCutStatus
{
    public function __construct(private readonly PaperCutApi $api, private readonly ConnectorManager $manager)
    {
    }

    /**
     * @return array{ok:bool,total_users:?int,printers_total:?int,printers_in_error:?int,checked_at:string,error:?string}
     */
    public function refresh(ConnectorInstance $instance): array
    {
        $context = $this->manager->context($instance);
        $status = ['ok' => false, 'total_users' => null, 'printers_total' => null, 'printers_in_error' => null, 'checked_at' => now()->toIso8601String(), 'error' => null];
        try {
            $this->api->health($context, '/api/health/application-server/status');
            $users = $this->api->call($context, 'api.getTotalUsers');
            $status['total_users'] = is_int($users) ? $users : null;
            [$status['printers_total'], $status['printers_in_error']] = $this->printerCounts($this->api->health($context, '/api/health/printers'));
            $status['ok'] = true;
        } catch (Throwable $e) {
            $status['error'] = mb_substr($this->manager->scrub($instance, $e->getMessage()), 0, 300);
        }
        Cache::forever(self::key($instance->tenant_id), $status);

        return $status;
    }

    /**
     * @return array{ok:bool,total_users:?int,printers_total:?int,printers_in_error:?int,checked_at:string,error:?string}|null
     */
    public function get(?string $tenantId): ?array
    {
        $v = Cache::get(self::key($tenantId));

        return is_array($v) ? $v : null;
    }

    /**
     * Does this PaperCut user exist? Returns null when PaperCut cannot be asked.
     */
    public function usernameCheck(string $username, ?ConnectorInstance $instance = null): ?bool
    {
        $instance ??= ConnectorInstance::firstEnabled('papercut');
        if ($instance === null) {
            return null;
        }
        if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._@-]{0,63}$/', $username)) {
            return false;
        }
        try {
            $r = $this->api->call($this->manager->context($instance), 'api.isUserExists', [$username]);
        } catch (Throwable) {
            return null;
        }

        return is_bool($r) ? $r : null;
    }

    /**
     * @param  array<mixed>  $json
     * @return array{0:?int,1:?int}
     */
    private function printerCounts(array $json): array
    {
        $p = is_array($json['printers'] ?? null) ? $json['printers'] : $json;
        $total = $p['total'] ?? $p['count'] ?? null;
        $err = $p['inError'] ?? $p['in_error'] ?? $p['errors'] ?? null;

        return [is_numeric($total) ? (int) $total : null, is_numeric($err) ? (int) $err : null];
    }

    private static function key(?string $tenantId): string
    {
        return 'printing:papercut:status:'.($tenantId ?? 'platform');
    }
}
