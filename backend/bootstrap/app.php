<?php

use App\Http\Middleware\RequirePermission;
use App\Http\Middleware\ApplyLocalizedUiStrings;
use App\Http\Middleware\ResolveTenantContext;
use App\Http\Middleware\SetPreferredLocale;
use App\Http\Middleware\VerifyDeviceRequest;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // A signed-in admin who opens the login page goes to the dashboard (it was the public start page "/").
        $middleware->redirectUsersTo(fn () => route('admin.dashboard'));
        // Tenant context is resolved for every web/API request through one code path (standalone installs included).
        $middleware->web(append: [
            SetPreferredLocale::class,
            ApplyLocalizedUiStrings::class,
            ResolveTenantContext::class,
            \App\Http\Middleware\SignOutDisabledUser::class,
        ]);
        // The chosen language, readable without the session: error pages of unknown addresses (no route, no session) use it.
        $middleware->encryptCookies(except: [SetPreferredLocale::COOKIE]);
        $middleware->api(append: [
            ResolveTenantContext::class,
            \App\Http\Middleware\RestrictRelayedRequests::class,
        ]);
        $middleware->alias([
            'permission' => RequirePermission::class,
            'device.auth' => VerifyDeviceRequest::class,
            'identity.service' => \App\Http\Middleware\VerifyIdentityService::class,
            'module.gpo' => \App\Http\Middleware\EnsureGroupPolicyAvailable::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // The admin password typed to confirm a sensitive action is never flashed back into the session when validation fails.
        $exceptions->dontFlash(['admin_password', 'confirm_password', 'community', 'auth_secret', 'priv_secret', 'bind_password', 'password']);
        // Secret fields of integration forms (config[...], keys marked x-secret by the connectors) and backup storage credential values.
        $exceptions->dontFlash(array_merge(['env_values'], array_map(fn (string $key): string => 'config.'.$key, [
            'access_key_id', 'secret_access_key', 'password', 'private_key', 'api_token', 'login_key', 'client_secret', 'api_key',
            'xmlrpc_token', 'health_key', 'public_key', 'smb_password', 'signing_secret', 'bind_password', 'gpo_admin_password',
            'ssh_private_key', 'ssh_password', 'sync_bind_password',
        ])));
        // An address no route matches never reaches the web middleware: its error page is translated here, from the language cookie.
        $exceptions->respond(function (\Symfony\Component\HttpFoundation\Response $response, \Throwable $e, \Illuminate\Http\Request $request) {
            $locale = (string) $request->cookies->get(SetPreferredLocale::COOKIE, '');
            if ($request->route() === null && $locale !== '' && $locale !== 'en' && \App\Support\LocaleManager::isSupported($locale)
                && str_contains((string) $response->headers->get('Content-Type', 'text/html'), 'html') && is_string($response->getContent())) {
                $response->setContent(app(\App\Support\UiTextLocalizer::class)->translateHtml($response->getContent(), $locale));
            }

            return $response;
        });
        // Multi-tenancy fails closed: an unresolved context or a cross-tenant write is a refusal, never data.
        $exceptions->render(function (\App\Exceptions\Tenancy\MissingTenantContextException $e, \Illuminate\Http\Request $request) {
            $message = 'Select an organisation first: no tenant context is active for this request.';
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => $message, 'code' => 'tenant_context_required'], 409);
            }
            if (app()->bound('router') && \Illuminate\Support\Facades\Route::has('admin.saas.tenants') && $request->user()) {
                return redirect()->route('admin.saas.tenants')->withErrors(['tenant' => $message]);
            }

            return response()->view('errors.409', ['exception' => new \RuntimeException($message)], 409);
        });
        $exceptions->render(function (\App\Exceptions\Tenancy\CrossTenantViolationException $e, \Illuminate\Http\Request $request) {
            $message = 'Cross-organisation access is not allowed.';

            return $request->expectsJson() || $request->is('api/*')
                ? response()->json(['message' => $message, 'code' => 'cross_tenant'], 403)
                : response()->view('errors.403', ['exception' => new \RuntimeException($message)], 403);
        });
    })->create();
