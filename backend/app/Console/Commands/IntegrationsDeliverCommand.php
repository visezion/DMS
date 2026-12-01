<?php

namespace App\Console\Commands;

use App\Models\IntegrationOutbox;
use App\Services\Integrations\OutboxDispatcher;
use Illuminate\Console\Command;

class IntegrationsDeliverCommand extends Command
{
    protected $signature = 'dms:integrations:deliver {--limit=100 : Maximum outbox rows per run} {--prune : Also delete delivered rows older than 14 days}';

    protected $description = 'Deliver due integration outbox items (retry/back-off/dead-letter).';

    public function handle(OutboxDispatcher $dispatcher): int
    {
        $stats = $dispatcher->deliverDue(max(1, (int) $this->option('limit')));
        $this->info(sprintf('delivered=%d failed=%d dead=%d skipped=%d', $stats['delivered'], $stats['failed'], $stats['dead'], $stats['skipped']));

        if ($this->option('prune')) {
            $removed = IntegrationOutbox::query()->withoutGlobalScopes()
                ->where('status', IntegrationOutbox::DELIVERED)->where('delivered_at', '<', now()->subDays(14))->delete();
            $this->info("pruned={$removed}");
        }

        return self::SUCCESS;
    }
}
