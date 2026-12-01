<?php

namespace App\Jobs;

use App\Services\Integrations\OutboxDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Queue worker entry for integration deliveries. The same work also runs from the scheduler
 * (dms:integrations:deliver), so a stopped queue worker only delays deliveries, it never loses them.
 */
class DeliverIntegrationOutboxJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function handle(OutboxDispatcher $dispatcher): void
    {
        $dispatcher->deliverDue();
    }
}
