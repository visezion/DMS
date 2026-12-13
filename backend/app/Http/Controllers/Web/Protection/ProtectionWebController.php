<?php

namespace App\Http\Controllers\Web\Protection;

use App\Exceptions\ProtectionException;
use App\Http\Controllers\Controller;
use App\Models\DeviceGroup;
use App\Models\User;
use App\Services\Protection\ProtectionStatus;
use App\Services\Protection\Queries\ProtectionDeviceQuery;
use App\Support\Protection\ProtectionAccess;
use Illuminate\Contracts\Pagination\LengthAwarePaginator as PaginatorContract;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Shared behaviour of the Workstation Protection web controllers.
 *
 * The route middleware carries the page-level slug (`permission:protection.view|operate|manage|recovery|releases`);
 * routes that can submit several kinds of action additionally check ProtectionActionCatalog::permission($action) here.
 * Service errors (ProtectionException) never reach the exception handler as JSON: controllers catch them and flash
 * `message`, `code` and the per-field `errors` back to the page.
 */
abstract class ProtectionWebController extends Controller
{
    /** @var list<string> */
    protected const DEVICE_FILTER_KEYS = [
        'status', 'group_id', 'search', 'provider', 'engine_version', 'engine_installed', 'capable',
        'restart_required', 'has_recovery_key', 'overlay_status', 'requested_mode',
    ];

    protected function access(Request $request): ProtectionAccess
    {
        return ProtectionAccess::for($request);
    }

    protected function actor(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403, 'Forbidden');

        return $user;
    }

    protected function abortUnlessCan(Request $request, string $permission): void
    {
        abort_unless($this->access($request)->can($permission), 403, 'Forbidden');
    }

    /**
     * Routes that submit several action types must check the permission of the action they were asked for.
     */
    protected function abortUnlessAction(Request $request, string $action): void
    {
        abort_unless($this->access($request)->canAction($action), 403, 'Forbidden');
    }

    /**
     * @return Collection<int,DeviceGroup>
     */
    protected function groupOptions(): Collection
    {
        return DeviceGroup::query()->orderBy('name')->limit(500)->get(['id', 'name']);
    }

    protected function pageNumber(Request $request, string $key = 'page'): int
    {
        return max(1, min(100000, (int) $request->query($key, 1)));
    }

    /**
     * Makes pagination links keep the active filters and point at the current page (the service paginators are built
     * without a request path).
     *
     * @template TPaginator of PaginatorContract
     *
     * @param  TPaginator  $paginator
     * @return TPaginator
     */
    protected function linkable(PaginatorContract $paginator, Request $request, string $pageName = 'page'): PaginatorContract
    {
        if ($paginator instanceof LengthAwarePaginator) {
            $paginator->setPageName($pageName);
        }

        return $paginator->withPath($request->url())->appends($request->query());
    }

    /**
     * A flat array paginated in memory (for service results that are not paginated by the service).
     *
     * @param  array<int,mixed>  $items
     */
    protected function paginateArray(array $items, Request $request, int $perPage = 25, string $pageName = 'page'): LengthAwarePaginator
    {
        $page = $this->pageNumber($request, $pageName);
        $items = array_values($items);

        return (new LengthAwarePaginator(array_slice($items, ($page - 1) * $perPage, $perPage), count($items), $perPage, $page, ['pageName' => $pageName]))
            ->withPath($request->url())
            ->appends($request->query());
    }

    /**
     * Device list filters taken from the query string. Unknown or malformed values are dropped (a list page must
     * render, not fail), never widened.
     *
     * @return array<string,mixed>
     */
    protected function deviceFilters(Request $request): array
    {
        $filters = [];

        $status = array_values(array_intersect(
            array_filter(array_map('trim', explode(',', \App\Support\QueryText::get($request, 'status', '')))),
            ProtectionStatus::DISPLAY_STATUSES
        ));
        if ($status !== []) {
            $filters['status'] = $status;
        }

        $group = strtolower(trim(\App\Support\QueryText::get($request, 'group_id', '')));
        if (Str::isUuid($group)) {
            $filters['group_id'] = $group;
        }

        foreach (['search', 'engine_version'] as $key) {
            $value = trim(\App\Support\QueryText::get($request, $key));
            if ($value !== '') {
                $filters[$key] = mb_substr($value, 0, 100);
            }
        }

        $provider = \App\Support\QueryText::get($request, 'provider', '');
        if (in_array($provider, ProtectionDeviceQuery::PROVIDERS, true)) {
            $filters['provider'] = $provider;
        }
        $overlay = \App\Support\QueryText::get($request, 'overlay_status', '');
        if (in_array($overlay, ProtectionStatus::OVERLAY_STATUSES, true)) {
            $filters['overlay_status'] = $overlay;
        }
        $mode = \App\Support\QueryText::get($request, 'requested_mode', '');
        if (in_array($mode, ProtectionStatus::REQUESTED_MODES, true)) {
            $filters['requested_mode'] = $mode;
        }
        foreach (['engine_installed', 'capable', 'restart_required', 'has_recovery_key'] as $key) {
            $parsed = filter_var($request->query($key), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($request->query($key) !== null && $request->query($key) !== '' && $parsed !== null) {
                $filters[$key] = $parsed;
            }
        }

        return $filters;
    }

    /**
     * A ProtectionException from a service becomes a flash on the page the operator came from, with the form input kept.
     */
    protected function failure(Request $request, ProtectionException $e, string $fallbackRoute = 'admin.protection.overview', array $fallbackParams = [], ?string $scope = null): RedirectResponse
    {
        if ($e->errorCode === 'not_found') {
            abort(404);
        }

        $response = redirect()
            ->back(302, [], route($fallbackRoute, $fallbackParams))
            ->withInput($request->except(['password', 'password_confirmation', 'challenge']))
            ->with('protection_error', self::errorFlash($e));
        if ($scope !== null) {
            $response->with('protection_error_scope', $scope);
        }
        $fieldErrors = self::formFieldErrors($e, (string) $request->input('target_type', ''));

        return $fieldErrors === [] ? $response : $response->withErrors($fieldErrors);
    }

    /**
     * The service's per-field errors under the names of the form inputs, so a page can show each one next to its field
     * (the summary at the top stays).
     *
     * @return array<string,list<string>>
     */
    protected static function formFieldErrors(ProtectionException $e, string $targetType = ''): array
    {
        if ($e->errorCode !== 'validation_failed') {
            return [];
        }
        $map = [
            'target_id' => $targetType === 'device' ? 'target_device' : 'target_group_id',
            'notify.title' => 'notify_title',
            'notify.message' => 'notify_message',
        ];
        $out = [];
        foreach ($e->errors as $field => $messages) {
            $name = $map[(string) $field] ?? (string) $field;
            foreach ((array) $messages as $message) {
                if (is_string($message)) {
                    $out[$name][] = $message;
                }
            }
        }

        return $out;
    }

    /**
     * @return array{message:string,code:string,errors:array<string,mixed>,details:array<string,mixed>}
     */
    protected static function errorFlash(ProtectionException $e): array
    {
        return [
            'message' => $e->getMessage(),
            'code' => $e->errorCode,
            'errors' => $e->errors,
            'details' => array_slice($e->details, 0, 10, true),
        ];
    }

    /**
     * Where to go after an action: the page the operator started from (an absolute URL on this host, inside the
     * protection pages), or the fallback. Never an arbitrary redirect target.
     */
    protected function returnUrl(Request $request, string $fallbackRoute = 'admin.protection.devices', ?string $candidate = null): string
    {
        $candidate ??= (string) $request->input('return_to', '');
        if ($candidate !== '') {
            $parts = parse_url($candidate);
            $sameHost = is_array($parts)
                && in_array($parts['scheme'] ?? '', ['http', 'https'], true)
                && strcasecmp((string) ($parts['host'] ?? ''), $request->getHost()) === 0
                && str_contains((string) ($parts['path'] ?? ''), '/admin/protection');
            if ($sameHost) {
                return $candidate;
            }
        }

        return route($fallbackRoute);
    }
}
