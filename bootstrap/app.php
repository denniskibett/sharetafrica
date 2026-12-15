<?php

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
        // Mail goes out through the company's (or platform's) SMTP saved in Integrations
        // SystemGuard (lockdown, ledger freeze, inactive accounts, staff money consoles) runs once the route and session are known
        $middleware->web(append: [\App\Http\Middleware\ApplyIntegrations::class, \App\Http\Middleware\SystemGuard::class, \App\Http\Middleware\StaffVerified::class, \App\Http\Middleware\StaffTwoFactor::class]);
        $middleware->api(append: [\App\Http\Middleware\ApplyIntegrations::class, \App\Http\Middleware\SystemGuard::class]); // the app API sends mail too
        $middleware->prepend(\App\Http\Middleware\SecurityHeaders::class); // every response, API and errors included
        // Analytics beacons are anonymous and carry no state change worth forging
        $middleware->validateCsrfTokens(except: ['t']);
        // Payment webhooks (Cloud9, M-PESA) still land while the site is in maintenance (deploys, a restore): a 503
        // makes the partner retry only a few times, then the outcome waits for a status check
        $middleware->preventRequestsDuringMaintenance(except: ['rails/*']);

        // Spatie Permission middleware aliases
        $middleware->alias([
            'role' => \Spatie\Permission\Middleware\RoleMiddleware::class,
            'permission' => \Spatie\Permission\Middleware\PermissionMiddleware::class,
            'role_or_permission' => \Spatie\Permission\Middleware\RoleOrPermissionMiddleware::class,
            // Sharet API keys (Authorization: Bearer sk_…); alias() replaces, so keep all aliases in this one call
            'api.key' => \App\Http\Middleware\AuthenticateApiKey::class,
            'api.scope' => \App\Http\Middleware\ApiScope::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Error pages show this reference; the log line carries the same one
        $exceptions->context(fn () => ['ref' => \App\Support\ErrorRef::get(), 'url' => request()->fullUrl()]);
    })->create();