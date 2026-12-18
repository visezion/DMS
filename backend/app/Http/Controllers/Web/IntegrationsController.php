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
use Illuminate\Validation\ValidationException;
use App\Support\IntegrationErrorText;
use App\Support\UiTextLocalizer;

/**
 * Settings > Integrations. Protected by the settings.manage permission (routes/integrations.php).
 */
class IntegrationsController extends Controller
{
    /**
     * Where a form opened from another page returns after saving: a marker (never a URL) that names one of these internal
     * Printing pages. Anything else is ignored, so the "return" value can never send an admin to another site.
     */
    private const RETURN_ROUTES = ['printing-servers' => 'admin.printing.servers', 'printing-settings' => 'admin.printing.settings', 'printing' => 'admin.printing.index'];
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

    public function create(Request $request, string $connector): View|RedirectResponse
    {
        abort_unless($this->registry->has($connector), 404);
        // One PaperCut connection per organisation: send the admin to the existing one (saving a second is refused as a backstop).
        if ($connector === 'papercut' && ($existing = ConnectorInstance::query()->where('connector', 'papercut')->first()) !== null) {
            return redirect()->route('admin.integrations.edit', ['id' => $existing->id] + ($this->returnMarker($request) !== null ? ['return' => $this->returnMarker($request)] : []));
        }

        return view('admin.integrations.form', [
            'manifest' => $this->registry->manifest($connector),
            'instance' => null,
            'values' => [],
            'secretsSet' => [],
            'returnMarker' => $this->returnMarker($request),
        ]);
    }

    public function store(Request $request, string $connector): RedirectResponse
    {
        abort_unless($this->registry->has($connector), 404);
        $this->assertSafeFolder($connector, (array) $request->input('config', []));
        $instance = $this->manager->create($connector, (string) $request->input('name', ''), (array) $request->input('config', []), $request->user()?->id);

        if (($back = $this->returnTo($request, 'Integration "'.$this->shownName($instance).'" saved. It is turned off until you test it and turn it on.')) !== null) {
            return $back;
        }

        return redirect()->route('admin.integrations.index')->with('integration_flash', ['pre' => 'Integration', 'name' => $this->shownName($instance), 'post' => 'saved. It is disabled until you test it and switch it on.']);
    }

    /** The marker of the page this form was opened from, or null (an unknown marker is dropped). */
    private function returnMarker(Request $request): ?string
    {
        $marker = $request->input('return');

        return is_string($marker) && isset(self::RETURN_ROUTES[$marker]) ? $marker : null;
    }

    /** Back to the Printing page the form was opened from, with a status message; null when it was not opened from one. */
    private function returnTo(Request $request, string $status): ?RedirectResponse
    {
        $marker = $this->returnMarker($request);

        return $marker === null ? null : redirect()->route(self::RETURN_ROUTES[$marker])->with('status', $status);
    }

    /** The default name (the connector's own name) is shown in the reader's language, like the pre-filled form field; a name an admin typed stays as typed. */
    private function shownName(ConnectorInstance $instance): string
    {
        if (! $this->registry->has($instance->connector)) {
            return $instance->name;
        }
        $default = $this->registry->manifest($instance->connector)->name;

        return trim($instance->name) === trim($default)
            ? app(UiTextLocalizer::class)->translatePlain($default, app()->getLocale())['text']
            : $instance->name;
    }

    public function edit(Request $request, string $id): View
    {
        $instance = ConnectorInstance::query()->findOrFail($id);
        $view = $this->manager->viewModel($instance);

        return view('admin.integrations.form', [
            'manifest' => $this->registry->manifest($instance->connector),
            'instance' => $instance,
            'values' => $view['config'],
            'secretsSet' => $view['secrets_set'],
            'secretsUnreadable' => $view['secrets_unreadable'],
            'returnMarker' => $this->returnMarker($request),
        ]);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $instance = ConnectorInstance::query()->findOrFail($id);
        $clear = array_keys(array_filter((array) $request->input('clear_secret', [])));
        $this->assertSafeFolder($instance->connector, (array) $request->input('config', []));
        $this->manager->update($instance, (string) $request->input('name', $instance->name), (array) $request->input('config', []), $request->user()?->id, $clear);
        if (($back = $this->returnTo($request, 'Integration "'.$this->shownName($instance).'" updated.')) !== null) {
            return $back;
        }

        return redirect()->route('admin.integrations.index')->with('integration_flash', ['pre' => 'Integration', 'name' => $this->shownName($instance), 'post' => 'updated.']);
    }

    public function test(Request $request, string $id): RedirectResponse
    {
        $instance = ConnectorInstance::query()->findOrFail($id);
        $outcome = $this->manager->test($instance, $request->user()?->id);

        $back = redirect()->route('admin.integrations.index');
        $explained = IntegrationErrorText::explain((string) $outcome->message);
        // Name, reason and technical detail are separate texts so each one is translated (or left alone) on its own.
        $back = $back->with('integration_test', ['name' => $this->shownName($instance), 'ok' => (bool) $outcome->ok, 'plain' => $explained['plain'], 'detail' => $explained['detail']]);

        return $outcome->ok ? $back : $back->withErrors(['test' => $explained['plain']]);
    }

    /**
     * A local backup folder must be an absolute path without "..": "../../etc" was accepted when saving and only refused at the
     * first test.
     *
     * @param  array<string,mixed>  $config
     */
    private function assertSafeFolder(string $connector, array $config): void
    {
        if ($connector !== 'backup_local') {
            return;
        }
        $path = trim((string) ($config['path'] ?? ''));
        if ($path === '') {
            return; // the required-field check reports it
        }
        $absolute = str_starts_with($path, '/') || str_starts_with($path, '\\') || preg_match('~^[A-Za-z]:[\\\\/]~', $path) === 1;
        if (! $absolute || preg_match('~(^|[\\\\/])\.\.([\\\\/]|$)~', $path) === 1) {
            throw ValidationException::withMessages(['path' => 'The folder must be an absolute path without "..", for example /mnt/nas/dms-backups.']);
        }
    }

    public function enable(Request $request, string $id): RedirectResponse
    {
        $instance = ConnectorInstance::query()->findOrFail($id);
        // Switched on only after a passing test: a broken LDAP source or SSO provider was enabled before and showed a sign-in
        // button that could only fail.
        if (! $instance->enabled && ($instance->last_checked_at === null || $instance->last_error !== null)) {
            return redirect()->route('admin.integrations.index')->withErrors(['enable' => $instance->last_checked_at === null
                ? 'Test this integration first: it is switched on only after a test that succeeds.'
                : 'The last test of this integration failed. Correct the settings and test again before switching it on.']);
        }
        $this->manager->setEnabled($instance, true, $request->user()?->id);

        return redirect()->route('admin.integrations.index')->with('integration_flash', ['pre' => '', 'name' => $this->shownName($instance), 'post' => 'is enabled.']);
    }

    public function disable(Request $request, string $id): RedirectResponse
    {
        $instance = ConnectorInstance::query()->findOrFail($id);
        $this->manager->setEnabled($instance, false, $request->user()?->id);

        return redirect()->route('admin.integrations.index')->with('integration_flash', ['pre' => '', 'name' => $this->shownName($instance), 'post' => 'is disabled. Its settings and queued items are kept.']);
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
