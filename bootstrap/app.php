<?php

use App\Exceptions\AppException;
use App\Http\Middleware\AssignTraceId;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RecordLastSeen;
use App\Support\Errors\ErrorResponseBuilder;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->prepend(AssignTraceId::class);

        $middleware->web(append: [
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
            RecordLastSeen::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {

        $exceptions->render(function (Throwable $e, $request) {
            return app()->make(ErrorResponseBuilder::class)->build($e, $request);
        });

        $exceptions->reportable(function (AppException $e) {
            if (! $e->shouldReport()) {
                return false; // suppress logging for this exception
            }
        });

        $exceptions->dontReport([
            ValidationException::class,
            AuthenticationException::class,
        ]);

    })->create();
