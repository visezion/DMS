<?php

namespace App\Http\Controllers\Web;

use App\Http\Controllers\Controller;
use App\Integrations\ConnectorRegistry;
use App\Integrations\EventCatalog;
use App\Models\ConnectorInstance;
use App\Models\IntegrationOutbox;
use App\Models\IntegrationRoute;
use App\Services\AuditLogger;
use App\Services\Integrations\ConnectorManager;
use App\Services\Integrations\NotificationRouter;
use App\Services\Integrations\OutboxDispatcher;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Settings > Integrations. Protected by the settings.manage permission (routes/integrations.php).
 */
class IntegrationsController extends Controller
{
    public function __construct(
        private readonly ConnectorRegistry $registry,
        private readonly ConnectorManager $manager,
    ) {
    }

    public function index(): View
    {
        $instances = ConnectorInstance::query()->orderBy('name')->get();
        $routes = IntegrationRoute::query()->get()->groupBy('event_type')->map(fn ($rows) => $rows->pluck('connector_instance_id')->all());
        $names = $instances->pluck('name', 'id');
        $log = IntegrationOutbox::query()->latest('created_at')->limit(50)->get();

        return view('admin.integrations.index', [
            'manifests' => $this->registry->manifests(),
            'instances' => $instances,
            'views' => $instances->mapWithKeys(fn (ConnectorInstance $i) => [$i->id => $this->manager->viewModel($i)]),
            'events' => EventCatalog::all(),
            'routes' => $routes,
            'instanceNames' => $names,
            'log' => $log,
            'deadCount' => IntegrationOutbox::query()->where('status', IntegrationOutbox::DEAD)->count(),
        ]);
    }

    public function create(string $connector): View
    {
        abort_unless($this->registry->has($connector), 404);

        return view('admin.integrations.form', [
            'manifest' => $this->registry->manifest($connector),
            'instance' => null,
            'values' => [],
            'secretsSet' => [],
        ]);
    }

    public function store(Request $request, string $connector): RedirectResponse
    {
        abort_unless($this->registry->has($connector), 404);
        $instance = $this->manager->create($connector, (string) $request->input('name', ''), (array) $request->input('config', []), $request->user()?->id);

        return redirect()->route('admin.integrations.index')->with('status', "Integration \"{$instance->name}\" saved. It is disabled until you test it and switch it on.");
    }

    public function edit(string $id): View
    {
        $instance = ConnectorInstance::query()->findOrFail($id);
        $view = $this->manager->viewModel($instance);

        return view('admin.integrations.form', [
            'manifest' => $this->registry->manifest($instance->connector),
            'instance' => $instance,
            'values' => $view['config'],
            'secretsSet' => $view['secrets_set'],
        ]);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $instance = ConnectorInstance::query()->findOrFail($id);
        $clear = array_keys(array_filter((array) $request->input('clear_secret', [])));
        $this->manager->update($instance, (string) $request->input('name', $instance->name), (array) $request->input('config', []), $request->user()?->id, $clear);

        return redirect()->route('admin.integrations.index')->with('status', "Integration \"{$instance->name}\" updated.");
    }

    public function test(Request $request, string $id): RedirectResponse
    {
        $instance = ConnectorInstance::query()->findOrFail($id);
        $outcome = $this->manager->test($instance, $request->user()?->id);

        $back = redirect()->route('admin.integrations.index');

        return $outcome->ok
            ? $back->with('status', "Test succeeded for \"{$instance->name}\": ".$outcome->message)
            : $back->withErrors(['test' => "Test failed for \"{$instance->name}\": ".$outcome->message]);
    }

    public function enable(Request $request, string $id): RedirectResponse
    {
        $instance = ConnectorInstance::query()->findOrFail($id);
        // Switched on only after a passing test: a broken LDAP source or SSO provider was enabled before and showed a sign-in
        // button that could only fail.
        if (! $instance->enabled && ($instance->last_checked_at === null || $instance->last_error !== null)) {
            return redirect()->route('admin.integrations.index')->withErrors(['enable' => $instance->last_checked_at === null
                ? "Test \"{$instance->name}\" first: it is switched on only after a test that succeeds."
                : "The last test of \"{$instance->name}\" failed. Correct the settings and test again before switching it on."]);
        }
        $this->manager->setEnabled($instance, true, $request->user()?->id);

        return redirect()->route('admin.integrations.index')->with('status', "\"{$instance->name}\" is enabled.");
    }

    public function disable(Request $request, string $id): RedirectResponse
    {
        $instance = ConnectorInstance::query()->findOrFail($id);
        $this->manager->setEnabled($instance, false, $request->user()?->id);

        return redirect()->route('admin.integrations.index')->with('status', "\"{$instance->name}\" is disabled. Its settings and queued items are kept.");
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $instance = ConnectorInstance::query()->findOrFail($id);
        if ($instance->enabled) {
            return redirect()->route('admin.integrations.index')->withErrors(['delete' => 'Disable the integration before deleting it.']);
        }
        $this->manager->delete($instance, $request->user()?->id);

        return redirect()->route('admin.integrations.index')->with('status', 'Integration deleted.');
    }

    public function routing(Request $request, NotificationRouter $router, AuditLogger $audit): RedirectResponse
    {
        $submitted = (array) $request->input('routes', []);
        foreach (array_keys(EventCatalog::all()) as $type) {
            $before = IntegrationRoute::query()->where('event_type', $type)->pluck('connector_instance_id')->sort()->values()->all();
            $ids = array_values(array_filter((array) ($submitted[$type] ?? []), 'is_string'));
            $router->setRoutes($type, $ids);
            $after = IntegrationRoute::query()->where('event_type', $type)->pluck('connector_instance_id')->sort()->values()->all();
            if ($before !== $after) {
                $audit->log('integration.routing.updated', 'integration_routes', $type, ['connectors' => $before], ['connectors' => $after], $request->user()?->id);
            }
        }

        return redirect()->route('admin.integrations.index')->with('status', 'Notification routing saved.');
    }

    public function retry(Request $request, OutboxDispatcher $dispatcher, string $id): RedirectResponse
    {
        $row = IntegrationOutbox::query()->findOrFail($id);
        $dispatcher->retry($row, $request->user()?->id);

        return redirect()->route('admin.integrations.index')->with('status', 'Delivery queued for another attempt.');
    }
}
