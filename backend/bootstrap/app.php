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
        // Tenant context is resolved for every web/API request through one code path (standalone installs included).
        $middleware->web(append: [
            SetPreferredLocale::class,
            ApplyLocalizedUiStrings::class,
            ResolveTenantContext::class,
        ]);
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
