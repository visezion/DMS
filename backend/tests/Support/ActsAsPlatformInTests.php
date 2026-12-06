<?php

namespace Tests\Support;

use App\Support\TenantContext;

/**
 * For tests that build fixtures and assert across several tenants: the *test body* runs as platform (explicit,
 * unfiltered), while every HTTP request still resolves its own tenant context through the middleware and is restored
 * to this platform context afterwards. The scope under test is never weakened.
 */
trait ActsAsPlatformInTests
{
    protected function setUpActsAsPlatformInTests(): void
    {
        app(TenantContext::class)->setPlatform(true);
    }
}
