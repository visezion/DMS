<?php

namespace Tests\Feature\Architecture;

use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Guards the AdminConsoleController split: every registered route that points at a controller action must
 * resolve to an existing, public method on an existing class (no route may be left pointing at a method
 * that moved or was deleted), and the retired god controller must not come back.
 */
class RouteActionsResolveTest extends TestCase
{
    public function test_every_controller_route_resolves_to_a_public_method(): void
    {
        $broken = [];
        $checked = 0;

        /** @var LaravelRoute $route */
        foreach (Route::getRoutes() as $route) {
            $action = $route->getAction();
            if (isset($action['uses']) && $action['uses'] instanceof \Closure) {
                continue;
            }
            $controller = $route->getControllerClass();
            if ($controller === null) {
                continue;
            }

            $method = $route->getActionMethod();
            $checked++;
            $label = implode('|', $route->methods()).' /'.$route->uri().' -> '.$controller.'@'.$method;

            if (! class_exists($controller)) {
                $broken[] = $label.' (class missing)';

                continue;
            }
            if ($method === $controller) {
                // invokable controller
                $method = '__invoke';
            }
            if (! method_exists($controller, $method) || ! (new \ReflectionMethod($controller, $method))->isPublic()) {
                $broken[] = $label.' (method missing or not public)';
            }
        }

        $this->assertGreaterThan(100, $checked, 'expected the web console routes to be registered');
        $this->assertSame([], $broken, "Routes pointing at missing controller actions:\n".implode("\n", $broken));
    }

    public function test_web_console_routes_no_longer_point_at_the_retired_god_controller(): void
    {
        foreach (Route::getRoutes() as $route) {
            $this->assertStringNotContainsString('AdminConsoleController', (string) $route->getActionName());
        }
        $this->assertFileDoesNotExist(app_path('Http/Controllers/Web/AdminConsoleController.php'));
    }
}
