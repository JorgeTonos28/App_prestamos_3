<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'tenant' => \App\Http\Middleware\ResolveTenant::class,
            'tenant.resource' => \App\Http\Middleware\AuthorizeTenantResource::class,
            'commercial.access' => \App\Http\Middleware\EnforceCommercialAccess::class,
            'identity.session' => \App\Http\Middleware\EnsureCaonaSession::class,
            'identity.response' => \App\Http\Middleware\ProtectIdentityResponse::class,
        ]);
$middleware->prependToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, \App\Http\Middleware\ResolveTenant::class);
$middleware->appendToPriorityList(\Illuminate\Routing\Middleware\SubstituteBindings::class, \App\Http\Middleware\AuthorizeTenantResource::class);
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (\App\Commercial\CommercialWriteDenied $error, \Illuminate\Http\Request $request) {
            $status = $error->reason === 'blocked' || $error->reason === 'tenant_required' ? 403 : 423;
            $message = $error->reason === 'blocked' ? 'El acceso a esta cartera está bloqueado por seguridad.'
                : 'Esta cartera está en modo de solo lectura hasta confirmar su cobertura comercial.';
            if ($request->expectsJson() && !$request->header('X-Inertia')) {
                return response()->json(['message' => $message, 'state' => $error->reason], $status);
            }
            return \Inertia\Inertia::render('Commercial/Restricted', ['state' => $error->reason, 'message' => $message])
                ->toResponse($request)->setStatusCode($status);
        });
        $exceptions->dontFlash(['token', 'access_token', 'refresh_token', 'id_token', 'client_secret',
            'code', 'code_verifier', 'state', 'authorization']);
    })->create();
