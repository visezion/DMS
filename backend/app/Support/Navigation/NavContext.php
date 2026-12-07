<?php

namespace App\Support\Navigation;

use App\Models\ConnectorInstance;
use App\Models\ControlPlaneSetting;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * "What may this user open?" for the navigation, the Settings hub, the module tabs and the command palette.
 *
 *  - can():   true when the user holds ANY of the given permission slugs. Platform-level slugs (platform.*) go through
 *             User::hasPermission() so they follow exactly the rule the permission middleware applies; every other slug is
 *             answered from one query (the user's role permissions, super-admin passes everything).
 *  - flags(): the platform flags AdminNavigation understands (super, saas, intel).
 *  - routeAllowed(): the route's own `permission:` middleware is the source of truth, so a link built from a route name can
 *             never lead to a 403 even when a definition forgot to repeat the permission.
 *
 * One instance per request (kept on the request attributes), so the layout, the tabs and the hub share the two queries.
 */
final class NavContext
{
    /** @var array<string,bool> */
    private array $platformMemo = [];

    private ?array $flags = null;

    /** @param array<string,true> $slugs */
    private function __construct(private readonly ?User $user, private readonly bool $super, private readonly array $slugs) {}

    public static function forRequest(): self
    {
        $request = request();
        $existing = $request->attributes->get('nav.context');
        if ($existing instanceof self) {
            return $existing;
        }

        $user = $request->user() ?? auth()->user();
        $user = $user instanceof User ? $user : null;
        $super = false;
        $slugs = [];
        if ($user !== null && (bool) $user->is_active) {
            $super = DB::table('role_user')
                ->join('roles', 'roles.id', '=', 'role_user.role_id')
                ->where('role_user.user_id', $user->id)
                ->where('roles.slug', 'super-admin')
                ->exists();
            foreach (DB::table('role_user')
                ->join('permission_role', 'permission_role.role_id', '=', 'role_user.role_id')
                ->join('permissions', 'permissions.id', '=', 'permission_role.permission_id')
                ->where('role_user.user_id', $user->id)
                ->pluck('permissions.slug') as $slug) {
                $slugs[(string) $slug] = true;
            }
        }

        $context = new self($user, $super, $slugs);
        $request->attributes->set('nav.context', $context);

        return $context;
    }

    public function user(): ?User
    {
        return $this->user;
    }

    /** @param array<int,string>|string $slugs */
    public function can(array|string $slugs): bool
    {
        if ($this->user === null || ! (bool) $this->user->is_active) {
            return false;
        }

        foreach ((array) $slugs as $slug) {
            $slug = (string) $slug;
            if (str_starts_with($slug, 'platform.')) {
                if ($this->platformMemo[$slug] ??= $this->user->hasPermission($slug)) {
                    return true;
                }

                continue;
            }
            if ($this->super || isset($this->slugs[$slug])) {
                return true;
            }
        }

        return false;
    }

    public function canClosure(): Closure
    {
        return fn (array|string $slugs): bool => $this->can($slugs);
    }

    /** @return array{super:bool,saas:bool,intel:bool,gpo:bool} */
    public function flags(): array
    {
        if ($this->flags !== null) {
            return $this->flags;
        }

        $saas = false;
        if ($this->super && $this->user !== null && ! (bool) config('dms.standalone_mode', true)) {
            if (empty($this->user->tenant_id)) {
                $saas = true;
            } else {
                $saas = ! DB::table('users')
                    ->join('role_user', 'role_user.user_id', '=', 'users.id')
                    ->join('roles', 'roles.id', '=', 'role_user.role_id')
                    ->whereNull('users.tenant_id')
                    ->where('roles.slug', 'super-admin')
                    ->exists();
            }
        }

        $setting = ControlPlaneSetting::query()->find('endpoint_intelligence.enabled');
        $enabled = is_array($setting?->value ?? null) ? (bool) ($setting->value['value'] ?? true) : true;
        $intel = $enabled && $this->can([
            'health.read', 'risk.read', 'incidents.read', 'assistant.use', 'remediation.read', 'remediation.approve',
            'autonomy.manage', 'autonomous.read', 'autonomous.manage', 'autonomous.approve', 'autonomous.execute',
        ]);

        // Group Policy exists only while an enabled Samba AD connection exists.
        $gpo = $this->can(['gpo.view', 'gpo.manage']) && ConnectorInstance::firstEnabled('samba_ad') !== null;

        return $this->flags = ['super' => $this->super, 'saas' => $saas, 'intel' => $intel, 'gpo' => $gpo];
    }

    /** Route middleware that switches a whole module off, and the flag that must be on for links into it. */
    private const MODULE_MIDDLEWARE = ['module.gpo' => 'gpo'];

    /**
     * Whether a gate definition ({only, perm, route}) lets the user in. `perm` is a list of any-of lists (all must hold);
     * the route's own permission middleware is added on top. A route that does not exist is never allowed.
     *
     * @param  array<string,mixed>  $node
     */
    public function allows(array $node): bool
    {
        $only = $node['only'] ?? null;
        if ($only !== null && empty($this->flags()[$only])) {
            return false;
        }
        foreach ($node['perm'] ?? [] as $anyOf) {
            if (! $this->can($anyOf)) {
                return false;
            }
        }
        // Pages that only the platform operator (or a standalone install) may open, never a tenant user in SaaS mode.
        if (! empty($node['platform_scope']) && ! (bool) config('dms.standalone_mode', true) && ! empty($this->user?->tenant_id)) {
            return false;
        }
        $route = $node['route'] ?? null;
        if (is_string($route)) {
            if (! Route::has($route)) {
                return false;
            }
            foreach ((array) Route::getRoutes()->getByName($route)?->gatherMiddleware() as $middleware) {
                $flag = is_string($middleware) ? (self::MODULE_MIDDLEWARE[$middleware] ?? null) : null;
                if ($flag !== null && empty($this->flags()[$flag])) {
                    return false;
                }
            }
            foreach (self::routePermissions($route) as $slug) {
                if (! $this->can($slug)) {
                    return false;
                }
            }
        }

        return true;
    }

    /**
     * Every `permission:x` middleware on the route, each one required (they are ANDed by the framework).
     *
     * @return list<string>
     */
    public static function routePermissions(string $routeName): array
    {
        $route = Route::getRoutes()->getByName($routeName);
        if ($route === null) {
            return [];
        }

        $out = [];
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                $out[] = substr($middleware, strlen('permission:'));
            }
        }

        return $out;
    }
}
