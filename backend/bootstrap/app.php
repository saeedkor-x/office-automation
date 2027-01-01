<?php

use App\Http\Middleware\AdminMiddleware;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\TicketAccess;
use App\Http\Middleware\TicketErrorResponse;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        // The HTML byte limit applies to the original field, including outer whitespace.
        $middleware->trimStrings(except: [
            fn (Request $request): bool => in_array($request->method(), ['POST', 'PUT'], true)
                && $request->is('api/admin/announcements', 'api/admin/announcements/*'),
        ]);
        $middleware->prependToPriorityList(
            AuthenticatesRequests::class,
            TicketErrorResponse::class,
        );

        $middleware->prependToPriorityList(
            SubstituteBindings::class,
            TicketAccess::class,
        );

        $middleware->alias([
            'admin' => AdminMiddleware::class,
            'active' => EnsureUserIsActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // The React SPA always expects JSON from API routes, including
        // unauthenticated and validation error responses.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request, Throwable $exception): bool => $request->is('api/*') || $request->expectsJson()
        );
    })->create();
