<?php

namespace Tests\Support;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;

/**
 * Boots the application in multi-tenant mode (dms.standalone_mode = false) before routes and middleware are built,
 * so tenancy tests run in every normal `php artisan test`, not only with DMS_STANDALONE_MODE=false.
 */
trait ForcesMultiTenantMode
{
    public function createApplication(): Application
    {
        /** @var Application $app */
        $app = require Application::inferBasePath().'/bootstrap/app.php';
        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app): void {
            $app['config']->set('dms.standalone_mode', false);
        });
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }
}
