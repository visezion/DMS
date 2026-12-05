<?php

namespace Tests\Feature\Tenancy;

use App\Support\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;

/** Test job: records the tenant context it runs under. */
class RecordTenantJob implements ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /** @var list<?string> */
    public static array $seen = [];

    public function handle(): void
    {
        $context = app(TenantContext::class);
        self::$seen[] = $context->isPlatform() ? 'platform' : $context->tenantId();
    }
}
